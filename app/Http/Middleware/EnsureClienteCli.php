<?php

namespace App\Http\Middleware;

use App\Models\ClienteUsuario;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * StageCLI: resuelve el cliente del usuario autenticado (su fila activa en `cliente_usuario`) y lo
 * deja en el request; los controladores del portal lo toman de ahí, nunca de un id del pedido.
 * Un cliente que todavía no está ACTIVO (solicitud pendiente, rechazada o cuenta bloqueada) solo
 * usa las rutas de `SIN_ACTIVAR`: ver su estado, cotizar y salir.
 */
class EnsureClienteCli
{
    public const SIN_ACTIVAR = ['tenant.cli.me', 'tenant.cli.logout', 'tenant.cli.cotizar', 'tenant.cli.catalogos', 'tenant.cli.zonas.ubicar'];

    public function handle(Request $request, Closure $next): Response
    {
        $cu = ClienteUsuario::with('cliente')->where('user_id', $request->user()?->id)->where('activo', true)->first();
        if (! $cu || ! $cu->cliente) {
            return response()->json(['message' => 'Tu usuario no tiene una cuenta de cliente activa.', 'codigo' => 'SIN_CUENTA_CLIENTE'], 403);
        }
        if ($cu->cliente->estado !== 'ACTIVO' && ! in_array($request->route()?->getName(), self::SIN_ACTIVAR, true)) {
            return response()->json([
                'message' => match ($cu->cliente->estado) {
                    'PENDIENTE' => 'Tu cuenta todavía no está activa: te avisaremos por WhatsApp cuando la aprueben.',
                    'RECHAZADO' => 'Tu solicitud de cuenta fue rechazada.',
                    default => 'Tu cuenta está bloqueada. Contactá a la empresa.',
                },
                'codigo' => 'CLIENTE_NO_ACTIVO',
                'estado' => $cu->cliente->estado,
            ], 403);
        }
        $request->attributes->set('cliente_usuario', $cu);

        return $next($request);
    }
}
