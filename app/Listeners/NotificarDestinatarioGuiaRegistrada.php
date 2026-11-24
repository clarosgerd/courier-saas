<?php

namespace App\Listeners;

use App\Events\GuiaCreated;
use App\Support\Notificaciones\NotificadorGuia;

/** ADM-15 -- "Registrado": WhatsApp al destinatario al crear la guía, si hay plantilla aprobada. */
class NotificarDestinatarioGuiaRegistrada
{
    public function handle(GuiaCreated $event): void
    {
        (new NotificadorGuia)->notificar($event->guia, 'REGISTRADO');
    }
}
