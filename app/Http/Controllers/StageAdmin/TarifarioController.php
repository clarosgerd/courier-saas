<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\Tarifas\PreciosTarifarioAction;
use App\Http\Controllers\Controller;
use App\Models\Ciudad;
use App\Models\TarifaDistancia;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Support\Tarifas\TarifaResolver;
use App\Support\Tarifas\TarifarioReglas;
use App\Support\Tarifas\TramosValidator;
use App\Support\UltimoCambio;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-08 Tarifarios (solo admin). La carga de precios es `PreciosTarifarioAction`,
 * la misma del editor web:
 * - MATRIZ: `/rutas/{origen}/{destino}` -- rangos de peso de una ruta (ver, reemplazar, vaciar,
 *   copiar a otras rutas). `GET /tarifarios/{id}` trae el resumen de rutas con precio.
 * - DISTANCIA: `PUT /tramos` reemplaza los tramos de km.
 * - `POST /simular`: el MISMO cálculo de flete que el cotizador, sobre ESTE tarifario aunque no
 *   esté vigente todavía (sin recargos: dependen de cada envío).
 */
#[Group('ADM-08 Tarifarios', weight: 8)]
class TarifarioController extends Controller
{
    public function __construct(private PreciosTarifarioAction $precios) {}

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'servicio_id' => ['sometimes', 'integer'],
            'activo' => ['sometimes', 'boolean'],
            'vigente' => ['sometimes', 'boolean'],
        ]);
        $vigentes = Tarifario::vigente()->pluck('id')->all();

        $tarifarios = Tarifario::with(['servicio:id,codigo,nombre', 'tipoCliente:id,codigo,descripcion'])->withCount(['rangos', 'distancias'])
            ->when($filtros['servicio_id'] ?? null, fn ($q, $id) => $q->where('servicio_id', $id))
            ->when(isset($filtros['activo']), fn ($q) => $q->where('activo', $request->boolean('activo')))
            ->when(isset($filtros['vigente']), fn ($q) => $request->boolean('vigente') ? $q->whereIn('id', $vigentes) : $q->whereNotIn('id', $vigentes))
            ->orderByDesc('activo')->orderBy('nombre')
            ->get();

        return response()->json(['data' => $tarifarios->map(fn (Tarifario $t) => $this->cabecera($t, $vigentes))]);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate(TarifarioReglas::reglas(), [], TarifarioReglas::atributos());
        $tarifario = Tarifario::create($datos + ['created_by' => $request->user()->id]);

        return response()->json(['data' => $this->detalle($tarifario->fresh())], 201);
    }

    public function show(Tarifario $tarifario): JsonResponse
    {
        return response()->json(['data' => $this->detalle($tarifario)]);
    }

    /** Parcial. El método no se puede cambiar con precios cargados: dejaría filas huérfanas del otro método. */
    public function update(Request $request, Tarifario $tarifario): JsonResponse
    {
        $reglas = collect(TarifarioReglas::reglas())->map(fn ($r) => ['sometimes', ...$r])->all();
        // `after_or_equal:vigente_desde` necesita el valor actual si solo llega `vigente_hasta`.
        $request->mergeIfMissing(['vigente_desde' => $tarifario->vigente_desde->toDateString()]);
        $datos = $request->validate($reglas, [], TarifarioReglas::atributos());

        if (isset($datos['metodo']) && $datos['metodo'] !== $tarifario->metodo && $this->precios->tienePrecios($tarifario)) {
            throw ValidationException::withMessages(['metodo' => 'No se puede cambiar el método de un tarifario con precios cargados: creá otro tarifario.']);
        }

        $tarifario->update($datos);

        return response()->json(['data' => $this->detalle($tarifario->fresh())]);
    }

    // ---- MATRIZ: rutas ---------------------------------------------------------------------

    public function ruta(Tarifario $tarifario, int $origen, int $destino): JsonResponse
    {
        $this->validarCiudades($origen, $destino);

        return response()->json(['data' => $this->rutaJson($tarifario, $origen, $destino)]);
    }

    /** Reemplaza los rangos de peso de la ruta. */
    #[BodyParameter('filas', type: 'list<array{desde: float, hasta: float|null, base: float, adicional: float}>', description: 'Rangos de peso (kg) de la ruta; reemplazan los anteriores. hasta null = sin tope (solo el último); sin superponerse.', required: true)]
    public function guardarRuta(Request $request, Tarifario $tarifario, int $origen, int $destino): JsonResponse
    {
        $this->validarCiudades($origen, $destino);
        $this->precios->guardarRuta($tarifario, $origen, $destino, (array) $request->input('filas', []), $request->user());

        return response()->json(['data' => $this->rutaJson($tarifario, $origen, $destino)]);
    }

    public function vaciarRuta(Request $request, Tarifario $tarifario, int $origen, int $destino): JsonResponse
    {
        $this->validarCiudades($origen, $destino);
        $this->precios->vaciarRuta($tarifario, $origen, $destino, $request->user());

        return response()->json(['data' => $this->rutaJson($tarifario, $origen, $destino)]);
    }

    /** Copia los rangos guardados de la ruta: `inversa`, `fila` (mismo origen), `vacias` o `todas`. */
    public function copiarRuta(Request $request, Tarifario $tarifario, int $origen, int $destino): JsonResponse
    {
        $this->validarCiudades($origen, $destino);
        $request->validate(['alcance' => ['required', Rule::in(PreciosTarifarioAction::ALCANCES_COPIA)]]);
        $copiadas = $this->precios->copiarRuta($tarifario, $origen, $destino, $request->input('alcance'), $request->user());

        return response()->json(['data' => ['rutas_actualizadas' => $copiadas, 'tarifario' => $this->detalle($tarifario)]]);
    }

    // ---- DISTANCIA: tramos -----------------------------------------------------------------

    #[BodyParameter('filas', type: 'list<array{desde: float, hasta: float|null, base: float, por_km: float, por_kg: float, peso_minimo: float}>', description: 'Tramos de km; reemplazan los anteriores. Sin superponerse.', required: true)]
    public function guardarTramos(Request $request, Tarifario $tarifario): JsonResponse
    {
        $this->precios->guardarTramos($tarifario, (array) $request->input('filas', []), $request->user());

        return response()->json(['data' => $this->detalle($tarifario)]);
    }

    // ---- Simulador -------------------------------------------------------------------------

    public function simular(Request $request, Tarifario $tarifario): JsonResponse
    {
        $matriz = $tarifario->metodo === 'MATRIZ';
        $datos = $request->validate(['peso' => ['required', 'numeric', 'gt:0', 'max:99999']] + ($matriz
            ? ['origen_id' => ['required', 'integer', Rule::exists('ciudad', 'id')], 'destino_id' => ['required', 'integer', Rule::exists('ciudad', 'id')]]
            : ['km' => ['required', 'numeric', 'min:0', 'max:99999']]));

        $resolver = new TarifaResolver;
        $precio = $matriz
            ? $resolver->fleteMatriz($tarifario, (int) $datos['origen_id'], (int) $datos['destino_id'], (float) $datos['peso'])
            : $resolver->fleteDistancia($tarifario, (float) $datos['km'], (float) $datos['peso']);

        return response()->json(['data' => [
            'flete' => $precio,
            'sin_precio' => $precio === null,
            'detalle' => ($matriz ? $this->precios->nombreRuta((int) $datos['origen_id'], (int) $datos['destino_id']) : "{$datos['km']} km").", {$datos['peso']} kg",
        ]]);
    }

    // ---- Apoyo -----------------------------------------------------------------------------

    private function validarCiudades(int $origen, int $destino): void
    {
        if (Ciudad::whereIn('id', [$origen, $destino])->count() !== count(array_unique([$origen, $destino]))) {
            throw ValidationException::withMessages(['ruta' => 'La ciudad de origen o de destino no existe.']);
        }
    }

    private function rutaJson(Tarifario $tarifario, int $origen, int $destino): array
    {
        $filas = $this->precios->rangos($tarifario, $origen, $destino)->map(fn (TarifaRango $r) => [
            'desde' => (float) $r->peso_desde, 'hasta' => $r->peso_hasta === null ? null : (float) $r->peso_hasta,
            'base' => (float) $r->importe_base, 'adicional' => (float) $r->importe_kg_adicional,
        ])->values()->all();

        return [
            'origen_id' => $origen,
            'destino_id' => $destino,
            'ruta' => $this->precios->nombreRuta($origen, $destino),
            'filas' => $filas,
            'huecos' => $filas ? TramosValidator::huecos($filas, 'kg') : [],
        ];
    }

    private function cabecera(Tarifario $t, ?array $vigentes = null): array
    {
        $t->loadMissing(['servicio:id,codigo,nombre', 'tipoCliente:id,codigo,descripcion'])->loadCount(['rangos', 'distancias']);

        return [
            'id' => $t->id,
            'nombre' => $t->nombre,
            'servicio' => $t->servicio ? ['id' => $t->servicio->id, 'codigo' => $t->servicio->codigo, 'nombre' => $t->servicio->nombre] : null,
            'tipo_cliente' => $t->tipoCliente ? ['id' => $t->tipoCliente->id, 'descripcion' => $t->tipoCliente->descripcion] : null,
            'metodo' => $t->metodo,
            'moneda' => $t->moneda,
            'vigente_desde' => $t->vigente_desde?->toDateString(),
            'vigente_hasta' => $t->vigente_hasta?->toDateString(),
            'activo' => $t->activo,
            'vigente' => in_array($t->id, $vigentes ?? Tarifario::vigente()->pluck('id')->all(), true),
            'rangos_count' => $t->rangos_count,
            'tramos_count' => $t->distancias_count,
        ];
    }

    private function detalle(Tarifario $t): array
    {
        $detalle = $this->cabecera($t);

        if ($t->metodo === 'MATRIZ') {
            $detalle['rutas'] = TarifaRango::where('tarifario_id', $t->id)
                ->selectRaw('ciudad_origen_id, ciudad_destino_id, count(*) as rangos, min(importe_base) as desde')
                ->groupBy('ciudad_origen_id', 'ciudad_destino_id')->orderBy('ciudad_origen_id')->orderBy('ciudad_destino_id')->get()
                ->map(fn ($c) => [
                    'origen_id' => $c->ciudad_origen_id, 'destino_id' => $c->ciudad_destino_id,
                    'rangos' => (int) $c->rangos, 'desde' => (float) $c->desde,
                ])->values();
        } else {
            $tramos = $t->distancias()->orderBy('km_desde')->get()->map(fn (TarifaDistancia $d) => [
                'desde' => (float) $d->km_desde, 'hasta' => $d->km_hasta === null ? null : (float) $d->km_hasta,
                'base' => (float) $d->importe_base, 'por_km' => (float) $d->importe_km,
                'por_kg' => (float) $d->importe_kg, 'peso_minimo' => (float) $d->peso_minimo,
            ])->values()->all();
            $detalle['tramos'] = $tramos;
            $detalle['huecos'] = $tramos ? TramosValidator::huecos($tramos, 'km') : [];
        }

        $detalle['ultimo_cambio'] = UltimoCambio::de($t);

        return $detalle;
    }
}
