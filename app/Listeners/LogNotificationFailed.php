<?php

namespace App\Listeners;

use App\Models\NotificationLog;
use Illuminate\Notifications\Events\NotificationFailed;
use Throwable;

/**
 * A proposito SIN ShouldQueue: encontrado con una falla real de Reverb (no
 * levantado) -- la excepcion de la falla (via Guzzle) trae closures internos
 * del HandlerStack, y "Serialization of 'Closure' is not allowed" revienta al
 * intentar encolar este listener. Loguear corre inline, en el mismo proceso que
 * ya esta manejando el evento (sea un job encolado o un request sync), sin
 * volver a serializar nada.
 */
class LogNotificationFailed
{
    public function handle(NotificationFailed $event): void
    {
        $exception = $event->data['exception'] ?? null;

        NotificationLog::create([
            'shipment_id' => NotificationLog::shipmentIdFrom($event->notification),
            'channel' => $event->channel,
            'recipient' => NotificationLog::recipientFrom($event->notifiable),
            'status' => 'failed',
            'error_message' => $exception instanceof Throwable ? $exception->getMessage() : null,
        ]);
    }
}
