<?php

namespace App\Events;

use App\Models\Shipment;
use Illuminate\Foundation\Events\Dispatchable;

/** T20 del plan -- fila "Ruta asignada a mensajero" de la matriz de disparo del charter. */
class ShipmentCourierAssigned
{
    use Dispatchable;

    public function __construct(
        public Shipment $shipment,
    ) {}
}
