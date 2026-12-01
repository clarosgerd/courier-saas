<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** StageBOX: el casillero de un cliente (código BOX1234) con su warehouse, sucursal de destino y tarifa. */
class Casillero extends Model
{
    protected $table = 'casillero';

    protected $attributes = ['estado' => 'ACTIVO'];

    protected $fillable = ['numero', 'codigo', 'cliente_id', 'warehouse_id', 'sucursal_destino_id', 'tarifa_id', 'estado'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'warehouse_id');
    }

    /** Sucursal de Bolivia donde el cliente retira (o desde donde sale al interior). */
    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_destino_id');
    }

    public function tarifa(): BelongsTo
    {
        return $this->belongsTo(BoxTarifa::class, 'tarifa_id');
    }

    public function prealertas(): HasMany
    {
        return $this->hasMany(Prealerta::class);
    }
}
