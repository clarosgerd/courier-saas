<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * T19 del plan. Congelado (no deleted on purpose) desde el cutover de
 * `ManifestController` a `Manifiesto`/`Despacho`/`ManifiestoItem` (fase 6 de
 * STAGE-CARGO, decisión del usuario posterior a las 10 fases): el
 * controller ya no lo usa, pero `shipments.manifest_id`
 * (`Shipment::manifest()`, histórico congelado) y `guia.manifest_id`
 * (`Guia::manifest()`) siguen referenciando esta tabla -- borrarla rompería
 * esas FK. Mismo criterio que `shipments`/`Shipment`: se queda como esquema
 * inerte, no se le escribe nada nuevo.
 */
class Manifest extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected $attributes = [
        'status' => 'open',
    ];

    protected $fillable = [
        'code', 'origin_city', 'destination_city', 'origin_department', 'destination_department',
        'status', 'courier_id', 'created_by_user_id', 'dispatched_at', 'received_at',
    ];

    protected function casts(): array
    {
        return [
            'dispatched_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function guias(): HasMany
    {
        return $this->hasMany(Guia::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
