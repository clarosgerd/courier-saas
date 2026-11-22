<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Symfony\Component\HttpFoundation\Response;

/**
 * Livewire registra `POST /livewire/update` (el endpoint que atiende cada
 * `wire:click`/`wire:model`) con el middleware group `web`, sin pasar por
 * `InitializeTenancyByDomain` -- esta app sirve StageBACK (dominio central)
 * y StageWeb (dominio de cada tenant) desde ese mismo endpoint único, así
 * que hay que resolver el tenant a mano según el Host de cada request antes
 * de dejar pasar la actualización del componente, o una isla reactiva de
 * StageWeb (cotizador/tracking) acabaría leyendo/escribiendo contra la
 * conexión central en vez de la BD del tenant correcto.
 *
 * Reusa `InitializeTenancyByDomain` tal cual (nunca reimplementar esa
 * lógica) -- solo decide si corresponde invocarla según el Host.
 */
class InitializeTenancyForLivewireUpdate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getHost(), config('tenancy.central_domains'), true)) {
            return $next($request);
        }

        return app(InitializeTenancyByDomain::class)->handle($request, function ($request) use ($next) {
            if (tenant('status') === 'suspended') {
                abort(403, 'Esta empresa está suspendida. Contactate con soporte.');
            }

            return $next($request);
        });
    }
}
