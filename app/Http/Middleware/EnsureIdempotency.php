<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * T45 del plan: "peticiones idempotentes (Idempotency-Key) al recuperar
 * conectividad 4G" -- generico y reutilizable (no solo para el endpoint de
 * guias: los webhooks de T62/T67 van a necesitar lo mismo, lo señalaba la
 * revisión técnica original del charter). Sin header -- no bloquea el
 * request, pero tampoco protege nada: la app movil tiene que mandarlo
 * siempre para que sirva de algo.
 */
class EnsureIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if (! $key) {
            return $next($request);
        }

        $fingerprint = hash('sha256', $request->method().'|'.$request->path().'|'.json_encode($request->all()));

        $existing = IdempotencyKey::find($key);

        if ($existing) {
            if ($existing->fingerprint !== $fingerprint) {
                return response()->json([
                    'message' => 'Esta Idempotency-Key ya se usó con datos distintos.',
                ], 409);
            }

            return response($existing->response_body, $existing->status_code)
                ->header('Content-Type', 'application/json')
                ->header('Idempotency-Replayed', 'true');
        }

        $response = $next($request);

        // Solo se guarda una respuesta que tiene sentido repetir -- un error de
        // servidor (5xx) no es "el efecto ya ocurrió", el cliente debe poder
        // reintentar con la misma key y que corra de nuevo de verdad.
        if ($response->getStatusCode() < 500) {
            IdempotencyKey::create([
                'key' => $key,
                'fingerprint' => $fingerprint,
                'status_code' => $response->getStatusCode(),
                'response_body' => $response->getContent(),
            ]);
        }

        return $response;
    }
}
