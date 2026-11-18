<?php

namespace App\Support\Rates;

use App\Models\Shipment;

interface RateStrategy
{
    /** Si esta estrategia tiene sentido para este envio (los datos que necesita estan presentes). */
    public function supports(Shipment $shipment): bool;

    /** Precio calculado, o null si no hay una tarifa configurada para este caso. */
    public function calculate(Shipment $shipment): ?float;
}
