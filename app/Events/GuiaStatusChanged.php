<?php

namespace App\Events;

use App\Models\Guia;
use Illuminate\Foundation\Events\Dispatchable;

/** Reemplaza ShipmentStatusChanged -- se dispara cuando cambia guia.estado (uno de los 16 códigos de estado_tracking). */
class GuiaStatusChanged
{
    use Dispatchable;

    public function __construct(
        public Guia $guia,
        public string $estadoAnterior,
    ) {}
}
