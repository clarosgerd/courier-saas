<?php

namespace App\Http\Middleware;

use App\Models\Dispositivo;
use App\Support\ParametrosEmpresa;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADM-04 · Dispositivos -- la app del mensajero manda `X-Dispositivo: <identificador>` en cada
 * request. Si viene: el celular tiene que ser del usuario y estar ACTIVO (si está pendiente o
 * revocado → 403 con `codigo`), y se anota la última sincronización. Si no viene y la empresa
 * exige dispositivo (`operacion.exigir_dispositivo`), un mensajero no opera (403
 * DISPOSITIVO_REQUERIDO). Siempre libres: perfil, contraseña, logout y el registro del celular.
 */
class EnsureDispositivoAprobado
{
    private const LIBRES = ['tenant.logout', 'tenant.me', 'tenant.password', 'tenant.dispositivos.registrar'];

    private const MENSAJES = [
        'DISPOSITIVO_NO_REGISTRADO' => 'Este celular no está registrado. Registralo desde la app.',
        'DISPOSITIVO_AJENO' => 'Este celular está registrado a otro usuario.',
        'DISPOSITIVO_PENDIENTE' => 'Este celular espera la aprobación de tu supervisor.',
        'DISPOSITIVO_REVOCADO' => 'Este celular fue desactivado. Hablá con tu supervisor.',
        'DISPOSITIVO_REQUERIDO' => 'La app del mensajero tiene que usarse desde un celular registrado y aprobado.',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || in_array($request->route()?->getName(), self::LIBRES, true)) {
            return $next($request);
        }

        $identificador = trim((string) $request->header('X-Dispositivo'));
        if ($identificador === '') {
            return $user->role === 'mensajero' && ParametrosEmpresa::valor('operacion', 'exigir_dispositivo')
                ? $this->rechazar('DISPOSITIVO_REQUERIDO')
                : $next($request);
        }

        $dispositivo = Dispositivo::where('identificador', $identificador)->first();
        $codigo = match (true) {
            ! $dispositivo => 'DISPOSITIVO_NO_REGISTRADO',
            $dispositivo->user_id !== $user->id => 'DISPOSITIVO_AJENO',
            $dispositivo->estado === 'PENDIENTE' => 'DISPOSITIVO_PENDIENTE',
            $dispositivo->estado === 'REVOCADO' => 'DISPOSITIVO_REVOCADO',
            default => null,
        };
        if ($codigo) {
            return $this->rechazar($codigo);
        }

        // Última sincronización (como mucho una escritura por minuto). Hora "de reloj": se compara sin
        // convertir de zona (la base la devuelve con el offset de su sesión, ver Reporte::fecha).
        $ultima = $dispositivo->ultima_sincronizacion_en?->format('Y-m-d H:i:s');
        if (! $ultima || $ultima < now()->subMinute()->format('Y-m-d H:i:s')) {
            $dispositivo->update(['ultima_sincronizacion_en' => now()]);
        }

        return $next($request);
    }

    private function rechazar(string $codigo): Response
    {
        return response()->json(['message' => self::MENSAJES[$codigo], 'codigo' => $codigo], 403);
    }
}
