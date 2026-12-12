<?php

namespace App\Http\Controllers\StageLog;

use App\Http\Controllers\Controller;
use App\Models\Contenedor;
use App\Models\Guia;
use App\Models\Pieza;
use App\Support\Calendario\Calendario;
use App\Support\Log\AlmacenLog;
use App\Support\Log\Consolidacion;
use App\Support\Log\Despachos;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * StageLOG · LOG-06 Lecturas de almacén y LOG-08 Consolidación (escritorio + lector de códigos).
 *
 * Lecturas: modo Llegada, Ubicar en estante (primero la ubicación, después las piezas) o Salida;
 * cada lectura responde OK / AJENA / DUPLICADA / DESCONOCIDA con el mensaje para la pantalla, y la
 * lista de la sesión. (El modo Inventario es LOG-16.)
 *
 * Consolidación: contenedores abiertos por destino o próximo hub con piezas, peso y corte del
 * transporte; piezas que esperan consolidarse por próximo destino; leer pieza (alerta si su próximo
 * tramo no va al destino del contenedor), quitar, cerrar con precinto y peso, etiqueta PDF.
 */
#[Group('LOG-06/08 Almacén y consolidación', weight: 6)]
class AlmacenController extends Controller
{
    public function __construct(private AlmacenLog $almacen, private Consolidacion $consolidacion) {}

