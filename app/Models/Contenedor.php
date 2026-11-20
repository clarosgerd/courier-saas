<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contenedor extends Model
{
    protected $table = 'contenedor';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'ABIERTO'];

    protected $fillable = ['codigo', 'tipo', 'sucursal_origen_id', 'sucursal_destino_id', 'estado', 'precinto', 'peso_kg', 'cerrado_en', 'created_by'];

    protected function casts(): array
    {
        return ['peso_kg' => 'decimal:2', 'cerrado_en' => 'datetime'];
    }

    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_origen_id');
    }

    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_destino_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function piezas(): BelongsToMany
    {
        return $this->belongsToMany(Pieza::class, 'contenedor_pieza')
            ->withPivot(['agregada_en', 'retirada_en']);
    }

    public function inspeccionesSeguridad(): HasMany
    {
        return $this->hasMany(InspeccionSeguridad::class);
    }
}
