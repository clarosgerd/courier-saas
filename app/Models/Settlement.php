<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Settlement extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    // Mismo bug ya encontrado en Shipment (T26): sin esto, Settlement::create()
    // sin 'status' explicito queda en null en memoria aunque la BD le ponga
    // 'pending' por default -- ApproveSettlementAction comparaba contra null y
    // rechazaba la PRIMERA aprobacion real pensando que ya estaba aprobada.
    protected $attributes = [
        'status' => 'pending',
        'type' => 'driver_closing',
    ];

    protected $fillable = [
        'courier_id', 'period_start', 'period_end', 'type',
        'shipments_count', 'total_collected', 'total_fees_deducted', 'net_amount',
        'status', 'reconciled_at', 'reconciled_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'total_collected' => 'decimal:2',
            'total_fees_deducted' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'reconciled_at' => 'datetime',
        ];
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_id');
    }

    public function reconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }
}
