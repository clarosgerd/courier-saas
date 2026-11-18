<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\Notification;

/** T20 del plan -- append-only, igual que ShipmentEvent: nunca se edita un intento ya registrado. */
class NotificationLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['shipment_id', 'channel', 'recipient', 'status', 'error_message'];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** Duck-typing a proposito: cualquier Notification con una propiedad publica $shipment queda asociada, sin que el log tenga que conocer cada clase de notificacion que exista hoy o se agregue despues. */
    public static function shipmentIdFrom(Notification $notification): ?int
    {
        if (! property_exists($notification, 'shipment')) {
            return null;
        }

        return $notification->shipment instanceof Shipment
            ? $notification->shipment->id
            : null;
    }

    /** El email si el destinatario tiene uno (lo normal, un User); si no, su nombre. */
    public static function recipientFrom(mixed $notifiable): ?string
    {
        return $notifiable->email ?? $notifiable->name ?? null;
    }
}
