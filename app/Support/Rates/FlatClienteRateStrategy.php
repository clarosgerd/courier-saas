<?php

namespace App\Support\Rates;

use App\Models\Guia;
use App\Models\Rate;

/**
 * Reemplaza FlatMerchantRateStrategy (T62 -> fase 2b: `rates.merchant_id`
 * pasó a `cliente_id`). Tarifa plana por cliente (negociada) -- la prioridad
 * mas alta: si el cliente remitente tiene un precio fijo pactado, se usa sin
 * importar ruta/peso/volumen.
 */
class FlatClienteRateStrategy implements RateStrategy
{
    public function supports(Guia $guia): bool
    {
        return filled($guia->cliente_id);
    }

    public function calculate(Guia $guia): ?float
    {
        $rate = Rate::query()
            ->where('type', 'flat')
            ->where('cliente_id', $guia->cliente_id)
            ->where('active', true)
            ->first();

        return $rate ? (float) $rate->price : null;
    }
}
