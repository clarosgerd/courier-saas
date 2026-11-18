<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Rate extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected $fillable = ['origin_city', 'destination_city', 'price', 'active'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'active' => 'boolean',
        ];
    }

    /** Tarifa activa para una ruta, o null si no hay ninguna configurada. */
    public static function forRoute(string $originCity, string $destinationCity): ?self
    {
        return static::query()
            ->where('origin_city', $originCity)
            ->where('destination_city', $destinationCity)
            ->where('active', true)
            ->first();
    }
}
