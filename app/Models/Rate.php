<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Rate extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected $fillable = [
        'type', 'zone_name', 'origin_city', 'destination_city', 'cliente_id',
        'price', 'price_per_kg', 'volumetric_divisor', 'active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'price_per_kg' => 'decimal:2',
            'active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Rate $rate) {
            if (! array_key_exists('type', $rate->getAttributes())) {
                $rate->type = 'zone';
            }
        });
    }

    /** Tarifa de zona activa para una ruta, o null si no hay ninguna configurada. */
    public static function forRoute(string $originCity, string $destinationCity): ?self
    {
        return static::query()
            ->where('type', 'zone')
            ->where('origin_city', $originCity)
            ->where('destination_city', $destinationCity)
            ->where('active', true)
            ->first();
    }

    /** Fase 2b (antes T62 `merchant`) -- cliente dueño de una tarifa 'flat' negociada. */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }
}
