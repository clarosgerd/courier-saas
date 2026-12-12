<?php

namespace App\Http\Controllers\StageAdmin;

use App\Actions\StageAdmin\AsignarVehiculoAction;
use App\Http\Controllers\Controller;
use App\Models\Jornada;
use App\Models\TipoTransporte;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\VehiculoAsignacion;
use App\Support\Calendario\Calendario;
use App\Support\Flota\EstadoFlota;
use App\Support\UltimoCambio;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-06 Flota, capacidad y asignación (solo admin).
 *
 * Capacidad: peso máximo (kg) y volumen (m³). El volumen se calcula de las medidas útiles de la
 * caja (largo × ancho × alto en cm) si vienen las tres; si no, se ingresa a mano. LOG-04 usa
 * ambos para no sobrecargar rutas.
 *
 * Km actual: el mayor registrado en jornadas (inicio/fin) o mantenimientos. F2 (FlotaController):
 * estado (OPERATIVO / NO_APTO por inspección con fallas / INACTIVO), próximo mantenimiento,
 * inspecciones, mantenimientos, documentos y alertas en la ficha.
 * Sin borrar: un vehículo tiene jornadas y rutas, se desactiva.
 */
#[Group('ADM-06 Flota, capacidad y asignación', weight: 6)]
class VehiculoController extends Controller
{
    public function __construct(private AsignarVehiculoAction $asignaciones) {}

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'sucursal_id' => ['sometimes', 'integer'],
            'tipo_transporte' => ['sometimes', 'string', 'max:8'],
            'activo' => ['sometimes', 'boolean'],
            'q' => ['sometimes', 'string', 'max:60'],
        ]);

        $vehiculos = $this->consulta()
            ->when($filtros['sucursal_id'] ?? null, fn ($q, $id) => $q->where('sucursal_id', $id))
            ->when($filtros['tipo_transporte'] ?? null, fn ($q, $tipo) => $q->where('tipo_transporte', $tipo))
            ->when(isset($filtros['activo']), fn ($q) => $q->where('activo', $request->boolean('activo')))
            ->when($filtros['q'] ?? null, fn ($q, $texto) => $q->where(fn ($w) => $w->where('placa', 'ilike', "%{$texto}%")
                ->orWhere('marca', 'ilike', "%{$texto}%")->orWhere('modelo', 'ilike', "%{$texto}%")))
            ->orderByDesc('activo')->orderBy('placa')
            ->get();

        return response()->json([
            'data' => $vehiculos->map(fn (Vehiculo $v) => $this->json($v)),
            'meta' => ['tipos_transporte' => TipoTransporte::orderBy('descripcion')->get(['codigo', 'descripcion', 'ambito'])],
        ]);
    }

    public function show(int $vehiculo): JsonResponse
    {
        return response()->json(['data' => $this->json($this->consulta()->findOrFail($vehiculo), detalle: true)]);
    }

    #[BodyParameter('placa', type: 'string', description: 'Se normaliza a mayúsculas sin espacios; única.', required: true)]
    #[BodyParameter('tipo_transporte', type: 'string', description: 'Código de GET /admin/vehiculos → meta.tipos_transporte (MOTO, FURGON, CAMION...).', required: true)]
    #[BodyParameter('sucursal_id', type: 'int', required: true)]
    #[BodyParameter('descripcion', type: 'string|null')]
    #[BodyParameter('marca', type: 'string|null')]
    #[BodyParameter('modelo', type: 'string|null')]
    #[BodyParameter('anio', type: 'int|null')]
    #[BodyParameter('es_propio', type: 'bool')]
    #[BodyParameter('activo', type: 'bool')]
    #[BodyParameter('capacidad_kg', type: 'float', description: 'Peso máximo de carga.', required: true)]
    #[BodyParameter('caja_largo_cm', type: 'float|null')]
    #[BodyParameter('caja_ancho_cm', type: 'float|null')]
    #[BodyParameter('caja_alto_cm', type: 'float|null')]
    #[BodyParameter('capacidad_m3', type: 'float|null', description: 'Obligatorio si no vienen las tres medidas de la caja (con las tres se calcula).')]
    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request);
        $vehiculo = Vehiculo::create($datos + ['es_propio' => true, 'activo' => true]);

        return response()->json(['data' => $this->json($this->consulta()->findOrFail($vehiculo->id), detalle: true)], 201);
    }

    #[BodyParameter('placa', type: 'string', description: 'Se normaliza a mayúsculas sin espacios; única.')]
    #[BodyParameter('tipo_transporte', type: 'string', description: 'Código de GET /admin/vehiculos → meta.tipos_transporte (MOTO, FURGON, CAMION...).')]
    #[BodyParameter('sucursal_id', type: 'int')]
    #[BodyParameter('descripcion', type: 'string|null')]
    #[BodyParameter('marca', type: 'string|null')]
    #[BodyParameter('modelo', type: 'string|null')]
    #[BodyParameter('anio', type: 'int|null')]
    #[BodyParameter('es_propio', type: 'bool')]
    #[BodyParameter('activo', type: 'bool')]
    #[BodyParameter('capacidad_kg', type: 'float', description: 'Peso máximo de carga.')]
    #[BodyParameter('caja_largo_cm', type: 'float|null')]
    #[BodyParameter('caja_ancho_cm', type: 'float|null')]
    #[BodyParameter('caja_alto_cm', type: 'float|null')]
    #[BodyParameter('capacidad_m3', type: 'float|null', description: 'Obligatorio si no vienen las tres medidas de la caja (con las tres se calcula).')]
    public function update(Request $request, Vehiculo $vehiculo): JsonResponse
    {
        $vehiculo->update($this->validar($request, $vehiculo));

        return response()->json(['data' => $this->json($this->consulta()->findOrFail($vehiculo->id), detalle: true)]);
    }

    /** Asignar mensajero. `cerrar_anterior: true` confirma cerrar el vehículo que el mensajero ya tenía. */
    public function asignar(Request $request, Vehiculo $vehiculo): JsonResponse
    {
        $datos = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'desde' => ['required', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'cerrar_anterior' => ['sometimes', 'boolean'],
        ], [], ['user_id' => 'mensajero']);

        $this->asignaciones->asignar(
            $vehiculo, User::findOrFail($datos['user_id']), Carbon::parse($datos['desde']),
            isset($datos['hasta']) ? Carbon::parse($datos['hasta']) : null, $request->boolean('cerrar_anterior'), $request->user(),
        );

        return response()->json(['data' => $this->json($this->consulta()->findOrFail($vehiculo->id), detalle: true)], 201);
    }

    /** Dejar el vehículo sin mensajero (la asignación vigente termina en `hasta`, por defecto hoy). */
    public function liberar(Request $request, Vehiculo $vehiculo): JsonResponse
    {
        $datos = $request->validate(['hasta' => ['sometimes', 'date']]);
        $this->asignaciones->liberar($vehiculo, Carbon::parse($datos['hasta'] ?? Calendario::hoy()), $request->user());

        return response()->json(['data' => $this->json($this->consulta()->findOrFail($vehiculo->id), detalle: true)]);
    }

    private function validar(Request $request, ?Vehiculo $vehiculo = null): array
    {
        if ($request->has('placa')) {
            $request->merge(['placa' => Str::upper(preg_replace('/\s+/', '', (string) $request->input('placa')))]);
        }
        $req = $vehiculo ? 'sometimes' : 'required';

        $datos = $request->validate([
            'placa' => [$req, 'string', 'max:12', Rule::unique('vehiculo', 'placa')->ignore($vehiculo?->id)],
            'tipo_transporte' => [$req, Rule::exists('tipo_transporte', 'codigo')],
            'sucursal_id' => [$req, 'integer', Rule::exists('branches', 'id')],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:80'],
            'marca' => ['sometimes', 'nullable', 'string', 'max:40'],
            'modelo' => ['sometimes', 'nullable', 'string', 'max:60'],
            'anio' => ['sometimes', 'nullable', 'integer', 'min:1950', 'max:'.(now()->year + 1)],
            'es_propio' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
            'capacidad_kg' => [$req, 'numeric', 'gt:0', 'max:99999999'],
            'caja_largo_cm' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:99999'],
            'caja_ancho_cm' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:99999'],
            'caja_alto_cm' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:99999'],
            'capacidad_m3' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:99999'],
        ], ['placa.unique' => 'Ya hay un vehículo con esa placa.'], ['tipo_transporte' => 'tipo', 'capacidad_kg' => 'peso máximo', 'capacidad_m3' => 'volumen']);

        // Volumen: de las medidas si están las tres (las que no vienen se toman del vehículo actual).
        $medidas = collect(['caja_largo_cm', 'caja_ancho_cm', 'caja_alto_cm'])
            ->mapWithKeys(fn ($c) => [$c => array_key_exists($c, $datos) ? $datos[$c] : $vehiculo?->{$c}]);
        if ($medidas->filter(fn ($v) => $v !== null)->count() === 3) {
            $datos['capacidad_m3'] = round($medidas->reduce(fn ($carry, $v) => $carry * (float) $v, 1.0) / 1_000_000, 3);
        } elseif (empty($datos['capacidad_m3']) && ! $vehiculo?->capacidad_m3) {
            throw ValidationException::withMessages(['capacidad_m3' => 'Indicá el volumen en m³, o las tres medidas útiles de la caja (largo, ancho y alto).']);
        } elseif (array_key_exists('capacidad_m3', $datos) && $datos['capacidad_m3'] === null) {
            unset($datos['capacidad_m3']);
        }

        return $datos;
    }

    private function consulta()
    {
        return Vehiculo::with(['sucursal:id,abreviatura,name', 'tipoTransporte']);
    }

    private function json(Vehiculo $v, bool $detalle = false): array
    {
        $vigente = VehiculoAsignacion::with('user:id,name')->where('vehiculo_id', $v->id)->vigente()->first();
        $km = EstadoFlota::kmActual($v);
        $estado = EstadoFlota::estado($v);

        $json = [
            'id' => $v->id,
            'placa' => $v->placa,
            'tipo_transporte' => $v->tipoTransporte ? ['codigo' => $v->tipoTransporte->codigo, 'descripcion' => $v->tipoTransporte->descripcion] : null,
            'descripcion' => $v->descripcion,
            'marca' => $v->marca,
            'modelo' => $v->modelo,
            'anio' => $v->anio,
            'sucursal' => $v->sucursal ? ['id' => $v->sucursal->id, 'abreviatura' => $v->sucursal->abreviatura, 'nombre' => $v->sucursal->name] : null,
            'es_propio' => $v->es_propio,
            'capacidad_kg' => (float) $v->capacidad_kg,
            'caja_largo_cm' => $v->caja_largo_cm !== null ? (float) $v->caja_largo_cm : null,
            'caja_ancho_cm' => $v->caja_ancho_cm !== null ? (float) $v->caja_ancho_cm : null,
            'caja_alto_cm' => $v->caja_alto_cm !== null ? (float) $v->caja_alto_cm : null,
            'capacidad_m3' => (float) $v->capacidad_m3,
            'mensajero' => $vigente ? ['id' => (int) $vigente->user->id, 'nombre' => $vigente->user->name, 'desde' => $vigente->desde->toDateString()] : null,
            'km_actual' => $km,
            'proximo_mantenimiento' => EstadoFlota::proximoMantenimiento($v, $km),
            'estado' => $estado['estado'],
            'estado_motivo' => $estado['motivo'],
            'activo' => $v->activo,
        ];

        if ($detalle) {
            $json['asignaciones'] = $v->asignaciones()->with(['user:id,name', 'asignadoPor:id,name'])->limit(50)->get()->map(fn (VehiculoAsignacion $a) => [
                'mensajero' => ['id' => (int) $a->user->id, 'nombre' => $a->user->name],
                'desde' => $a->desde->toDateString(),
                'hasta' => $a->hasta?->toDateString(),
                'asignado_por' => $a->asignadoPor?->name,
            ])->values();
            $json['km_por_jornada'] = Jornada::where('vehiculo_id', $v->id)->whereNotNull('km_inicio')->whereNotNull('km_fin')
                ->orderByDesc('fecha')->limit(30)->get(['fecha', 'km_inicio', 'km_fin'])
                ->map(fn ($j) => ['fecha' => $j->fecha->toDateString(), 'km' => $j->km_fin - $j->km_inicio])->reverse()->values();
            $json['ultimo_cambio'] = UltimoCambio::de($v);
            // F2: inspecciones diarias (fallas en rojo), mantenimientos, documentos y alertas.
            $json['inspecciones'] = $v->inspecciones()->with('user:id,name')->limit(10)->get()->map(fn ($i) => FlotaController::inspeccionJson($i))->values();
            $json['mantenimientos'] = $v->mantenimientos()->with('creadoPor:id,name')->limit(10)->get()->map(fn ($m) => FlotaController::mantenimientoJson($m))->values();
            $json['documentos'] = $v->documentos()->get()->map(fn ($d) => FlotaController::documentoJson($d))->values();
            $json['alertas'] = EstadoFlota::alertas($v->id);
        }

        return $json;
    }
}
