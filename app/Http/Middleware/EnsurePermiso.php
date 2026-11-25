<?php

namespace App\Http\Middleware;

use App\Support\Permisos\CatalogoPermisos;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADM-04 -- exige el permiso que cubre la ruta (por nombre, ver `CatalogoPermisos`). Va en todo el
 * grupo autenticado de la API de la empresa y reemplaza a los `role:` fijos. Deny-by-default: una
 * ruta fuera del catálogo (y fuera de las libres: login, me, password, logout) solo la pasa un admin.
 * Con `sucursal_id` en el pedido, el permiso tiene que valer en esa sucursal (roles por sucursal);
 * los controladores que resuelven la sucursal de otro modo la controlan con `exigirPermisoEnSucursal`.
 */
class EnsurePermiso
{
    public function handle(Request $request, Closure $next): Response
    {
        $nombre = $request->route()?->getName();
        if (in_array($nombre, CatalogoPermisos::LIBRES, true)) {
            return $next($request);
        }

        $user = $request->user();
        $requeridos = CatalogoPermisos::paraRuta($nombre);
        // Roles por sucursal: si el pedido dice en qué sucursal actúa, el permiso tiene que valer ahí.
        $sucursal = filter_var($request->input('sucursal_id'), FILTER_VALIDATE_INT);
        $permitido = match (true) {
            ! $requeridos => $user?->isAdmin(),
            $sucursal !== false => $user?->tienePermisoEn($sucursal, ...$requeridos),
            default => $user?->tienePermiso(...$requeridos),
        };

        if (! $permitido) {
            return response()->json([
                'message' => 'No tenés permiso para esta acción.',
                'codigo' => 'SIN_PERMISO',
                'permiso' => $requeridos[0] ?? null,
            ], 403);
        }

        return $next($request);
    }
}
