<?php

namespace App\Support\Rates;

use App\Models\Rate;
use App\Models\Shipment;

/**
 * Peso volumetrico -- un paquete grande pero liviano (ej. una caja de espuma)
 * ocupa espacio real en el vehiculo aunque pese poco; se cobra por el MAYOR entre
 * el peso real y el peso volumetrico (formula estandar del rubro:
 * largo x ancho x alto / divisor, tipicamente /5000 en centimetros).
 * Config global por ahora (1 sola tarifa activa de este tipo) -- no depende de
 * ruta ni comercio, a diferencia de las otras 3 estrategias.
 */
class VolumetricRateStrategy implements RateStrategy
{
    public function supports(Shipment $shipment): bool
    {
        return filled($shipment->length_cm) && filled($shipment->width_cm) && filled($shipment->height_cm);
    }

    public function calculate(Shipment $shipment): ?float
    {
        $rate = Rate::query()->where('type', 'volumetric')->where('active', true)->first();

        if (! $rate || ! $rate->price_per_kg || ! $rate->volumetric_divisor) {
            return null;
        }

        $pesoVolumetrico = ($shipment->length_cm * $shipment->width_cm * $shipment->height_cm) / $rate->volumetric_divisor;
        $pesoFacturable = max((float) ($shipment->weight_kg ?? 0), $pesoVolumetrico);

        return round((float) $rate->price_per_kg * $pesoFacturable, 2);
    }
}
