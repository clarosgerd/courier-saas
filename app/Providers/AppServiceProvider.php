<?php

namespace App\Providers;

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
        //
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
