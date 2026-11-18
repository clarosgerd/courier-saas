<?php

namespace App\Support\Rates;

use App\Models\Shipment;

/**
 * Orquesta las 4 estrategias del charter, en orden de prioridad real de negocio:
 * 1. Tarifa plana por comercio -- un precio negociado pisa cualquier otra regla.
 * 2. Interdepartamental -- cruza de departamento, se cobra por peso.
 * 3. Volumetrico -- paquete grande/liviano, tambien por peso (el mayor entre
 *    real y volumetrico).
 * 4. Zona urbana -- el default para el resto (misma ciudad/departamento).
 * La primera estrategia que soporta el envio Y tiene una tarifa configurada
 * gana; si ninguna tiene tarifa configurada, null (el caller decide el default,
 * hoy 0 -- ver Shipment::booted()).
 */
class RateResolver
{
    /** @var list<RateStrategy> */
    private array $strategies;

    public function __construct()
    {
        $this->strategies = [
            new FlatMerchantRateStrategy,
            new InterdepartmentalRateStrategy,
            new VolumetricRateStrategy,
            new ZoneRateStrategy,
        ];
    }

    public function resolve(Shipment $shipment): ?float
    {
        foreach ($this->strategies as $strategy) {
            if (! $strategy->supports($shipment)) {
                continue;
            }

            $precio = $strategy->calculate($shipment);
            if ($precio !== null) {
                return $precio;
            }
        }

        return null;
    }
}
