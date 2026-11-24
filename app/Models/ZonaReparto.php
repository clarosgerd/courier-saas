<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Zona de reparto: polígono (MultiPolygon) de una sucursal. `area` se escribe y lee como GeoJSON
 * desde el controlador (ST_GeomFromGeoJSON / ST_AsGeoJSON); la asignación de direcciones y guías la
 * hacen los triggers de la base (ver migración `create_zona_reparto_table`).
 */
class ZonaReparto extends Model
{
    use LogsActivity;

    protected $table = 'zona_reparto';

    protected $attributes = ['es_extendida' => false, 'activa' => true];

    protected $fillable = ['sucursal_id', 'codigo', 'nombre', 'area', 'es_extendida', 'activa'];

    protected function casts(): array
    {
        return ['es_extendida' => 'boolean', 'activa' => 'boolean'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function direcciones(): HasMany
    {
        return $this->hasMany(Direccion::class, 'zona_reparto_id');
    }

    public function personal(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_zona', 'zona_id', 'user_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['codigo', 'nombre', 'es_extendida', 'activa', 'sucursal_id'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
