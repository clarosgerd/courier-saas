<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ZonaAlmacen extends Model
{
    protected $table = 'zona_almacen';

    public $timestamps = false;

    protected $fillable = ['almacen_id', 'codigo', 'nombre', 'tipo', 'sucursal_destino_id', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class);
    }

    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_destino_id');
    }

    public function ubicaciones(): HasMany
    {
        return $this->hasMany(UbicacionAlmacen::class, 'zona_id');
    }
}
