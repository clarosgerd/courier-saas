<?php

namespace App\Http\Controllers\Air;

use App\Http\Controllers\Controller;
use App\Models\Vuelo;
use App\Support\Air\ProgramacionVuelos;
use App\Support\Air\VuelosAereos;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * StageAIR · AIR-03 Vuelos.
 *
 * Tabla o calendario: vuelo, fecha, ruta, salida y llegada, matrícula, capacidad (kg y m³),
 * reservado, disponible y ocupación, cierre de carga y estado. Crear, importar la programación (CSV),
 * cambiar y cancelar. Horas: local de Bolivia ("2026-12-01 20:00") o ISO 8601 con zona; salen en
 * ISO UTC. Sin cierre de carga, se pone `aereo.cierre_carga_minutos` antes de la salida.
 */
#[Group('AIR-03 Vuelos', weight: 3)]
class VueloController extends Controller
{
    public function __construct(private ProgramacionVuelos $programacion) {}

    #[QueryParameter('desde', type: 'string', description: 'Fecha del vuelo (por defecto hoy).', example: '2026-12-01')]
    #[QueryParameter('hasta', type: 'string', description: 'Por defecto, 7 días después de `desde`.')]
    #[QueryParameter('sucursal_id', type: 'int', description: 'Aeropuerto: vuelos que salen o llegan ahí.')]
    #[QueryParameter('estado', type: 'string', description: 'PROGRAMADO, CERRADO, DESPEGADO, ARRIBADO o CANCELADO.')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date', 'after_or_equal:desde'], 'sucursal_id' => ['nullable', 'integer'],
            'estado' => ['nullable', Rule::in(['PROGRAMADO', 'CERRADO', 'DESPEGADO', 'ARRIBADO', 'CANCELADO'])]]);
        $desde = $f['desde'] ?? now()->setTimezone(VuelosAereos::ZONA)->toDateString();
        $hasta = $f['hasta'] ?? date('Y-m-d', strtotime("{$desde} +7 days"));
        $permitidas = $this->sucursalesPermitidas($request, 'aire.vuelos');
        $s = $f['sucursal_id'] ?? null;
        if ($s && $permitidas !== null && ! in_array((int) $s, $permitidas, true)) {
            abort(403, 'Sin permiso en ese aeropuerto.');
        }
        $vuelos = Vuelo::whereBetween('fecha', [$desde, $hasta])
            ->when($s, fn ($q) => $q->where(fn ($w) => $w->where('origen_id', $s)->orWhere('destino_id', $s)))
            ->when(! $s && $permitidas !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('origen_id', $permitidas)->orWhereIn('destino_id', $permitidas)))
            ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->orderBy('salida_prog')->limit(500)->get();

        return response()->json(['data' => $vuelos->map(fn (Vuelo $v) => VuelosAereos::resumen($v))]);
    }

    public function show(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirAeropuerto($request, $vuelo);

        return response()->json(['data' => VuelosAereos::resumen($vuelo)]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglas(true));
        $this->exigirPermisoEnSucursal($request, 'aire.vuelos', $d['origen_id']);

        return response()->json(['data' => VuelosAereos::resumen($this->programacion->crear($d))], 201);
    }

    /** Cambiar horarios, matrícula o capacidad (solo programado; la capacidad no baja de lo asignado). */
    public function update(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirAeropuerto($request, $vuelo);
        $d = $request->validate($this->reglas(false));

        return response()->json(['data' => VuelosAereos::resumen($this->programacion->actualizar($vuelo, $d))]);
    }

    /**
     * Importar la programación (CSV, multipart `archivo`).
     *
     * Encabezado: `numero_vuelo,fecha,origen,destino,salida,llegada,matricula,capacidad_kg,capacidad_m3,cierre_carga`
     * (separador "," o ";"). Origen y destino por abreviatura del aeropuerto; salida, llegada y
     * cierre en hora local ("20:00") del día del vuelo. Si el vuelo ya existe y sigue programado, se
     * actualiza. Las filas con error se informan y no frenan las demás.
     */
    public function importar(Request $request): JsonResponse
    {
        $request->validate(['archivo' => ['required', 'file', 'max:2048']]);
        // La programación es de toda la empresa: el permiso tiene que valer en todos los aeropuertos.
        $this->exigirPermisoSobreRegistro($request, 'aire.vuelos', null);

        return response()->json(['data' => $this->programacion->importar((string) file_get_contents($request->file('archivo')->getRealPath()))]);
    }

    /** Cancelar (libera las reservas: las AWB vuelven a "sin vuelo") o volver a programar. */
    public function estado(Request $request, Vuelo $vuelo): JsonResponse
    {
        $this->exigirAeropuerto($request, $vuelo);
        $d = $request->validate(['estado' => ['required', Rule::in(['CANCELADO', 'PROGRAMADO'])]]);
        $r = $this->programacion->cambiarEstado($vuelo, $d['estado']);

        return response()->json(['data' => VuelosAereos::resumen($r['vuelo']) + ['reservas_liberadas' => $r['reservas_liberadas']]]);
    }

    private function reglas(bool $crear): array
    {
        $req = $crear ? 'required' : 'sometimes';

        return [
            'numero_vuelo' => [$req, 'string', 'max:10'],
            /** Por defecto, el día local de la salida. */
            'fecha' => ['sometimes', 'date'],
            'origen_id' => [$req, 'integer', 'exists:branches,id'], 'destino_id' => [$req, 'integer', 'exists:branches,id'],
            'salida_prog' => [$req, 'date'], 'llegada_prog' => [$req, 'date'],
            'cierre_carga' => ['sometimes', 'nullable', 'date'],
            'matricula' => ['sometimes', 'nullable', 'string', 'max:10'],
            'capacidad_kg' => [$req, 'numeric', 'min:1'], 'capacidad_m3' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ];
    }

    private function exigirAeropuerto(Request $request, Vuelo $v): void
    {
        $permitidas = $this->sucursalesPermitidas($request, 'aire.vuelos');
        if ($permitidas !== null && ! array_intersect([(int) $v->origen_id, (int) $v->destino_id], $permitidas)) {
            abort(403, 'Sin permiso en los aeropuertos de este vuelo.');
        }
    }
}
