<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Inventario;
use App\Support\Calendario\Calendario;
use App\Support\Log\Inventarios;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * StageLOG · LOG-16 Inventarios: contar físicamente un almacén, una zona o una ubicación y compararlo
 * con el sistema.
 *
 * - Nuevo: almacén, zona o ubicación (opcional) y tipo; al crearlo se carga lo esperado.
 * - Conteo (como LOG-06): primero la ubicación, después las piezas; contador "124 de 130" y
 *   pendientes por ubicación. Varios lectores a la vez.
 * - Resultados: OK, Faltantes, Sobrantes, Mal ubicadas (esperada → encontrada). Corregir ubicación en
 *   masa, excepción por faltante (LOG-02), cerrar con observaciones, Excel.
 */
#[Group('LOG-16 Inventarios', weight: 16)]
class InventariosController extends Controller
{
    private const RESULTADOS = ['OK', 'FALTANTE', 'SOBRANTE', 'MAL_UBICADA'];

    public function __construct(private Inventarios $inventarios) {}

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    #[QueryParameter('estado', type: "'ABIERTO'|'CERRADO'|'ANULADO'")]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['sucursal_id' => ['required', 'integer'], 'estado' => ['sometimes', Rule::in(['ABIERTO', 'CERRADO', 'ANULADO'])]]);
        $almacenes = Almacen::where('sucursal_id', $f['sucursal_id'])->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'tipo']);
        $lista = Inventario::with(['almacen:id,nombre', 'zona:id,codigo', 'ubicacion:id,codigo', 'iniciadoPor:id,name'])
            ->whereIn('almacen_id', Almacen::where('sucursal_id', $f['sucursal_id'])->select('id'))
            ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => [
            'inventarios' => $lista->map(fn (Inventario $i) => $this->resumen($i))->values(),
            /** Para "Nuevo inventario": almacenes de la sucursal con sus zonas. */
            'almacenes' => $almacenes->map(fn ($a) => ['id' => $a->id, 'nombre' => $a->nombre, 'tipo' => $a->tipo,
                'zonas' => DB::table('zona_almacen')->where('almacen_id', $a->id)->where('activa', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre'])]),
        ]]);
    }

    /** "Iniciar": crea el inventario y carga lo que el sistema espera encontrar. */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'almacen_id' => ['required', 'integer', Rule::exists('almacen', 'id')->where('activo', true)],
            'zona_id' => ['nullable', 'integer'], 'ubicacion_id' => ['nullable', 'integer'],
            'tipo' => ['sometimes', Rule::in(['TOTAL', 'PARCIAL', 'CICLICO'])],
        ]);
        $this->exigirPermisoEnSucursal($request, 'almacen.operar', Almacen::whereKey($d['almacen_id'])->value('sucursal_id'));
        $i = $this->inventarios->abrir($d, $request->user());

        return response()->json(['data' => $this->detalle($i->fresh())], 201);
    }

    public function show(Request $request, int $inventario): JsonResponse
    {
        return response()->json(['data' => $this->detalle($this->buscar($request, $inventario))]);
    }

    /**
     * Una lectura: una ubicación (queda activa: mandá su `ubicacion_id` con las piezas) o una pieza.
     * `resultado`: UBICACION, OK, MAL_UBICADA, SOBRANTE, DUPLICADA, DESCONOCIDA, SIN_UBICACION o FUERA_DE_ALCANCE.
     */
    public function leer(Request $request, int $inventario): JsonResponse
    {
        $i = $this->buscar($request, $inventario);
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40'], 'ubicacion_id' => ['nullable', 'integer']]);
        $r = $this->inventarios->leer($i, $request->user(), $d['codigo'], $d['ubicacion_id'] ?? null);

        return response()->json(['data' => $r + ['contador' => $this->inventarios->contador($i)]]);
    }

    #[QueryParameter('resultado', type: "'OK'|'FALTANTE'|'SOBRANTE'|'MAL_UBICADA'", description: 'Pestaña. Sin el filtro, todos.')]
    public function items(Request $request, int $inventario): JsonResponse
    {
        $i = $this->buscar($request, $inventario);
        $f = $request->validate(['resultado' => ['sometimes', Rule::in(self::RESULTADOS)]]);

        return response()->json(['data' => $this->inventarios->items($i, $f['resultado'] ?? null)->values()]);
    }

    /** "Corregir ubicación" en masa (mal ubicadas y sobrantes → donde se encontraron); sin `pieza_ids`, todas. */
    public function corregirUbicacion(Request $request, int $inventario): JsonResponse
    {
        $i = $this->buscar($request, $inventario);
        $d = $request->validate(['pieza_ids' => ['sometimes', 'array'], 'pieza_ids.*' => ['uuid']]);

        return response()->json(['data' => ['corregidas' => $this->inventarios->corregirUbicacion($i, $d['pieza_ids'] ?? null)] + $this->detalle($i)]);
    }

    /** Excepción (LOG-02) por cada faltante; sin `pieza_ids`, todas. */
    public function excepciones(Request $request, int $inventario): JsonResponse
    {
        $i = $this->buscar($request, $inventario);
        $d = $request->validate(['pieza_ids' => ['sometimes', 'array'], 'pieza_ids.*' => ['uuid']]);

        return response()->json(['data' => ['excepciones' => $this->inventarios->excepcionesFaltantes($i, $d['pieza_ids'] ?? null)]]);
    }

    public function cerrar(Request $request, int $inventario): JsonResponse
    {
        $i = $this->buscar($request, $inventario);
        $d = $request->validate(['observaciones' => ['nullable', 'string', 'max:1000']]);
        $this->inventarios->cerrar($i, $request->user(), $d['observaciones'] ?? null);

        return response()->json(['data' => $this->detalle($i->fresh())]);
    }

    public function anular(Request $request, int $inventario): JsonResponse
    {
        $i = $this->buscar($request, $inventario);
        $d = $request->validate(['observaciones' => ['nullable', 'string', 'max:1000']]);
        $this->inventarios->anular($i, $request->user(), $d['observaciones'] ?? null);

        return response()->json(['data' => $this->detalle($i->fresh())]);
    }

    /** Resultados en Excel. */
    public function excel(Request $request, int $inventario): BinaryFileResponse
    {
        $i = $this->buscar($request, $inventario);
        $ruta = Storage::disk('local')->path('exportes/'.Str::uuid().'.xlsx');
        @mkdir(dirname($ruta), 0775, true);
        $w = new Writer;
        $w->openToFile($ruta);
        $w->addRow(Row::fromValuesWithStyle(['Pieza', 'Guía', 'Estado', 'Resultado', 'Ubicación esperada', 'Ubicación encontrada', 'Leída'], new Style(fontBold: true)));
        foreach ($this->inventarios->items($i) as $it) {
            $w->addRow(Row::fromValues([$it->codigo, $it->guia, $it->estado, $it->resultado, $it->esperada, $it->encontrada, $it->leido_en]));
        }
        $w->close();

        return response()->download($ruta, "inventario-{$i->id}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend();
    }

    // ---- interno ----------------------------------------------------------------------------

    private function buscar(Request $request, int $id): Inventario
    {
        $i = Inventario::with('almacen')->findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'almacen.operar', $i->almacen->sucursal_id);

        return $i;
    }

    private function resumen(Inventario $i): array
    {
        $i->loadMissing(['almacen:id,nombre', 'zona:id,codigo', 'ubicacion:id,codigo', 'iniciadoPor:id,name']);

        return [
            'id' => $i->id, 'almacen' => $i->almacen?->nombre, 'tipo' => $i->tipo, 'estado' => $i->estado,
            /** TOTAL (todo el almacén), ZONA o UBICACION. */
            'alcance' => $i->ubicacion_id ? ['tipo' => 'UBICACION', 'codigo' => $i->ubicacion?->codigo]
                : ($i->zona_id ? ['tipo' => 'ZONA', 'codigo' => $i->zona?->codigo] : ['tipo' => 'TOTAL', 'codigo' => null]),
            'responsable' => $i->iniciadoPor?->name,
            'iniciado_en' => Calendario::local($i->getRawOriginal('iniciado_en')),
            'cerrado_en' => $i->cerrado_en ? Calendario::local($i->getRawOriginal('cerrado_en')) : null,
            'observaciones' => $i->observaciones,
            'contador' => $this->inventarios->contador($i),
        ];
    }

    private function detalle(Inventario $i): array
    {
        return $this->resumen($i) + [
            /** Esperadas sin leer, por ubicación (lista lateral del conteo). */
            'pendientes' => $i->estado === 'ABIERTO' ? $this->inventarios->pendientes($i) : [],
        ];
    }
}
