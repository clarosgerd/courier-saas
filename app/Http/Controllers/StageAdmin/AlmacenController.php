<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Branch;
use App\Models\Pieza;
use App\Models\UbicacionAlmacen;
use App\Models\ZonaAlmacen;
use Barryvdh\DomPDF\Facade\Pdf;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * StageADMIN · ADM-19 Almacenes, zonas y ubicaciones (solo admin). LOG-06/LOG-16 (ubicar piezas,
 * inventarios) usan estas ubicaciones: `pieza.ubicacion_id`.
 *
 * Árbol Sucursal → Almacén → Zona → Ubicaciones con contador de piezas en cada nivel (piezas
 * ubicadas que todavía no se entregaron ni anularon). Nada se borra: tienen piezas e inventarios
 * colgando, se desactiva.
 */
#[Group('ADM-19 Almacenes, zonas y ubicaciones', weight: 19)]
class AlmacenController extends Controller
{
    public const TIPOS_ALMACEN = ['GENERAL', 'VALORES', 'REFRIGERADO', 'DEVOLUCIONES', 'RETENIDOS'];

    public const TIPOS_ZONA = ['GENERAL', 'EXPRESS', 'VALORES', 'REFRIGERADO', 'DESPACHO', 'REPARTO', 'DEVOLUCIONES', 'CUSTODIA'];

    public const TIPOS_UBICACION = ['ESTANTE', 'RACK', 'PISO', 'JAULA', 'CAJA'];

    private const ESTADOS_FUERA = ['ENT', 'ANU'];

    /** Árbol completo (o de una sucursal) con piezas por nivel. */
    public function arbol(Request $request): JsonResponse
    {
        $filtros = $request->validate(['sucursal_id' => ['sometimes', 'integer']]);

        $porUbicacion = $this->piezasPorUbicacion();
        $ubicaciones = UbicacionAlmacen::get(['id', 'almacen_id', 'zona_id', 'activa']);
        $almacenes = Almacen::with(['zonas' => fn ($q) => $q->orderBy('codigo')])
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->orderBy('nombre')->get()->groupBy('sucursal_id');
        $sucursales = Branch::whereIn('id', $almacenes->keys())->orderBy('name')->get(['id', 'abreviatura', 'name']);

        $contar = fn ($ubis) => (int) $ubis->sum(fn ($u) => $porUbicacion[$u->id] ?? 0);

        return response()->json(['data' => $sucursales->map(function (Branch $s) use ($almacenes, $ubicaciones, $contar) {
            $deSucursal = $almacenes[$s->id];

            return [
                'sucursal' => ['id' => $s->id, 'abreviatura' => $s->abreviatura, 'nombre' => $s->name],
                'piezas' => $contar($ubicaciones->whereIn('almacen_id', $deSucursal->pluck('id'))),
                'almacenes' => $deSucursal->map(fn (Almacen $a) => [
                    ...$this->almacenJson($a),
                    'piezas' => $contar($ubicaciones->where('almacen_id', $a->id)),
                    'ubicaciones' => $ubicaciones->where('almacen_id', $a->id)->count(),
                    'zonas' => $a->zonas->map(fn (ZonaAlmacen $z) => [
                        ...$this->zonaJson($z),
                        'piezas' => $contar($ubicaciones->where('zona_id', $z->id)),
                        'ubicaciones' => $ubicaciones->where('zona_id', $z->id)->count(),
                    ])->values(),
                ])->values(),
            ];
        })->values()]);
    }

    // ---- Almacenes -------------------------------------------------------------------------

    #[OpenApiResponse(200, description: 'Almacén (201 al crear).', type: 'array{data: array{id: int, nombre: string, tipo: string, sucursal_id: int, activo: bool}}')]
    public function guardarAlmacen(Request $request, ?Almacen $almacen = null): JsonResponse
    {
        $req = $almacen ? 'sometimes' : 'required';
        $datos = $request->validate([
            'nombre' => [$req, 'string', 'max:80'],
            'tipo' => [$req, Rule::in(self::TIPOS_ALMACEN)],
            'sucursal_id' => [$req, 'integer', Rule::exists('branches', 'id')],
            'activo' => ['sometimes', 'boolean'],
        ]);

        $almacen ? $almacen->update($datos) : $almacen = Almacen::create($datos + ['activo' => true]);

        return response()->json(['data' => $this->almacenJson($almacen->fresh())], $almacen->wasRecentlyCreated ? 201 : 200);
    }

    // ---- Zonas -----------------------------------------------------------------------------

