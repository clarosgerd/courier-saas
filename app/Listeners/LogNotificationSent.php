<?php

namespace App\Listeners;

use App\Models\NotificationLog;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * T20 del plan: notification_logs no depende de que cada Notification se acuerde
 * de loguearse -- escucha el evento que Laravel ya dispara el solo por cada canal
 * de cada notificacion enviada (Illuminate\Notifications\NotificationSender), asi
 * que cubre automaticamente cualquier notificacion futura sin tocar este listener.
 *
 * A proposito SIN ShouldQueue (ver LogNotificationFailed): el $response de un
 * canal no esta garantizado serializable, y esto no necesita su propia cola --
 * corre inline, en el mismo proceso que ya esta manejando el envio.
 */
class LogNotificationSent
{
    public function handle(NotificationSent $event): void
    {
        NotificationLog::create([
            'shipment_id' => NotificationLog::shipmentIdFrom($event->notification),
            'channel' => $event->channel,
            'recipient' => NotificationLog::recipientFrom($event->notifiable),
            'status' => 'sent',
        ]);
    }
}
