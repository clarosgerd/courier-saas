<?php

namespace App\Support\Rates;

use App\Models\Guia;

/**
 * Orquesta las 4 estrategias (fase 2b: retyped a Guia, misma prioridad real
 * de negocio que antes sobre Shipment):
 * 1. Tarifa plana por cliente -- un precio negociado pisa cualquier otra regla.
 * 2. Interdepartamental -- cruza de departamento (vía ciudad.departamento), se cobra por peso.
 * 3. Volumetrico -- por peso, el mayor entre real y volumetrico (lee la primera pieza).
 * 4. Zona urbana -- el default para el resto (misma ciudad/departamento).
 */
class RateResolver
{
    /** @var list<RateStrategy> */
    private array $strategies;

    public function __construct()
    {
        $this->strategies = [
            new FlatClienteRateStrategy,
            new InterdepartmentalRateStrategy,
            new VolumetricRateStrategy,
            new ZoneRateStrategy,
        ];
    }

    public function resolve(Guia $guia): ?float
    {
        foreach ($this->strategies as $strategy) {
            if (! $strategy->supports($guia)) {
                continue;
            }

            $precio = $strategy->calculate($guia);
            if ($precio !== null) {
                return $precio;
            }
        }

        return null;
    }
}
