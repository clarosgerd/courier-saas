<?php

namespace App\Http\Middleware;

use App\Support\Plataforma\VersionApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Control de versión de las apps móviles (NexsolCargo Messenger, ...). La app manda en cada request
 * `X-App: nc-messenger` y `X-App-Version: 1.2.3`:
 * - si le falta una versión mayor o menor → 426 APP_DESACTUALIZADA (también en el login): la app va
 *   a la pantalla de actualización con `apk_url`;
 * - si solo le falta un parche → sigue, con `X-App-Actualizacion: OPCIONAL` para mostrar el aviso;
 * - y se anota la versión en el usuario (`users.version_app`) cuando cambia.
 * Sin `X-App` (paneles web, StageADMIN, StageLOG, ...) no hace nada.
 */
class EnsureVersionApp
{
    /** Consultar la versión vigente siempre se puede: es lo que usa la pantalla de actualización. */
    private const LIBRES = ['tenant.public.apps.version'];

    public function handle(Request $request, Closure $next): Response
    {
        $app = VersionApp::app($request->header('X-App'));
        if (! $app || in_array($request->route()?->getName(), self::LIBRES, true)) {
            return $next($request);
        }

        $estado = VersionApp::estado($app, $request->header('X-App-Version') ?: '');
        if ($estado['actualizacion'] === VersionApp::OBLIGATORIA) {
            return response()->json([
                'message' => "Hay una versión nueva de {$app['nombre']} ({$app['version']}). Actualizá la app para seguir trabajando.",
                'codigo' => 'APP_DESACTUALIZADA',
                ...$estado,
            ], 426);
        }

        $response = $next($request);

        // Después de `auth:sanctum` (grupo interno): si el request era de un usuario logueado, su
        // versión queda registrada. Solo escribe cuando cambia.
        $user = $request->user();
        if ($user && $user->version_app !== $estado['version_instalada']) {
            $user->forceFill(['version_app' => $estado['version_instalada'], 'version_app_en' => now()])->saveQuietly();
        }

        $response->headers->set('X-App-Version-Vigente', $app['version']);
        $response->headers->set('X-App-Actualizacion', $estado['actualizacion']);

        return $response;
    }
}
