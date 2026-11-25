<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CatalogoCentralController;
use App\Http\Controllers\Api\EmpresaController;
use App\Http\Controllers\Api\MetaWebhookController;
use App\Http\Controllers\Api\SuperAdminAuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API central (Admin SaaS) -- super_admins, dominio central
|--------------------------------------------------------------------------
*/

// Todas las apps (central + cada tenant) comparten el mismo codebase, distinguidas solo
// por el Host -- sin esto, /api/login tambien matchearia en un subdominio de tenant y
// autenticaria contra super_admins en vez de 404ear.
Route::domain(parse_url(config('app.url'), PHP_URL_HOST))->name('central.')->group(function () {
    Route::post('/login', [SuperAdminAuthController::class, 'login'])->name('login');

    // ADM-15: webhook de Meta (WhatsApp Cloud API) -- uno solo para toda la plataforma; la firma
    // X-Hub-Signature-256 lo autentica y cada aviso se enruta a su empresa por el wamid.
    Route::get('/webhooks/meta/whatsapp', [MetaWebhookController::class, 'verificar'])->name('webhooks.meta.verificar');
    Route::post('/webhooks/meta/whatsapp', [MetaWebhookController::class, 'recibir'])->middleware('throttle:600,1')->name('webhooks.meta.recibir');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [SuperAdminAuthController::class, 'logout'])->name('logout');
        Route::get('/me', [SuperAdminAuthController::class, 'me'])->name('me');

        // StageBACK -- empresas afiliadas (T39).
        Route::get('/empresas', [EmpresaController::class, 'index'])->name('empresas.index');
        Route::post('/empresas', [EmpresaController::class, 'store'])->name('empresas.store');
        Route::get('/empresas/{tenant}', [EmpresaController::class, 'show'])->name('empresas.show');
        Route::patch('/empresas/{tenant}', [EmpresaController::class, 'update'])->name('empresas.update');
        Route::post('/empresas/{tenant}/suspender', [EmpresaController::class, 'suspender'])->name('empresas.suspender');
        Route::post('/empresas/{tenant}/reactivar', [EmpresaController::class, 'reactivar'])->name('empresas.reactivar');
        Route::get('/empresas/{tenant}/uso', [EmpresaController::class, 'uso'])->name('empresas.uso');
        Route::get('/empresas/{tenant}/salud', [EmpresaController::class, 'salud'])->name('empresas.salud');

        // StageBACK -- catálogos/plantillas realmente centralizados (4.6).
        Route::get('/catalogos', [CatalogoCentralController::class, 'tipos'])->name('catalogos.tipos');
        Route::get('/catalogos/{tipo}', [CatalogoCentralController::class, 'index'])->name('catalogos.index');
        Route::post('/catalogos/{tipo}', [CatalogoCentralController::class, 'store'])->name('catalogos.store');
        Route::patch('/catalogos/{tipo}/{clave}', [CatalogoCentralController::class, 'update'])->name('catalogos.update');
        Route::post('/catalogos/{tipo}/sincronizar', [CatalogoCentralController::class, 'sincronizar'])->name('catalogos.sincronizar');
    });
});