    /**
     * Una lectura. Para seguir la misma sesión, mandá la `sesion` que devolvió la primera; en modo
     * UBICAR, la `ubicacion_id` que devolvió la lectura de la ubicación.
     *
     * `resultado`: OK (verde), AJENA (rojo), DUPLICADA (ámbar), DESCONOCIDA, UBICACION (se leyó un
     * estante: queda activo) o SIN_UBICACION (en Ubicar, falta leer el estante).
     */
    public function leer(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'modo' => ['required', Rule::in(array_keys(AlmacenLog::MODOS))],
            'codigo' => ['required', 'string', 'max:40'],
            'sesion' => ['nullable', 'uuid'],
            'ubicacion_id' => ['nullable', 'integer'],
        ]);

        return response()->json(['data' => $this->almacen->leer($request->user(), $d['sucursal_id'], $d['modo'], $d['codigo'], $d['sesion'] ?? null, $d['ubicacion_id'] ?? null)]);
    }

    /** Lista de la sesión de lecturas, la más reciente primero. */
    public function sesion(string $sesion): JsonResponse
    {
        return response()->json(['data' => $this->almacen->sesion($sesion)]);
    }

    #[QueryParameter('sucursal_id', type: 'int', required: true)]
    public function contenedores(Request $request): JsonResponse
    {
        $d = $request->validate(['sucursal_id' => ['required', 'integer']]);
        $s = (int) $d['sucursal_id'];
        $abiertos = Contenedor::with('sucursalDestino:id,abreviatura,name')->where('sucursal_origen_id', $s)->whereIn('estado', ['ABIERTO', 'CERRADO'])
            ->orderBy('estado')->orderBy('id')->get();

        return response()->json(['data' => [
            'contenedores' => $abiertos->map(fn (Contenedor $c) => $this->contenedorJson($c, false))->values(),
            /** Piezas en el almacén (sin contenedor) agrupadas por la próxima sucursal a la que viajan. */
            'por_consolidar' => $this->porConsolidar($s),
        ]]);
    }

    public function crearContenedor(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => ['required', 'integer', 'exists:branches,id'],
            'sucursal_destino_id' => ['required', 'integer', 'exists:branches,id'],
            'tipo' => ['required', Rule::in(['SACA', 'BULTO', 'PALLET', 'ULD', 'CARRO'])],
        ]);
        $c = $this->consolidacion->crear($d['sucursal_id'], $d['sucursal_destino_id'], $d['tipo'], $request->user());

        return response()->json(['data' => $this->contenedorJson($c->fresh('sucursalDestino'), true)], 201);
    }

    public function contenedor(Request $request, int $contenedor): JsonResponse
    {
        return response()->json(['data' => $this->contenedorJson($this->buscar($request, $contenedor), true)]);
    }

    /** Leer una pieza dentro del contenedor (alerta NO_CORRESPONDE si su próximo tramo va a otro lado; `forzar` para meterla igual). */
    public function agregarPieza(Request $request, int $contenedor): JsonResponse
    {
        $c = $this->buscar($request, $contenedor);
        $d = $request->validate(['codigo' => ['required', 'string', 'max:40'], 'forzar' => ['sometimes', 'boolean']]);
        $r = $this->consolidacion->agregar($c, $d['codigo'], $request->user(), (bool) ($d['forzar'] ?? false));

        return response()->json(['data' => [...$r, 'contenedor' => $this->contenedorJson($c->fresh('sucursalDestino'), false)]]);
    }

    public function quitarPieza(Request $request, int $contenedor, string $pieza): JsonResponse
    {
        $c = $this->buscar($request, $contenedor);
        $this->consolidacion->quitar($c, Pieza::with('guia')->findOrFail($pieza), $request->user());

        return response()->json(['data' => $this->contenedorJson($c->fresh('sucursalDestino'), true)]);
    }

    /** Cerrar: precinto y peso (sin peso, la suma de las piezas). */
    public function cerrar(Request $request, int $contenedor): JsonResponse
    {
        $c = $this->buscar($request, $contenedor);
        $d = $request->validate(['precinto' => ['nullable', 'string', 'max:30'], 'peso_kg' => ['nullable', 'numeric', 'min:0', 'max:99999']]);
        $this->consolidacion->cerrar($c, $d['precinto'] ?? null, isset($d['peso_kg']) ? (float) $d['peso_kg'] : null);

        return response()->json(['data' => $this->contenedorJson($c->fresh('sucursalDestino'), true)]);
    }

    /** Etiqueta del contenedor (PDF 4x6"): código grande, destino, piezas, peso y precinto. */
    public function etiqueta(Request $request, int $contenedor): Response
    {
        $c = $this->buscar($request, $contenedor);
        $pdf = Pdf::loadView('labels.contenedor', [
            'c' => $c->load(['sucursalOrigen', 'sucursalDestino']),
            'piezas' => $this->consolidacion->piezas($c)->count(),
            'peso' => $c->peso_kg !== null ? (float) $c->peso_kg : $this->consolidacion->peso($c),
            'qr' => 'data:image/svg+xml;base64,'.base64_encode(QrCode::size(180)->generate($c->codigo)),
        ])->setPaper([0, 0, 288, 432]);

        return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$c->codigo}.pdf\""]);
    }

    /** LOG-10 paso 3: abrir un contenedor recibido en esta sucursal y pasar sus piezas al almacén (después, Ubicar o reparto). */
    public function desconsolidar(Request $request, int $contenedor, Despachos $despachos): JsonResponse
    {
        $c = Contenedor::findOrFail($contenedor);
        $this->exigirPermisoEnSucursal($request, 'almacen.operar', $c->sucursal_destino_id);
        $n = $despachos->desconsolidar($c, $request->user());

        return response()->json(['data' => ['contenedor' => $c->codigo, 'estado' => 'DESCONSOLIDADO', 'piezas' => $n]]);
    }

    // ---- interno ----------------------------------------------------------------------------

    private function buscar(Request $request, int $id): Contenedor
    {
        $c = Contenedor::with('sucursalDestino:id,abreviatura,name')->findOrFail($id);
        $this->exigirPermisoEnSucursal($request, 'almacen.operar', $c->sucursal_origen_id);

        return $c;
    }

    private function contenedorJson(Contenedor $c, bool $conPiezas): array
    {
        $piezas = $this->consolidacion->piezas($c)->with('guia:id,numero,sucursal_destino_id,codigo_ruteo')->orderBy('codigo')->get();

        return [
            'id' => $c->id, 'codigo' => $c->codigo, 'tipo' => $c->tipo, 'estado' => $c->estado,
            'destino' => $c->sucursalDestino ? ['id' => $c->sucursalDestino->id, 'abreviatura' => $c->sucursalDestino->abreviatura, 'nombre' => $c->sucursalDestino->name] : null,
            'cantidad_piezas' => $piezas->count(),
            'peso_kg' => $c->peso_kg !== null ? (float) $c->peso_kg : round((float) $piezas->sum('peso_kg'), 2),
            'precinto' => $c->precinto,
            'cerrado_en' => $c->cerrado_en ? Calendario::local($c->getRawOriginal('cerrado_en')) : null,
            /** Próximo transporte hacia el destino del contenedor: salida y corte. */
            'transporte' => $this->consolidacion->proximoCorte($c),
            'piezas' => $conPiezas ? $piezas->map(fn (Pieza $p) => [
                'id' => $p->id, 'codigo' => $p->codigo, 'guia' => $p->guia?->numero, 'peso_kg' => $p->peso_kg !== null ? (float) $p->peso_kg : null,
                'destino' => $this->almacen->abreviatura($p->guia?->sucursal_destino_id), 'codigo_ruteo' => $p->guia?->codigo_ruteo,
            ])->values() : null,
        ];
    }

    private function porConsolidar(int $s): array
    {
        // Piezas en el almacén de esta sucursal: su último evento es de acá y está en ALO / HUB / ALD sin contenedor.
        $filas = DB::select("
            select p.id, p.guia_id, p.peso_kg from pieza p
            join lateral (select e.sucursal_id from evento_tracking e where e.pieza_id = p.id and e.anula_evento_id is null
                          order by e.ocurrido_en desc, e.registrado_en desc limit 1) u on true
            where p.estado in ('ALO', 'HUB') and p.contenedor_id is null and u.sucursal_id = ?
            limit 2000", [$s]);
        $guias = Guia::whereIn('id', array_unique(array_column($filas, 'guia_id')))->get()->keyBy('id');
        $grupos = [];
        foreach ($filas as $f) {
            $proximo = $this->almacen->proximoNodo($guias[$f->guia_id], $s);
            if ($proximo === null) {
                continue;
            }
            $grupos[$proximo] ??= ['sucursal_id' => $proximo, 'abreviatura' => $this->almacen->abreviatura($proximo), 'piezas' => 0, 'peso_kg' => 0.0];
            $grupos[$proximo]['piezas']++;
            $grupos[$proximo]['peso_kg'] = round($grupos[$proximo]['peso_kg'] + (float) $f->peso_kg, 2);
        }

        return array_values($grupos);
    }
}
