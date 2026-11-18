<?php

namespace App\Support\Rates;

use App\Models\Rate;
use App\Models\Shipment;

/** Anillos/zonas urbanas -- la estrategia original (precio fijo por par de ciudades). */
class ZoneRateStrategy implements RateStrategy
{
    public function supports(Shipment $shipment): bool
    {
        return filled($shipment->origin_city) && filled($shipment->destination_city);
    }

    public function calculate(Shipment $shipment): ?float
    {
        $rate = Rate::forRoute($shipment->origin_city, $shipment->destination_city);

        return $rate ? (float) $rate->price : null;
    }
}
