<?php

namespace App\Providers;

use App\Http\Middleware\InitializeTenancyForLivewireUpdate;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorErpbo;
use App\Support\Facturacion\FacturadorSimulado;
use App\Support\WhatsApp\LogWhatsAppSender;
use App\Support\WhatsApp\MetaWhatsAppSender;
use App\Support\WhatsApp\WhatsAppSender;
use Dedoc\Scramble\Scramble;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Autogestión del destinatario (fase 8) -- 'log' por defecto hasta
        // que haya credenciales reales de Meta (WHATSAPP_DRIVER=meta).
        $this->app->bind(WhatsAppSender::class, function () {
            if (config('services.whatsapp.driver') !== 'meta') {
                return new LogWhatsAppSender;
            }

            return new MetaWhatsAppSender(
                token: (string) config('services.whatsapp.meta.token'),
                phoneNumberId: (string) config('services.whatsapp.meta.phone_number_id'),
                apiVersion: (string) config('services.whatsapp.meta.api_version'),
                baseUrl: (string) config('services.whatsapp.meta.base_url'),
            );
        });

        // StageADMIN · ADM-13 -- facturación electrónica vía ERPbo; 'simulado' hasta tener su API.
        $this->app->bind(FacturadorElectronico::class, fn () => config('services.facturacion.driver') === 'erpbo'
            ? new FacturadorErpbo
            : new FacturadorSimulado);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureApiDocs();
        $this->configureLivewireUpdateRoute();
        $this->configureViteAssetPaths();
    }

    /**
     * Con `asset_helper_tenancy` activo, dentro de un tenant `asset()` apunta a
     * `/tenancy/assets/...` (archivos del storage de ESE tenant) -- y `@vite` usa
     * `asset()`, así que el CSS/JS compilado de StageWeb daba 404. El build de
     * Vite vive en `public/` y es el mismo para todos: va por `global_asset()`.
     */
    private function configureViteAssetPaths(): void
    {
        Vite::createAssetPathsUsing(fn (string $path, ?bool $secure = null) => global_asset($path));
    }

    /**
     * Esta app sirve StageBACK (dominio central) y StageWeb (dominio de
     * cada tenant) desde el mismo endpoint `/livewire/update` -- hay que
     * resolver el tenant según el Host antes de procesar la actualización
     * del componente, ver `InitializeTenancyForLivewireUpdate`. Llamar a
     * esto en `boot()` de un provider de la app (no de un paquete) hace que
     * corra antes que el `boot()` del propio `HandleRequests` de Livewire
     * (los providers de la app bootean antes que los auto-descubiertos), así
     * que Livewire nunca llega a registrar su ruta default sin esto.
     */
    private function configureLivewireUpdateRoute(): void
    {
        Livewire::setUpdateRoute(fn ($handle, $path) => RouteFacade::post($path, $handle)
            ->middleware(['web', InitializeTenancyForLivewireUpdate::class]));
    }

    /**
     * T08: 2 contratos OpenAPI separados -- central (Admin SaaS, super_admins) y
     * tenant (la API de cada empresa courier). Comparten el mismo path literal
     * (/api/login, etc, distinguidos solo por dominio), asi que el filtro por
     * path que usa Scramble por default no alcanza -- se filtra por el nombre de
     * ruta (central.* / tenant.*, ver routes/api.php y routes/tenant.php).
     */
    private function configureApiDocs(): void
    {
        Scramble::configure()
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), 'tenant.'))
            ->withDocumentTransformers(function ($document) {
                $document->info->title = 'Courier API (tenant)';

                return $document;
            });

        Scramble::registerApi('admin-saas')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), 'central.'))
            ->expose('docs/admin-saas', 'docs/admin-saas.json')
            ->withDocumentTransformers(function ($document) {
                $document->info->title = 'Admin SaaS API';

                return $document;
            });
    }
}
