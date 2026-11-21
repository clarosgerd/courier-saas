<?php

namespace App\Actions;

use App\Models\Tenant;
use Illuminate\Validation\ValidationException;

/**
 * StageBACK -- suspende una empresa de verdad (`RejectSuspendedTenant`
 * bloquea todo lo que pase por `routes/tenant.php`, incluido el login) --
 * no es solo un dato cosmético.
 */
class SuspenderEmpresaAction
{
    public function handle(Tenant $tenant): Tenant
    {
        if ($tenant->status === 'suspended') {
            throw ValidationException::withMessages([
                'status' => ['Esta empresa ya está suspendida.'],
            ]);
        }

        $tenant->update(['status' => 'suspended']);

        return $tenant;
    }
}
