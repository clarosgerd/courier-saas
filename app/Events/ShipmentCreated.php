<?php

namespace App\Events;

use App\Models\Shipment;
use Illuminate\Foundation\Events\Dispatchable;

/** T20 del plan -- fila "Nueva guía creada por comercio" de la matriz de disparo del charter. */
class ShipmentCreated
{
    use Dispatchable;

    public function __construct(
        public Shipment $shipment,
    ) {}
}
