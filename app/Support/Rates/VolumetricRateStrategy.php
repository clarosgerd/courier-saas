<?php

namespace App\Support\Rates;

use App\Models\Guia;
use App\Models\Rate;

/**
 * Fase 2b: retyped a Guia -- largo/ancho/alto viven en la pieza (`pieza.*_cm`),
 * no en la guía. Lee `$guia->piezas->first()`; para cotizar sin persistir
 * nada (PublicController::quote) el caller tiene que dejar esa relación ya
 * cargada en memoria con `setRelation()` -- una guía sin guardar no tiene
 * `id` todavía, así que un `hasMany` real no encontraría nada.
 */
class VolumetricRateStrategy implements RateStrategy
{
    public function supports(Guia $guia): bool
    {
        $pieza = $guia->piezas->first();

        return $pieza && filled($pieza->largo_cm) && filled($pieza->ancho_cm) && filled($pieza->alto_cm);
    }

    public function calculate(Guia $guia): ?float
    {
        $rate = Rate::query()->where('type', 'volumetric')->where('active', true)->first();

        if (! $rate || ! $rate->price_per_kg || ! $rate->volumetric_divisor) {
            return null;
        }

        $pieza = $guia->piezas->first();
        $pesoVolumetrico = ($pieza->largo_cm * $pieza->ancho_cm * $pieza->alto_cm) / $rate->volumetric_divisor;
        $pesoFacturable = max((float) ($pieza->peso_kg ?? 0), $pesoVolumetrico);

        return round((float) $rate->price_per_kg * $pesoFacturable, 2);
    }
}
