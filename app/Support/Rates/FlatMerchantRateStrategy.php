<?php

namespace App\Support\Rates;

use App\Models\Rate;
use App\Models\Shipment;

/**
 * Tarifa plana por comercio (negociada) -- la prioridad mas alta: si el comercio
 * remitente tiene un precio fijo pactado, se usa sin importar ruta/peso/volumen.
 * `merchant_id` es un `user` real con `role=merchant` (T62 -- retrofit sobre el
 * `merchant_code` de texto libre de T17, siguiendo el modelo del charter).
 */
class FlatMerchantRateStrategy implements RateStrategy
{
    public function supports(Shipment $shipment): bool
    {
        return filled($shipment->merchant_id);
    }

    public function calculate(Shipment $shipment): ?float
    {
        $rate = Rate::query()
            ->where('type', 'flat')
            ->where('merchant_id', $shipment->merchant_id)
            ->where('active', true)
            ->first();

        return $rate ? (float) $rate->price : null;
    }
}
