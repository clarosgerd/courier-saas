<?php

use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsureRole;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Stancl\Tenancy\Exceptions\TenantCouldNotBeIdentifiedOnDomainException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['role' => EnsureRole::class, 'idempotent' => EnsureIdempotency::class]);
        // Login web con sesion solo queda StageBACK (admin.*). En el dominio de una empresa el ingreso
        // es la app StageADMIN en React (/admin, token Bearer); `auth` corre despues de
        // InitializeTenancyByDomain, asi que se sabe en cual estamos.
        $middleware->redirectGuestsTo(fn () => tenancy()->initialized ? route('empresa.stageadmin') : route('stageback.login'));
        $middleware->redirectUsersTo(fn () => tenancy()->initialized ? route('empresa.stageadmin') : route('stageback.empresas.index'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (QueryException $e, Request $request) {
            if (($e->errorInfo[0] ?? null) === 'P0001' && preg_match('/ERROR:\s+(.+?)(\n|CONTEXT|\(SQL)/s', $e->getMessage(), $m)
                && ($request->is('api/*') || $request->expectsJson())) {
                return response()->json(['message' => trim($m[1]), 'codigo' => 'REGLA_DE_NEGOCIO', 'errors' => ['regla' => [trim($m[1])]]], 422);
            }

            return null;
        });
        // Subdominio de una empresa que no existe: 404 (no 500).
        $exceptions->render(fn (TenantCouldNotBeIdentifiedOnDomainException $e, Request $request) => $request->is('api/*') || $request->expectsJson()
            ? response()->json(['message' => 'No existe una empresa en este dominio.', 'codigo' => 'EMPRESA_NO_EXISTE'], 404)
            : response('No existe una empresa en este dominio.', 404));
    })->create();
