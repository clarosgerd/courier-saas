<?php

namespace App\Actions;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * StageBACK -- "monitoreo" (4.6): errores y salud de una empresa. `uso`
 * (`CalcularUsoEmpresaAction`) ya cubre la parte de uso -- esto cubre las
 * otras dos.
 *
 * `failed_jobs` es central (la conexión 'failed' de `config/queue.php`
 * resuelve siempre a la conexión nombrada 'pgsql', nunca a 'tenant' --
 * `QueueTenancyBootstrapper` de stancl/tenancy inyecta `tenant_id` en el
 * payload de cualquier job despachado con tenancy activa, así que un solo
 * fallo central ya identifica de qué empresa es). El filtro es en PHP, no
 * en SQL (`payload::jsonb ->> 'tenant_id'` revienta contra pagos reales:
 * un listener que serializa un modelo Eloquent en su payload lleva bytes
 * NUL de la serialización de propiedades privadas de PHP, que el parser
 * jsonb de Postgres no acepta -- `json_decode()` de PHP no tiene ese
 * problema).
 */
class EvaluarSaludEmpresaAction
{
    /** @return array{bd_alcanzable: bool, jobs_fallidos_total: int, jobs_fallidos_24h: int, ultimo_error: ?array{mensaje: string, fecha: string}} */
    public function handle(Tenant $tenant): array
    {
        $central = config('tenancy.database.central_connection');

        $fallos = DB::connection($central)->table('failed_jobs')
            ->select(['payload', 'exception', 'failed_at'])
            ->orderByDesc('failed_at')
            ->get()
            ->filter(function ($fila) use ($tenant) {
                $payload = json_decode($fila->payload, true);

                return ($payload['tenant_id'] ?? null) === $tenant->getKey();
            });

        $hace24h = Carbon::now()->subHours(24);
        $ultimo = $fallos->first();

        return [
            'bd_alcanzable' => $this->probarConexion($tenant),
            'jobs_fallidos_total' => $fallos->count(),
            'jobs_fallidos_24h' => $fallos->filter(fn ($fila) => Carbon::parse($fila->failed_at)->gte($hace24h))->count(),
            'ultimo_error' => $ultimo ? [
                'mensaje' => Str::limit(explode("\n", $ultimo->exception)[0], 300),
                'fecha' => $ultimo->failed_at,
            ] : null,
        ];
    }

    private function probarConexion(Tenant $tenant): bool
    {
        try {
            tenancy()->initialize($tenant);
            DB::connection()->getPdo();

            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            tenancy()->end();
        }
    }
}
