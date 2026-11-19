<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use Illuminate\Support\Facades\File;

/**
 * Crea/borra tenants REALES (BD de Postgres de verdad por cada uno, via
 * stancl/tenancy) -- a proposito, nada de mocks: es justo lo que hay que probar
 * (aislamiento entre tenants, R06 del plan). Guardar los ids creados y borrarlos
 * en tearDown para no acumular BDs de prueba en el Postgres compartido.
 */
trait CreatesTenants
{
    protected array $createdTenantIds = [];

    protected function createTenant(string $id): Tenant
    {
        $tenant = Tenant::create(['id' => $id]);
        $tenant->domains()->create(['domain' => "{$id}.courier-saas.test"]);

        $this->createdTenantIds[] = $id;

        return $tenant;
    }

    protected function cleanupTenants(): void
    {
        foreach ($this->createdTenantIds as $id) {
            Tenant::find($id)?->delete();

            // Borrar la BD no borra esto -- es un directorio en disco aparte
            // (FilesystemTenancyBootstrapper, suffix_base 'tenant'). Sin esto,
            // cualquier test que escriba al storage del tenant (ej. las etiquetas
            // PDF de T21) deja basura real en disco para siempre.
            File::deleteDirectory(storage_path("tenant{$id}"));
        }

        $this->createdTenantIds = [];
    }
}
