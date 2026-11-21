<?php

namespace App\Actions;

use App\Models\Tenant;

/**
 * StageBACK -- editar una empresa existente. A propósito no incluye
 * `status` (eso son `SuspenderEmpresaAction`/`ReactivarEmpresaAction`,
 * transiciones con su propio nombre/auditoría clara) ni `slug`/`id`
 * (cambiarlo implicaría renombrar la base de datos física del tenant,
 * fuera de alcance).
 */
class ActualizarEmpresaAction
{
    /** @param  array{name?: string, plan_id?: ?int, custom_domain?: ?string, branding_config?: ?array}  $data */
    public function handle(Tenant $tenant, array $data): Tenant
    {
        $tenant->update($data);

        return $tenant;
    }
}
