<?php

namespace App\Actions;

use App\Events\SettlementApproved;
use App\Models\Settlement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** T22 del plan -- el "aprobador" del criterio de aceptacion. Separado de crear la liquidacion a proposito. */
class ApproveSettlementAction
{
    public function handle(Settlement $settlement): Settlement
    {
        if ($settlement->status !== 'pending') {
            throw ValidationException::withMessages([
                'settlement' => ['Esta liquidación ya fue aprobada.'],
            ]);
        }

        $settlement->update([
            'status' => 'reconciled',
            'reconciled_at' => now(),
            'reconciled_by' => Auth::id(),
        ]);

        SettlementApproved::dispatch($settlement);

        return $settlement;
    }
}
