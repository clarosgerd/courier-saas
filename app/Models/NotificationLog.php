<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\Notification;

/** T20 del plan -- append-only: nunca se edita un intento ya registrado. */
class NotificationLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['shipment_id', 'guia_id', 'channel', 'recipient', 'status', 'error_message'];

    /** Histórico congelado (fase 2b) -- ninguna notificación nueva vuelve a poner esto. */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    /** Duck-typing a proposito: cualquier Notification con una propiedad publica $guia queda asociada, sin que el log tenga que conocer cada clase de notificacion que exista hoy o se agregue despues. */
    public static function guiaIdFrom(Notification $notification): ?string
    {
        if (! property_exists($notification, 'guia')) {
            return null;
        }

        return $notification->guia instanceof Guia
            ? $notification->guia->id
            : null;
    }

    /** El email si el destinatario tiene uno (lo normal, un User); si no, su nombre. */
    public static function recipientFrom(mixed $notifiable): ?string
    {
        return $notifiable->email ?? $notifiable->name ?? null;
    }
}
