<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Fase 2b del plan de migración a STAGE-CARGO (20/11) -- CONGELADO: ya no lo
 * crea ni lo actualiza ningún código activo (reemplazado por `Guia`/`Pieza`,
 * ver `CreateGuiaAction`/`RecordGuiaEventoAction`). Se mantiene el modelo y
 * la tabla tal cual quedaron en la migración de datos de la fase 2 -- es el
 * histórico real, no se borra. `booted()` ya no dispara eventos/jobs/tarifas
 * (esas clases se borraron, dejarlas referenciadas aquí habría hecho que
 * crear un Shipment reviente con "class not found" sin que nadie lo note).
 */
class Shipment extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    // Tienen que coincidir con los defaults reales de la columna en la migracion.
    // Sin esto, un Shipment::create() sin 'status' explicito queda con
    // $attributes['status'] = null en memoria (Eloquent no sabe del default de la
    // BD), y el primer update() revienta ShipmentStatusChanged::dispatch() porque
    // getOriginal('status') es null en vez de 'pending' -- bug real encontrado
    // escribiendo el test de notificaciones (T26).
    protected $attributes = [
        'status' => 'pending',
        'payment_type' => 'cod',
    ];

    protected static function booted(): void
    {
        // Única invariante que se conserva (defensiva, no debería ejecutarse nunca
        // más en la práctica): si alguna vez se vuelve a crear/actualizar un
        // Shipment, que al menos no quede con picked_up_at/delivered_at NULL por
        // un cambio de status sin pasar por la Action -- ya no dispara eventos,
        // jobs ni el motor de tarifas (esas clases se borraron en la fase 2b,
        // reemplazadas por Guia/Pieza/evento_tracking).
        static::updating(function (Shipment $shipment) {
            if ($shipment->isDirty('status')) {
                if ($shipment->status === 'picked_up' && ! $shipment->picked_up_at) {
                    $shipment->picked_up_at = now();
                }
                if ($shipment->status === 'delivered' && ! $shipment->delivered_at) {
                    $shipment->delivered_at = now();
                }
            }
        });
    }

    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->oldest();
    }

    protected $fillable = [
        'tracking_number',
        'sender_name', 'sender_phone', 'sender_address', 'merchant_id',
        'external_platform', 'external_order_id',
        'recipient_name', 'recipient_phone', 'recipient_address',
        'origin_city', 'destination_city', 'origin_department', 'destination_department',
        'origin_point', 'destination_point',
        'weight_kg', 'length_cm', 'width_cm', 'height_cm',
        'status', 'payment_type', 'cod_amount', 'qr_transaction_id', 'shipping_fee',
        'courier_id', 'settlement_id', 'manifest_id', 'branch_id',
        'picked_up_at', 'delivered_at', 'label_path', 'label_generated_at',
    ];

    protected function casts(): array
    {
        return [
            'cod_amount' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'weight_kg' => 'float',
            'length_cm' => 'float',
            'width_cm' => 'float',
            'height_cm' => 'float',
            'picked_up_at' => 'datetime',
            'delivered_at' => 'datetime',
            'label_generated_at' => 'datetime',
        ];
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_id');
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }

    public function manifest(): BelongsTo
    {
        return $this->belongsTo(Manifest::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** T62 -- comercio remitente real (`user` con `role=merchant`), retrofit sobre merchant_code de T17. */
    public function merchant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merchant_id');
    }
}
