<?php

namespace App\Listeners;

use App\Events\GuiaStatusChanged;
use App\Support\Box\InteriorBox;
use Illuminate\Support\Facades\DB;

/**
 * Envío encadenado (BOX-05 / LOG-23): cuando cambia el estado de una guía que la courier creó para
 * otra empresa, el cambio se refleja en la empresa de origen. Después del commit (cruza a otra
 * base, no puede hacerlo con una transacción abierta) y en el mismo proceso: un job en cola
 * sincrónica dejaría la conexión de la empresa cambiada al terminar.
 */
class ReflejarEnvioEncadenadoEnOrigen
{
    public const ESTADOS = ['RUT', 'NEN', 'ENT', 'CUS', 'DEV'];

    public function handle(GuiaStatusChanged $event): void
    {
        $g = $event->guia;
        if (! tenancy()->initialized || $g->estado === $event->estadoAnterior || ! in_array($g->estado, self::ESTADOS, true)) {
            return;
        }
        if (DB::table('envio_encadenado')->where('rol', 'DESTINO')->where('guia_id', $g->id)->where('estado', 'ACEPTADO')->exists()) {
            [$guia, $estado] = [$g->id, $g->estado];
            DB::afterCommit(fn () => app(InteriorBox::class)->reflejar($guia, $estado));
        }
    }
}
