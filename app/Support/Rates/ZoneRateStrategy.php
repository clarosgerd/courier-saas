<?php

namespace App\Support\Rates;

use App\Models\Guia;
use App\Models\Rate;

/** Fase 2b: retyped a Guia -- la ciudad ya no es texto libre, se lee de las relaciones ciudadOrigen/ciudadDestino. */
class ZoneRateStrategy implements RateStrategy
{
    public function supports(Guia $guia): bool
    {
        return filled($guia->ciudadOrigen?->nombre) && filled($guia->ciudadDestino?->nombre);
    }

    public function calculate(Guia $guia): ?float
    {
        $rate = Rate::forRoute($guia->ciudadOrigen->nombre, $guia->ciudadDestino->nombre);

        return $rate ? (float) $rate->price : null;
    }
}
