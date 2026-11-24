<?php

namespace App\Listeners;

use App\Events\GuiaStatusChanged;
use App\Support\Notificaciones\EventosNotificacion;
use App\Support\Notificaciones\NotificadorGuia;

/** ADM-15 -- En camino / Entregado / Intento fallido: WhatsApp al destinatario si hay plantilla aprobada. */
class NotificarDestinatarioCambioEstado
{
    public function handle(GuiaStatusChanged $event): void
    {
        $evento = EventosNotificacion::POR_ESTADO[$event->guia->estado] ?? null;
        if ($evento && $event->guia->estado !== $event->estadoAnterior) {
            (new NotificadorGuia)->notificar($event->guia, $evento);
        }
    }
}
