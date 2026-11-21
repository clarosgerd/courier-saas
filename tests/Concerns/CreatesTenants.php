<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
        // Si el último request real del test fue contra un dominio de
        // tenant (ej. el login del admin recién creado), el "default
        // connection" del proceso se queda en 'tenant' -- Laravel no lo
        // revierte solo al terminar un request simulado de test (sí lo hace
        // en produccion, vía el ciclo de vida real de un request). Sin esto,
        // las queries de limpieza de abajo (sobre `tenants`/`domains`,
        // tablas centrales) corrían contra la BD del tenant por error --
        // bug real encontrado escribiendo el test de alta de empresa.
        tenancy()->end();

        foreach ($this->createdTenantIds as $id) {
            $this->dropTenantDatabaseConRetry($id);

            // Borrar la BD no borra esto -- es un directorio en disco aparte
            // (FilesystemTenancyBootstrapper, suffix_base 'tenant'). Sin esto,
            // cualquier test que escriba al storage del tenant (ej. las etiquetas
            // PDF de T21) deja basura real en disco para siempre.
            File::deleteDirectory(storage_path("tenant{$id}"));
        }

        $this->createdTenantIds = [];
    }

    /**
     * Flakiness real ya documentada (fase 10, StageAIR) y vuelta a encontrar
     * (StageBACK, alta de empresa): si un test hizo una request HTTP real
     * contra el dominio de este tenant (login, etc.), `reconnectToCentral()`
     * (stancl/tenancy) purga la conexión del lado de PHP, pero contra un
     * Postgres remoto (no local) el cierre real del socket en el servidor
     * puede tardar un instante más -- un solo intento de `pg_terminate_backend`
     * + `DROP DATABASE` inmediato a veces todavía ve "Object in use".
     *
     * Ojo con un intento fallido a medias: `Tenant::delete()` borra la fila
     * de `tenants` (se confirma sola, fuera de cualquier transacción) ANTES
     * de disparar el evento `TenantDeleted` que corre `DeleteDatabase` -- si
     * ese job revienta con "Object in use", la fila ya quedó borrada pero la
     * BD física queda huérfana (encontrado de verdad reintentando con
     * `Tenant::find($id)?->delete()`: la segunda vuelta no encuentra fila y
     * no vuelve a intentar el DROP). Por eso acá se borra la fila y se
     * manda el DROP DATABASE por separado, cada uno con su propio reintento.
     */
    private function dropTenantDatabaseConRetry(string $id, int $intentos = 3): void
    {
        // DROP DATABASE no admite bind params para el nombre -- se valida el
        // formato a mano antes de interpolar (mismo patron que ya exige la
        // alta real de una empresa en produccion, CrearEmpresaAction).
        if (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $id)) {
            throw new \InvalidArgumentException("Id de tenant con formato invalido: {$id}");
        }

        // Conexión central explícita (no "la default") -- más robusto todavía
        // que solo `tenancy()->end()` si algo más la deja mal puesta.
        $central = DB::connection(config('tenancy.database.central_connection'));
        $central->table('domains')->where('tenant_id', $id)->delete();
        $central->table('tenants')->where('id', $id)->delete();

        for ($intento = 1; $intento <= $intentos; $intento++) {
            $central->statement('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()', ["tenant_{$id}"]);

            try {
                $central->statement('DROP DATABASE IF EXISTS "tenant_'.$id.'"');

                return;
            } catch (QueryException $e) {
                if ($intento === $intentos || ! str_contains($e->getMessage(), 'Object in use')) {
                    throw $e;
                }
                usleep(300_000);
            }
        }
    }
}
