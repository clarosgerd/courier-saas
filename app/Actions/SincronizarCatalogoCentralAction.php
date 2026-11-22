<?php

namespace App\Actions;

use App\Models\Tenant;
use App\Support\CatalogoCentralRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Empuja el maestro de un catálogo/plantilla desde central_db hacia una
 * empresa puntual o hacia todas (push on-demand, decisión del usuario para
 * StageBACK 4.6). Solo upsert -- nunca DELETE del lado del tenant: datos
 * reales ya pueden referenciar un código por FK (`guia.ciudad_origen_id`,
 * `pieza.tipo_carga`, etc.), borrar ahí sería una operación manual aparte,
 * no de este flujo.
 */
class SincronizarCatalogoCentralAction
{
    /** @return array{tipo: string, tenants_actualizados: int, filas: int} */
    public function handle(string $tipo, ?Tenant $soloEsteTenant = null): array
    {
        $config = CatalogoCentralRegistry::TIPOS[$tipo]
            ?? throw new \InvalidArgumentException("Catálogo desconocido: {$tipo}");

        $central = config('tenancy.database.central_connection');

        $filas = DB::connection($central)->table($tipo)->get($config['columnas'])
            ->map(fn ($fila) => (array) $fila)
            ->all();

        if ($filas === []) {
            return ['tipo' => $tipo, 'tenants_actualizados' => 0, 'filas' => 0];
        }

        $tenants = $soloEsteTenant ? collect([$soloEsteTenant]) : Tenant::on($central)->get();
        $actualizar = array_values(array_diff($config['columnas'], $config['unique_by']));

        foreach ($tenants as $tenant) {
            tenancy()->initialize($tenant);
            try {
                DB::table($tipo)->upsert($filas, $config['unique_by'], $actualizar);
            } finally {
                tenancy()->end();
            }
        }

        return ['tipo' => $tipo, 'tenants_actualizados' => $tenants->count(), 'filas' => count($filas)];
    }
}
