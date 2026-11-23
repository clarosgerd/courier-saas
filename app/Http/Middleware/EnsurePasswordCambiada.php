<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mientras el admin siga con la contraseña temporal, todo el panel lo manda a cambiarla. */
class EnsurePasswordCambiada
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user('web')?->debe_cambiar_password) {
            return redirect()->route('empresa.password');
        }

        return $next($request);
    }
}
