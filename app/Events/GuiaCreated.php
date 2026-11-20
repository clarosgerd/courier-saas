<?php

namespace App\Events;

use App\Models\Guia;
use Illuminate\Foundation\Events\Dispatchable;

/** Reemplaza ShipmentCreated (T20) -- fila "Nueva guía creada por comercio" de la matriz de disparo. */
class GuiaCreated
{
    use Dispatchable;

    public function __construct(
        public Guia $guia,
    ) {}
}
