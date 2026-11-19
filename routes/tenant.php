<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\MerchantController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\SettlementController;
use App\Http\Controllers\ShipmentController;
use App\Http\Controllers\StoreWebhookController;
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

    // T52: cotizador y tracking publicos (sin login) para la landing/WebAPP --
    // throttle aparte (mas generoso que login, pero evita scraping/DoS basico
    // contra el motor de tarifas y el lookup por tracking_number).
    Route::middleware('throttle:30,1')->prefix('public')->name('public.')->group(function () {
        Route::post('/quote', [PublicController::class, 'quote'])->name('quote');
        Route::get('/tracking/{trackingNumber}', [PublicController::class, 'tracking'])->name('tracking');
    });

    // T67: intake de pedidos Shopify/WooCommerce -- publico (esas plataformas no
    // pueden loguearse como un usuario), el webhookToken en la URL identifica al
    // comercio y la firma HMAC de cada plataforma lo autentica de verdad.
    Route::middleware('throttle:60,1')->prefix('webhooks')->name('webhooks.')->group(function () {
        Route::post('/shopify/{webhookToken}', [StoreWebhookController::class, 'shopify'])->name('shopify');
        Route::post('/woocommerce/{webhookToken}', [StoreWebhookController::class, 'woocommerce'])->name('woocommerce');
    });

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

        // Etiqueta PDF (T21) -- mismos roles que ven la guia.
        Route::get('/shipments/{shipment}/label', [ShipmentController::class, 'label'])
            ->middleware('role:admin,operador,despachador,cajero')
            ->name('shipments.label');

        // Sync offline-first de la app del mensajero (T45) -- estado + POD + GPS,
        // idempotente (ver EnsureIdempotency). El controller valida ademas que
        // un mensajero solo toque sus propias guias.
        Route::post('/shipments/{shipment}/record-event', [ShipmentController::class, 'recordEvent'])
            ->middleware(['role:admin,despachador,mensajero', 'idempotent'])
            ->name('shipments.record-event');

        // Manifiestos y bodega (T19) -- solo despachador/admin maneja esto.
        Route::middleware('role:admin,despachador')->prefix('manifests')->name('manifests.')->group(function () {
            Route::get('/', [ManifestController::class, 'index'])->name('index');
            Route::post('/', [ManifestController::class, 'store'])->name('store');
            Route::get('/{manifest}', [ManifestController::class, 'show'])->name('show');
            Route::post('/{manifest}/shipments', [ManifestController::class, 'addShipment'])->name('add-shipment');
            Route::post('/{manifest}/dispatch', [ManifestController::class, 'dispatch'])->name('dispatch');
            Route::post('/{manifest}/receive', [ManifestController::class, 'receive'])->name('receive');
        });

        // Liquidaciones COD (T22) -- cierra cajero, aprueba solo admin (separacion
        // de funciones, prevencion de fraude interno, mismo criterio que el charter
        // pide para cambios de tarifa).
        Route::prefix('settlements')->name('settlements.')->group(function () {
            Route::middleware('role:admin,cajero')->group(function () {
                Route::get('/', [SettlementController::class, 'index'])->name('index');
                Route::get('/{settlement}', [SettlementController::class, 'show'])->name('show');
                Route::post('/', [SettlementController::class, 'store'])->name('store');
            });

            Route::post('/{settlement}/approve', [SettlementController::class, 'approve'])
                ->middleware('role:admin')
                ->name('approve');
        });

        // Auditoria (T23) -- exclusivo admin (el charter dice admin/supervisor,
        // no existe rol supervisor en nuestro modelo de 5 roles).
        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->middleware('role:admin')
            ->name('audit-logs.index');

        // API para comercios (T62) -- siempre scoped al propio comercio
        // autenticado (ver MerchantController), nunca confía en un merchant_id
        // del request.
        Route::middleware('role:merchant')->prefix('merchant')->name('merchant.')->group(function () {
            Route::get('/shipments', [MerchantController::class, 'shipments'])->name('shipments.index');
            Route::post('/shipments', [MerchantController::class, 'storeShipment'])->name('shipments.store');
            Route::post('/shipments/bulk', [MerchantController::class, 'bulkUpload'])->name('shipments.bulk');
            Route::get('/bulk-uploads', [MerchantController::class, 'bulkUploads'])->name('bulk-uploads.index');
            Route::get('/account-statement', [MerchantController::class, 'accountStatement'])->name('account-statement');
            Route::patch('/webhook', [MerchantController::class, 'updateWebhook'])->name('webhook.update');
            Route::patch('/integrations', [MerchantController::class, 'updateIntegrations'])->name('integrations.update');
            Route::get('/api-keys', [MerchantController::class, 'apiKeys'])->name('api-keys.index');
            Route::post('/api-keys', [MerchantController::class, 'storeApiKey'])->name('api-keys.store');
            Route::delete('/api-keys/{tokenId}', [MerchantController::class, 'destroyApiKey'])->name('api-keys.destroy');
        });
    });
});
