<?php

namespace App\Models;

use App\Events\ShipmentCourierAssigned;
use App\Events\ShipmentCreated;
use App\Events\ShipmentStatusChanged;
use App\Jobs\GenerateShipmentLabel;
use App\Support\Rates\RateResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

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
        // Si no se pasa shipping_fee explicito, se resuelve con el motor de tarifas
        // (Strategy: plana por comercio > interdepartamental > volumetrico > zona,
        // ver app/Support/Rates/RateResolver). Sin ninguna tarifa aplicable, queda
        // en 0 (no bloquea la creacion del envio).
        static::creating(function (Shipment $shipment) {
            if (! array_key_exists('shipping_fee', $shipment->getAttributes())) {
                $shipment->shipping_fee = (new RateResolver)->resolve($shipment) ?? 0;
            }
        });

        // Historial de la guia (shipment_events, T18) -- un registro por cada
        // estado por el que pasa, append-only. El primero queda al crearse (no en
        // 'creating': recien ahi existe el id para la FK).
        static::created(function (Shipment $shipment) {
            $shipment->events()->create([
                'status' => $shipment->status,
                'note' => 'Guía creada',
                'caused_by_user_id' => Auth::id(),
            ]);

            ShipmentCreated::dispatch($shipment);
            GenerateShipmentLabel::dispatch($shipment);
        });

        // Eventos de dominio: disparan la notificacion multicanal correspondiente
        // (matriz del charter, T20) y agregan la entrada al historial cuando aplica.
        static::updated(function (Shipment $shipment) {
            if ($shipment->wasChanged('status')) {
                $shipment->events()->create([
                    'status' => $shipment->status,
                    'caused_by_user_id' => Auth::id(),
                ]);

                ShipmentStatusChanged::dispatch($shipment, $shipment->getOriginal('status'));
            }

            if ($shipment->wasChanged('courier_id') && $shipment->courier_id !== null) {
                ShipmentCourierAssigned::dispatch($shipment);
            }
        });
    }

    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->oldest();
    }

    protected $fillable = [
        'tracking_number',
        'sender_name', 'sender_phone', 'sender_address', 'merchant_code',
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
}
