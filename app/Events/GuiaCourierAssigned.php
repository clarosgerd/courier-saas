<?php

namespace App\Events;

use App\Models\Guia;
use Illuminate\Foundation\Events\Dispatchable;

/** Reemplaza ShipmentCourierAssigned -- fila "Ruta asignada a mensajero" de la matriz de disparo. */
class GuiaCourierAssigned
{
    use Dispatchable;

    public function __construct(
        public Guia $guia,
    ) {}
}
