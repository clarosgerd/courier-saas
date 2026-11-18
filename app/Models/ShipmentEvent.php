<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only -- un evento del historial de la guia nunca se edita, solo se agrega uno nuevo. */
class ShipmentEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'shipment_id', 'status', 'note', 'caused_by_user_id',
        'pod_photo_url', 'signature_url', 'lat', 'lng',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function causedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caused_by_user_id');
    }
}
