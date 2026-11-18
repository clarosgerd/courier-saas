<?php

namespace App\Support\Rates;

use App\Models\Rate;
use App\Models\Shipment;

/**
 * Rutas interdepartamentales -- lo que distingue una ruta interdepartamental de
 * una local es el DEPARTAMENTO, no la ciudad (Santa Cruz->Montero es local aunque
 * sean ciudades distintas; Santa Cruz->La Paz es interdepartamental). Precio por
 * kilo, con 1kg como minimo facturable si no se cargo el peso real.
 */
class InterdepartmentalRateStrategy implements RateStrategy
{
    public function supports(Shipment $shipment): bool
    {
        return filled($shipment->origin_department)
            && filled($shipment->destination_department)
            && $shipment->origin_department !== $shipment->destination_department;
    }

    public function calculate(Shipment $shipment): ?float
    {
        $rate = Rate::query()
            ->where('type', 'interdepartamental')
            ->where('origin_city', $shipment->origin_department)
            ->where('destination_city', $shipment->destination_department)
            ->where('active', true)
            ->first();

        if (! $rate || ! $rate->price_per_kg) {
            return null;
        }

        $pesoFacturable = max((float) ($shipment->weight_kg ?? 0), 1.0);

        return round((float) $rate->price_per_kg * $pesoFacturable, 2);
    }
}
