<?php

namespace App\Events;

use App\Models\Shipment;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Evento de dominio (no uno de infraestructura) -- se dispara cuando cambia el status
 * de un envio. Lo escucha SendShipmentStatusNotification para avisarle al mensajero.
 */
class ShipmentStatusChanged
{
    use Dispatchable;

    public function __construct(
        public Shipment $shipment,
        public string $previousStatus,
    ) {}
}
