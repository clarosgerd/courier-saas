<?php

namespace App\Actions;

use App\Models\Tenant;
use Illuminate\Validation\ValidationException;

/** StageBACK -- reactiva una empresa suspendida, pasa a 'active' (nunca de vuelta a 'trial'). */
class ReactivarEmpresaAction
{
    public function handle(Tenant $tenant): Tenant
    {
        if ($tenant->status !== 'suspended') {
            throw ValidationException::withMessages([
                'status' => ['Esta empresa no está suspendida.'],
            ]);
        }

        $tenant->update(['status' => 'active']);

        return $tenant;
    }
}
