<?php

namespace App\Support\Rates;

use App\Models\Rate;
use App\Models\Shipment;

/**
 * Tarifa plana por comercio (negociada) -- la prioridad mas alta: si el comercio
 * remitente tiene un precio fijo pactado, se usa sin importar ruta/peso/volumen.
 * `merchant_code` es texto libre por ahora (todavia no existe un modelo Comercio
 * real, eso es la WebAPP de Fase 7) -- deja el engranaje listo para cuando exista.
 */
class FlatMerchantRateStrategy implements RateStrategy
{
    public function supports(Shipment $shipment): bool
    {
        return filled($shipment->merchant_code);
    }

    public function calculate(Shipment $shipment): ?float
    {
        $rate = Rate::query()
            ->where('type', 'flat')
            ->where('merchant_code', $shipment->merchant_code)
            ->where('active', true)
            ->first();

        return $rate ? (float) $rate->price : null;
    }
}
