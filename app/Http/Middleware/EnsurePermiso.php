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
        $permitido = $requeridos ? $user?->tienePermiso(...$requeridos) : $user?->isAdmin();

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
