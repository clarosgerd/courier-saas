<?php

namespace App\Support\Rates;

use App\Models\Guia;
use App\Models\Rate;

/**
 * Fase 2b: retyped a Guia -- el departamento ya no es texto libre en la guía
 * (`shipments.origin_department`), se lee de `ciudad.departamento` vía las
 * relaciones `ciudadOrigen`/`ciudadDestino`. El peso vive en la pieza, no en
 * la guía (a diferencia de `shipments.weight_kg`).
 */
class InterdepartmentalRateStrategy implements RateStrategy
{
    public function supports(Guia $guia): bool
    {
        $origen = $guia->ciudadOrigen?->departamento;
        $destino = $guia->ciudadDestino?->departamento;

        return filled($origen) && filled($destino) && $origen !== $destino;
    }

    public function calculate(Guia $guia): ?float
    {
        $rate = Rate::query()
            ->where('type', 'interdepartamental')
            ->where('origin_city', $guia->ciudadOrigen->departamento)
            ->where('destination_city', $guia->ciudadDestino->departamento)
            ->where('active', true)
            ->first();

        if (! $rate || ! $rate->price_per_kg) {
            return null;
        }

        $pesoFacturable = max((float) ($guia->piezas->first()?->peso_kg ?? 0), 1.0);

        return round((float) $rate->price_per_kg * $pesoFacturable, 2);
    }
}
