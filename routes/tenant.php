<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\ShipmentController;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
|
| Here you can register the tenant routes for your application.
| These routes are loaded by the TenantRouteServiceProvider.
|
| Feel free to customize them however you want. Good luck!
|
*/

Route::middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->group(function () {
    Route::get('/shipments', [ShipmentController::class, 'index'])->name('shipments.index');
});

// API de la empresa courier (login + endpoints protegidos) -- stateless, por eso 'api'
// y no 'web'. InitializeTenancyByDomain resuelve el tenant igual, sin sesion.
Route::middleware([
    'api',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
])->prefix('api')->name('tenant.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');

        Route::get('/shipments', [ShipmentController::class, 'apiIndex'])
            ->middleware('role:admin,operador,despachador,cajero')
            ->name('shipments.index');

        // Admision de guia (ventanilla) -- solo quien puede recibir un envio nuevo.
        Route::post('/shipments', [ShipmentController::class, 'apiStore'])
            ->middleware('role:admin,operador')
            ->name('shipments.store');

        Route::get('/shipments/{shipment}/events', [ShipmentController::class, 'apiEvents'])
            ->middleware('role:admin,operador,despachador,cajero')
            ->name('shipments.events');
    });
});
