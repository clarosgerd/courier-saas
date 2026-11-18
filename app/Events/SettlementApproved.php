<?php

namespace App\Events;

use App\Models\Settlement;
use Illuminate\Foundation\Events\Dispatchable;

/** T20 del plan -- fila "Liquidación COD aprobada" de la matriz de disparo del charter. */
class SettlementApproved
{
    use Dispatchable;

    public function __construct(
        public Settlement $settlement,
    ) {}
}
