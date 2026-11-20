<?php

namespace App\Support\Rates;

use App\Models\Guia;

interface RateStrategy
{
    /** Si esta estrategia tiene sentido para esta guia (los datos que necesita estan presentes). */
    public function supports(Guia $guia): bool;

    /** Precio calculado, o null si no hay una tarifa configurada para este caso. */
    public function calculate(Guia $guia): ?float;
}
