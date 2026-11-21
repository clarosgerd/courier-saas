<?php

namespace App\Providers;

use App\Support\WhatsApp\LogWhatsAppSender;
use App\Support\WhatsApp\MetaWhatsAppSender;
use App\Support\WhatsApp\WhatsAppSender;
use Dedoc\Scramble\Scramble;
use Illuminate\Routing\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureApiDocs();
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
