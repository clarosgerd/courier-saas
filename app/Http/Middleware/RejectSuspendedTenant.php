<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * StageBACK -- "suspender una empresa" (4.6) tiene que bloquear la empresa
 * de verdad, no solo guardar un estado cosmético: ni el login funciona
 * mientras está suspendida. Va después de `InitializeTenancyByDomain` en
 * la cadena (necesita que el tenant ya esté resuelto).
 */
class RejectSuspendedTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        if (tenant('status') === 'suspended') {
            abort(403, 'Esta empresa está suspendida. Contactate con soporte.');
        }

        return $next($request);
    }
}