    #[OpenApiResponse(200, description: 'Zona (201 al crear).', type: 'array{data: array{id: int, almacen_id: int, codigo: string, nombre: string, tipo: string, sucursal_destino_id: int|null, activa: bool}}')]
    public function guardarZona(Request $request, Almacen $almacen, ?ZonaAlmacen $zona = null): JsonResponse
    {
        if ($zona && $zona->almacen_id !== $almacen->id) {
            abort(404);
        }
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::upper(trim((string) $request->input('codigo')))]);
        }

        $req = $zona ? 'sometimes' : 'required';
        $datos = $request->validate([
            'codigo' => [$req, 'string', 'max:10', 'regex:/^[A-Z0-9]+$/', Rule::unique('zona_almacen', 'codigo')->where('almacen_id', $almacen->id)->ignore($zona?->id)],
            'nombre' => [$req, 'string', 'max:80'],
            'tipo' => [$req, Rule::in(self::TIPOS_ZONA)],
            'sucursal_destino_id' => ['sometimes', 'nullable', 'integer', Rule::exists('branches', 'id')],
            'activa' => ['sometimes', 'boolean'],
        ], [
            'codigo.regex' => 'El código va en letras y números, sin espacios ni guiones (ej. A, EXP, VAL).',
            'codigo.unique' => 'Ya hay una zona con ese código en este almacén.',
        ]);

        $zona ? $zona->update($datos) : $zona = $almacen->zonas()->create($datos + ['activa' => true]);

        return response()->json(['data' => $this->zonaJson($zona->fresh())], $zona->wasRecentlyCreated ? 201 : 200);
    }

    // ---- Ubicaciones -----------------------------------------------------------------------

    /** Ubicaciones de una zona con su ocupación (para la tabla y la "vista plano"). */
    public function ubicaciones(ZonaAlmacen $zona): JsonResponse
    {
        $porUbicacion = $this->piezasPorUbicacion();

        return response()->json([
            'data' => $zona->ubicaciones()->orderBy('codigo')->get()->map(fn (UbicacionAlmacen $u) => $this->ubicacionJson($u, $porUbicacion[$u->id] ?? 0))->values(),
            'meta' => ['zona' => $this->zonaJson($zona), 'tipos' => self::TIPOS_UBICACION],
        ]);
    }

    #[OpenApiResponse(200, description: 'Ubicación con su ocupación (201 al crear).', type: 'array{data: array{id: int, codigo: string, tipo: string, descripcion: string|null, capacidad_piezas: int|null, piezas: int, ocupacion_pct: float|null, llena: bool, activa: bool}}')]
    public function guardarUbicacion(Request $request, ZonaAlmacen $zona, ?UbicacionAlmacen $ubicacion = null): JsonResponse
    {
        if ($ubicacion && $ubicacion->zona_id !== $zona->id) {
            abort(404);
        }
        if ($request->has('codigo')) {
            $request->merge(['codigo' => Str::upper(trim((string) $request->input('codigo')))]);
        }

        $req = $ubicacion ? 'sometimes' : 'required';
        $datos = $request->validate([
            'codigo' => [$req, 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('ubicacion_almacen', 'codigo')->where('almacen_id', $zona->almacen_id)->ignore($ubicacion?->id)],
            'tipo' => [$req, Rule::in(self::TIPOS_UBICACION)],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:80'],
            'capacidad_piezas' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'activa' => ['sometimes', 'boolean'],
        ], ['codigo.unique' => 'Ya hay una ubicación con ese código en este almacén.']);

        if ($ubicacion && ($datos['activa'] ?? true) === false && ($this->piezasPorUbicacion()[$ubicacion->id] ?? 0) > 0) {
            throw ValidationException::withMessages(['activa' => 'La ubicación tiene piezas: movelas antes de desactivarla.']);
        }

        $ubicacion
            ? $ubicacion->update($datos)
            : $ubicacion = UbicacionAlmacen::create($datos + ['almacen_id' => $zona->almacen_id, 'zona_id' => $zona->id, 'activa' => true]);

        return response()->json(['data' => $this->ubicacionJson($ubicacion->fresh(), $this->piezasPorUbicacion()[$ubicacion->id] ?? 0)], $ubicacion->wasRecentlyCreated ? 201 : 200);
    }

    /** "Generar ubicaciones": {ZONA}-{fila 2 dígitos}-{nivel}, ej. A-01-1 a A-10-4. Las que ya existen se saltean. */
    public function generar(Request $request, ZonaAlmacen $zona): JsonResponse
    {
        $datos = $request->validate([
            'filas' => ['required', 'integer', 'min:1', 'max:99'],
            'niveles' => ['required', 'integer', 'min:1', 'max:9'],
            'desde_fila' => ['sometimes', 'integer', 'min:1', 'max:99'],
            'tipo' => ['sometimes', Rule::in(self::TIPOS_UBICACION)],
            'capacidad_piezas' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $desde = $datos['desde_fila'] ?? 1;
        if ($desde + $datos['filas'] - 1 > 99) {
            throw ValidationException::withMessages(['filas' => 'Las filas van de 01 a 99.']);
        }

        $codigos = collect(range($desde, $desde + $datos['filas'] - 1))
            ->crossJoin(range(1, $datos['niveles']))
            ->map(fn ($p) => sprintf('%s-%02d-%d', $zona->codigo, $p[0], $p[1]));
        $existentes = UbicacionAlmacen::where('almacen_id', $zona->almacen_id)->whereIn('codigo', $codigos)->pluck('codigo');
        $nuevos = $codigos->diff($existentes)->values();

        DB::transaction(function () use ($nuevos, $zona, $datos) {
            foreach ($nuevos as $codigo) {
                UbicacionAlmacen::create([
                    'almacen_id' => $zona->almacen_id, 'zona_id' => $zona->id, 'codigo' => $codigo,
                    'tipo' => $datos['tipo'] ?? 'ESTANTE', 'capacidad_piezas' => $datos['capacidad_piezas'] ?? null, 'activa' => true,
                ]);
            }
        });

        return response()->json(['data' => ['creadas' => $nuevos->count(), 'ya_existian' => $existentes->count(), 'codigos' => $nuevos]], 201);
    }

    /** "Imprimir etiquetas": PDF con un QR por ubicación (el mismo lector de la app que lee las piezas). */
    #[OpenApiResponse(200, description: 'PDF A4 con un QR por ubicación.', mediaType: 'application/pdf', type: 'string', format: 'binary')]
    public function etiquetas(Request $request, ZonaAlmacen $zona): Response
    {
        $request->validate(['ids' => ['sometimes', 'array'], 'ids.*' => ['integer']]);
        $ubicaciones = $zona->ubicaciones()->where('activa', true)
            ->when($request->input('ids'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->orderBy('codigo')->get(['id', 'codigo', 'tipo']);
        if ($ubicaciones->isEmpty()) {
            throw ValidationException::withMessages(['zona' => 'La zona no tiene ubicaciones activas.']);
        }

        $etiquetas = $ubicaciones->map(fn ($u) => [
            'codigo' => $u->codigo, 'tipo' => $u->tipo,
            'qr' => 'data:image/svg+xml;base64,'.base64_encode(QrCode::size(140)->generate($u->codigo)),
        ]);
        $pdf = Pdf::loadView('labels.ubicaciones', ['zona' => $zona->load('almacen'), 'etiquetas' => $etiquetas])->setPaper('a4');

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"ubicaciones-{$zona->codigo}.pdf\"",
        ]);
    }

    // ---- Apoyo -----------------------------------------------------------------------------

    /** @return array<int, int> ubicacion_id => piezas presentes (ni entregadas ni anuladas) */
    private function piezasPorUbicacion(): array
    {
        return Pieza::whereNotNull('ubicacion_id')->whereNotIn('estado', self::ESTADOS_FUERA)
            ->groupBy('ubicacion_id')->selectRaw('ubicacion_id, count(*) as n')->pluck('n', 'ubicacion_id')->map(fn ($n) => (int) $n)->all();
    }

    private function almacenJson(Almacen $a): array
    {
        return ['id' => $a->id, 'nombre' => $a->nombre, 'tipo' => $a->tipo, 'sucursal_id' => $a->sucursal_id, 'activo' => (bool) $a->activo];
    }

    private function zonaJson(ZonaAlmacen $z): array
    {
        return [
            'id' => $z->id, 'almacen_id' => $z->almacen_id, 'codigo' => $z->codigo, 'nombre' => $z->nombre, 'tipo' => $z->tipo,
            'sucursal_destino_id' => $z->sucursal_destino_id, 'activa' => (bool) $z->activa,
        ];
    }

    private function ubicacionJson(UbicacionAlmacen $u, int $piezas): array
    {
        return [
            'id' => $u->id, 'codigo' => $u->codigo, 'tipo' => $u->tipo, 'descripcion' => $u->descripcion,
            'capacidad_piezas' => $u->capacidad_piezas, 'piezas' => $piezas,
            'ocupacion_pct' => $u->capacidad_piezas ? round(min(100, $piezas * 100 / $u->capacidad_piezas), 1) : null,
            'llena' => $u->capacidad_piezas !== null && $piezas >= $u->capacidad_piezas,
            'activa' => (bool) $u->activa,
        ];
    }
}
