<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de la empresa: con la contraseña temporal (usuario invitado o con acceso restablecido) no se
 * opera nada hasta cambiarla -- mismo criterio que `EnsurePasswordCambiada` del panel web. Quedan
 * libres `/me` (para que la app vea la marca), `/password` (para cambiarla) y `/logout`.
 */
class EnsurePasswordCambiadaApi
{
    private const LIBRES = ['tenant.me', 'tenant.password', 'tenant.logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->debe_cambiar_password && ! $request->routeIs(...self::LIBRES)) {
            return response()->json([
                'message' => 'Tenés que cambiar tu contraseña temporal antes de continuar (POST /api/password).',
                'codigo' => 'DEBE_CAMBIAR_PASSWORD',
            ], 403);
        }

        return $next($request);
    }
}
