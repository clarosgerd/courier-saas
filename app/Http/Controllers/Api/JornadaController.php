<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\StageAdmin\FlotaController;
use App\Models\InspeccionVehiculo;
use App\Models\Jornada;
use App\Models\Vehiculo;
use App\Models\VehiculoAsignacion;
use App\Support\Flota\EstadoFlota;
use App\Support\Jornadas\ResuelveJornadaDelDia;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-02 inicio de jornada y cierre de km (alimenta ADM-06 F2): vehículo (el
 * asignado, o "Cambiar"), kilometraje con foto del tablero y checklist de inspección. Si algo está
 * mal, el vehículo queda NO APTO en la flota hasta una inspección apta o un mantenimiento
 * correctivo; la jornada igual arranca (decide el supervisor).
 */
#[Group('Jornada del mensajero', weight: 30)]
class JornadaController extends Controller
{
    public function __construct(private ResuelveJornadaDelDia $jornadas = new ResuelveJornadaDelDia) {}

    /**
     * MSG-02 · Lo que la app necesita para la pantalla de inicio de jornada: si ya la inició, el
     * vehículo asignado (placa, km actual y si está apto) y los ítems del checklist.
     */
    public function show(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $jornada = ResuelveJornadaDelDia::actual($userId)?->load('vehiculo');
        $asignado = VehiculoAsignacion::with('vehiculo')->where('user_id', $userId)->vigente()->first()?->vehiculo;

        return response()->json(['data' => [
            'fecha' => ResuelveJornadaDelDia::hoy(),
            /** null si hoy todavía no hay jornada. */
            'jornada' => $jornada ? $this->jornadaJson($jornada) : null,
            /** true si ya registró el km de inicio (la app pasa directo al tablero). */
            'iniciada' => $jornada?->km_inicio !== null,
            /** null si no tiene vehículo asignado: la app pide elegir uno (`vehiculo_id`). */
            'vehiculo_asignado' => $asignado ? [
                'id' => $asignado->id, 'placa' => $asignado->placa, 'tipo_transporte' => $asignado->tipo_transporte,
                'descripcion' => trim(implode(' ', array_filter([$asignado->marca, $asignado->modelo]))) ?: $asignado->descripcion,
                /** El km_inicio no puede ser menor. */
                'km_actual' => EstadoFlota::kmActual($asignado),
                ...EstadoFlota::estado($asignado),
            ] : null,
            /** @var list<array{codigo: string, texto: string}> */
            'checklist' => collect(EstadoFlota::CHECKLIST)->map(fn ($texto, $codigo) => ['codigo' => $codigo, 'texto' => $texto])->values(),
        ]]);
    }

    /** Multipart si van fotos. `checklist` lleva todos los ítems de GET /admin/flota/alertas → meta.checklist. */
    #[BodyParameter('vehiculo_id', type: 'int|null', description: 'Por defecto, el vehículo asignado al mensajero.')]
    #[BodyParameter('km_inicio', type: 'int', description: 'No puede ser menor que el último km del vehículo.', required: true)]
    #[BodyParameter('checklist', type: 'array{luces: bool, frenos: bool, llantas: bool, documentos: bool, casco: bool, caja_carga: bool}', required: true)]
    #[BodyParameter('observaciones', type: 'string|null', description: 'Obligatorio (o foto_falla) si algún ítem está mal.')]
    #[BodyParameter('foto_tablero', type: 'file', description: 'Foto del odómetro.')]
    #[BodyParameter('foto_falla', type: 'file', description: 'Foto de lo que está mal.')]
    public function iniciar(Request $request): JsonResponse
    {
        $user = $request->user();
        $d = $request->validate([
            'vehiculo_id' => ['nullable', 'integer', Rule::exists('vehiculo', 'id')->where('activo', true)],
            'km_inicio' => ['required', 'integer', 'min:0', 'max:9999999'],
            'checklist' => ['required', 'array:'.implode(',', array_keys(EstadoFlota::CHECKLIST))],
            ...collect(EstadoFlota::CHECKLIST)->mapWithKeys(fn ($t, $c) => ["checklist.{$c}" => ['required', 'boolean']])->all(),
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'foto_tablero' => ['sometimes', 'image', 'max:8192'],
            'foto_falla' => ['sometimes', 'image', 'max:8192'],
        ], [], ['km_inicio' => 'kilometraje inicial']);

        $vehiculo = $this->vehiculo($user->id, $d['vehiculo_id'] ?? null);
        $kmActual = EstadoFlota::kmActual($vehiculo);
        if ($kmActual !== null && $d['km_inicio'] < $kmActual) {
            throw ValidationException::withMessages(['km_inicio' => "El vehículo {$vehiculo->placa} ya marcó {$kmActual} km: el kilometraje no puede ser menor."]);
        }
        $checklist = collect(EstadoFlota::CHECKLIST)->mapWithKeys(fn ($t, $c) => [$c => filter_var($d['checklist'][$c], FILTER_VALIDATE_BOOLEAN)])->all();
        $apto = ! in_array(false, $checklist, true);
        if (! $apto && empty($d['observaciones']) && ! $request->hasFile('foto_falla')) {
            throw ValidationException::withMessages(['observaciones' => 'Contá qué está mal (observación o foto).']);
        }

        [$jornada, $inspeccion] = DB::transaction(function () use ($user, $vehiculo, $d, $checklist, $apto, $request) {
            $jornada = $this->jornadas->paraCourier($user->id, $vehiculo->sucursal_id);
            if ($jornada->estado !== 'ABIERTA') {
                // Ya cerró la del día (con su arqueo): este es otro turno (nocturno, una urgencia).
                $jornada = $this->jornadas->nuevoTurno($user->id, $vehiculo->sucursal_id);
            }
            if ($jornada->km_inicio !== null) {
                throw ValidationException::withMessages(['jornada' => 'La jornada de hoy ya está iniciada.']);
            }
            $jornada->update([
                'vehiculo_id' => $vehiculo->id, 'km_inicio' => $d['km_inicio'], 'inicio' => $jornada->inicio ?? now(),
                'foto_km_inicio_path' => $request->file('foto_tablero')?->store("flota/{$vehiculo->id}/tablero", 'local'),
            ]);
            $inspeccion = InspeccionVehiculo::create([
                'jornada_id' => $jornada->id, 'vehiculo_id' => $vehiculo->id, 'user_id' => $user->id,
                'checklist' => $checklist, 'apto' => $apto, 'observaciones' => $d['observaciones'] ?? null,
                'foto_path' => $request->file('foto_falla')?->store("flota/{$vehiculo->id}/inspecciones", 'local'),
                'realizada_en' => now(),
            ]);

            return [$jornada, $inspeccion];
        });

        return response()->json(['data' => [
            'jornada' => $this->jornadaJson($jornada->fresh('vehiculo')),
            'inspeccion' => FlotaController::inspeccionJson($inspeccion->load('user')),
            // Para mostrarle al mensajero: documentos vencidos y alertas del vehículo.
            'avisos' => EstadoFlota::alertas($vehiculo->id)->pluck('detalle')->values(),
        ]], 201);
    }

