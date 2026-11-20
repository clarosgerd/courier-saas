<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UbicacionAlmacen extends Model
{
    protected $table = 'ubicacion_almacen';

    public $timestamps = false;

    protected $fillable = ['almacen_id', 'zona_id', 'codigo', 'tipo', 'descripcion', 'capacidad_piezas', 'activa'];

    protected function casts(): array
    {
        return ['capacidad_piezas' => 'integer', 'activa' => 'boolean'];
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function zona(): BelongsTo
    {
        return $this->belongsTo(ZonaAlmacen::class, 'zona_id');
    }

    public function piezas(): HasMany
    {
        return $this->hasMany(Pieza::class, 'ubicacion_id');
    }
}
