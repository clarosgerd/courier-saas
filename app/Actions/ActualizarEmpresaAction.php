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

    /** Reusada por `EmpresaController::update()` (API) y `Empresas\Show` (StageBACK Livewire). */
    public static function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:150'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plans,id'],
            'custom_domain' => ['sometimes', 'nullable', 'string', 'max:150'],
            'branding_config' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