    #[BodyParameter('km_fin', type: 'int', description: 'No menor que el km de inicio.', required: true)]
    #[BodyParameter('foto_tablero', type: 'file')]
    public function finalizar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'km_fin' => ['required', 'integer', 'min:0', 'max:9999999'],
            'foto_tablero' => ['sometimes', 'image', 'max:8192'],
        ], [], ['km_fin' => 'kilometraje final']);
        $jornada = ResuelveJornadaDelDia::actual($request->user()->id);
        if (! $jornada || $jornada->km_inicio === null) {
            throw ValidationException::withMessages(['jornada' => 'No iniciaste la jornada de hoy.']);
        }
        if ($jornada->km_fin !== null) {
            throw ValidationException::withMessages(['jornada' => 'Ya registraste el kilometraje final de hoy.']);
        }
        if ($d['km_fin'] < $jornada->km_inicio) {
            throw ValidationException::withMessages(['km_fin' => "Arrancaste con {$jornada->km_inicio} km: el final no puede ser menor."]);
        }
        $jornada->update([
            'km_fin' => $d['km_fin'], 'fin' => now(),
            'foto_km_fin_path' => $request->file('foto_tablero')?->store("flota/{$jornada->vehiculo_id}/tablero", 'local'),
        ]);

        return response()->json(['data' => ['jornada' => $this->jornadaJson($jornada->fresh('vehiculo'))]]);
    }

    private function vehiculo(int $userId, ?int $vehiculoId): Vehiculo
    {
        $asignado = VehiculoAsignacion::with('vehiculo')->where('user_id', $userId)->vigente()->first();
        if (! $vehiculoId) {
            if (! $asignado) {
                throw ValidationException::withMessages(['vehiculo_id' => 'No tenés un vehículo asignado: elegí uno.']);
            }

            return $asignado->vehiculo;
        }
        // "Cambiar": otro vehículo, siempre que no esté asignado a otro mensajero.
        $otro = VehiculoAsignacion::with('user:id,name')->where('vehiculo_id', $vehiculoId)->where('user_id', '<>', $userId)->vigente()->first();
        if ($otro) {
            throw ValidationException::withMessages(['vehiculo_id' => "Ese vehículo está asignado a {$otro->user->name}."]);
        }

        return Vehiculo::findOrFail($vehiculoId);
    }

    private function jornadaJson(Jornada $j): array
    {
        return [
            'id' => $j->id, 'fecha' => $j->fecha->toDateString(), 'estado' => $j->estado,
            /** 1 la del día; 2, 3... si abrió otro turno después de cerrar (nocturno, urgencias). */
            'turno' => (int) $j->turno,
            'vehiculo' => $j->vehiculo ? ['id' => $j->vehiculo->id, 'placa' => $j->vehiculo->placa] : null,
            'km_inicio' => $j->km_inicio, 'km_fin' => $j->km_fin,
            'km_recorridos' => $j->km_inicio !== null && $j->km_fin !== null ? $j->km_fin - $j->km_inicio : null,
        ];
    }
}
