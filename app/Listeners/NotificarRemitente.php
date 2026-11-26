<?php

namespace App\Listeners;

use App\Events\GuiaCreated;
use App\Events\GuiaStatusChanged;
use App\Support\Cli\NotificadorRemitente;
use App\Support\Cli\PreferenciasNotificacion;

/** StageCLI · avisos al remitente: registrada, recogida, en camino, entregada, intento fallido. */
class NotificarRemitente
{
    public function handleGuiaCreated(GuiaCreated $event): void
    {
        (new NotificadorRemitente)->notificar($event->guia, 'REGISTRADO');
    }

    public function handleGuiaStatusChanged(GuiaStatusChanged $event): void
    {
        $evento = PreferenciasNotificacion::POR_ESTADO[$event->guia->estado] ?? null;
        if ($evento && $event->guia->estado !== $event->estadoAnterior) {
            (new NotificadorRemitente)->notificar($event->guia, $evento);
        }
    }
}
