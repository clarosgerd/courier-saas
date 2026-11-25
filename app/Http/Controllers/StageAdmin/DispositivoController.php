<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Models\Dispositivo;
use App\Models\RangoNumeracion;
use App\Support\ParametrosEmpresa;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-04 pestaña Dispositivos: celulares de mensajeros (PENDIENTE → ACTIVO o
 * REVOCADO). La app registra el celular en el primer ingreso (`POST /api/dispositivos`) y espera
 * la aprobación; después manda `X-Dispositivo: <identificador>` en cada request (ver
 * `EnsureDispositivoAprobado`). Revocar cierra en el acto las sesiones abiertas desde ese celular.
 */
#[Group('ADM-04 Usuarios y roles', weight: 4)]
class DispositivoController extends Controller
{
    /**
     * App del mensajero: registrar este celular (o actualizar modelo/versión/push si ya es suyo).
     * Responde el estado: PENDIENTE (pantalla de espera), ACTIVO o REVOCADO. Se puede llamar de
     * nuevo para consultar el estado.
     */
    #[BodyParameter('identificador', type: 'string', description: 'ID estable del celular (lo genera la app en la instalación).', required: true)]
    #[BodyParameter('modelo', type: 'string|null', description: 'Modelo detectado (ej. Samsung A14).')]
    #[BodyParameter('plataforma', type: 'string|null', description: 'android / ios.')]
    #[BodyParameter('version_app', type: 'string|null')]
    #[BodyParameter('token_push', type: 'string|null', description: 'Token FCM para notificaciones.')]
    public function registrar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'identificador' => ['required', 'string', 'min:8', 'max:100'],
            'modelo' => ['nullable', 'string', 'max:80'],
            'plataforma' => ['nullable', 'string', 'max:20'],
            'version_app' => ['nullable', 'string', 'max:20'],
            'token_push' => ['nullable', 'string', 'max:4096'],
        ]);
        $user = $request->user();

        $dispositivo = Dispositivo::where('identificador', $d['identificador'])->first();
        if ($dispositivo && $dispositivo->user_id !== $user->id) {
            throw ValidationException::withMessages(['identificador' => 'Este celular está registrado a otro usuario. Pedile a tu supervisor que lo revoque.']);
        }

        $datos = collect($d)->only(['modelo', 'plataforma', 'version_app', 'token_push'])->filter(fn ($v) => $v !== null)->all();
        if ($dispositivo) {
            $dispositivo->update($datos);
        } else {
            $dispositivo = Dispositivo::create(['user_id' => $user->id, 'identificador' => $d['identificador'], 'registrado_en' => now(), ...$datos]);
        }

        return response()->json(['data' => $this->json($dispositivo->fresh('user'))], $dispositivo->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * App del mensajero (con `X-Dispositivo`): los rangos de numeración de ESTE celular, para numerar
     * guías sin conexión. `siguiente` es el próximo libre según el servidor (el mayor número ya
     * sincronizado + 1); el celular sigue desde el mayor entre ese y el suyo propio.
     */
    public function numeracion(Request $request): JsonResponse
    {
        $dispositivo = Dispositivo::where('identificador', (string) $request->header('X-Dispositivo'))
            ->where('user_id', $request->user()->id)->where('estado', 'ACTIVO')->first();
        if (! $dispositivo) {
            throw ValidationException::withMessages(['dispositivo' => 'Mandá el header X-Dispositivo de un celular aprobado.']);
        }
        $rangos = RangoNumeracion::where('dispositivo_id', $dispositivo->id)->where('activo', true)->orderBy('desde')->get();
        $disponibles = $rangos->sum(fn (RangoNumeracion $r) => $r->disponibles());
        $total = $rangos->sum(fn (RangoNumeracion $r) => $r->hasta - $r->desde + 1);

        return response()->json(['data' => [
            'rangos' => $rangos->map(fn (RangoNumeracion $r) => [
                'id' => $r->id, 'tipo' => $r->tipo, 'desde' => $r->desde, 'hasta' => $r->hasta, 'siguiente' => $r->siguiente,
                'disponibles' => $r->disponibles(), 'consumido_pct' => $r->consumidoPct(),
            ])->values(),
            'disponibles' => $disponibles,
            // Avisarle al mensajero que pida más números antes de quedarse sin (sin conexión no puede pedir).
            'aviso' => $rangos->isEmpty() ? 'Este celular no tiene números asignados: pedile un rango a tu supervisor.'
                : ($total > 0 && $disponibles * 100 / $total <= 20 ? "Te quedan {$disponibles} números: pedile más a tu supervisor." : null),
        ]]);
    }

    #[QueryParameter('estado', type: 'string', description: 'PENDIENTE, ACTIVO o REVOCADO.')]
    #[QueryParameter('user_id', type: 'int', description: 'Dispositivos de un usuario ("ver dispositivos" de la pestaña Usuarios).')]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'estado' => ['sometimes', Rule::in(['PENDIENTE', 'ACTIVO', 'REVOCADO'])],
            'user_id' => ['sometimes', 'integer'],
        ]);

        $lista = Dispositivo::with(['user:id,name,role', 'aprobadoPor:id,name', 'revocadoPor:id,name'])
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($f['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->orderByRaw("case estado when 'PENDIENTE' then 1 when 'ACTIVO' then 2 else 3 end")->orderByDesc('registrado_en')
            ->get();

        return response()->json([
            'data' => $lista->map(fn (Dispositivo $d) => $this->json($d)),
            'meta' => [
                'pendientes' => Dispositivo::where('estado', 'PENDIENTE')->count(),
                'exigir_dispositivo' => (bool) ParametrosEmpresa::valor('operacion', 'exigir_dispositivo'),
            ],
        ]);
    }

    public function aprobar(Request $request, Dispositivo $dispositivo): JsonResponse
    {
        if ($dispositivo->estado === 'ACTIVO') {
            throw ValidationException::withMessages(['dispositivo' => 'El celular ya está activo.']);
        }
        $dispositivo->update([
            'estado' => 'ACTIVO', 'aprobado_por' => $request->user()->id, 'aprobado_en' => now(),
            'revocado_por' => null, 'revocado_en' => null, 'motivo_revocacion' => null,
        ]);

        return response()->json(['data' => $this->json($dispositivo->fresh(['user', 'aprobadoPor']))]);
    }

    #[BodyParameter('motivo', type: 'string', description: 'Ej. celular perdido, cambio de equipo.', required: true)]
    public function revocar(Request $request, Dispositivo $dispositivo): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:255']]);
        if ($dispositivo->estado === 'REVOCADO') {
            throw ValidationException::withMessages(['dispositivo' => 'El celular ya está revocado.']);
        }
        $dispositivo->update([
            'estado' => 'REVOCADO', 'revocado_por' => $request->user()->id, 'revocado_en' => now(), 'motivo_revocacion' => $d['motivo'],
        ]);
        // Cierra las sesiones emitidas para ese celular (login con `dispositivo`).
        $cerradas = $dispositivo->user->tokens()->where('name', Dispositivo::nombreToken($dispositivo->identificador))->delete();

        return response()->json(['data' => [...$this->json($dispositivo->fresh(['user', 'revocadoPor'])), 'sesiones_cerradas' => $cerradas]]);
    }

    /** Horas desde un instante escrito por la app ("de reloj": sin convertir de zona). */
    private function horasDesde(?Carbon $valor): ?int
    {
        return $valor ? (int) Carbon::parse($valor->format('Y-m-d H:i:s'))->diffInHours(now()) : null;
    }

    private function json(Dispositivo $d): array
    {
        return [
            'id' => $d->id, 'identificador' => $d->identificador, 'modelo' => $d->modelo, 'plataforma' => $d->plataforma,
            'version_app' => $d->version_app, 'estado' => $d->estado,
            'usuario' => $d->user ? ['id' => $d->user->id, 'nombre' => $d->user->name, 'rol' => $d->user->role] : null,
            'registrado_en' => $d->registrado_en?->toIso8601String(),
            'aprobado' => $d->aprobado_en ? ['por' => $d->aprobadoPor?->name, 'en' => $d->aprobado_en->toIso8601String()] : null,
            'revocado' => $d->revocado_en ? ['por' => $d->revocadoPor?->name, 'en' => $d->revocado_en->toIso8601String(), 'motivo' => $d->motivo_revocacion] : null,
            'ultima_sincronizacion_en' => $d->ultima_sincronizacion_en?->toIso8601String(),
            'horas_sin_sincronizar' => $this->horasDesde($d->ultima_sincronizacion_en),
        ];
    }
}
