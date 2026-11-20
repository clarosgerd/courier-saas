<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $fillable = ['name', 'tipo', 'city', 'ciudad_id', 'address', 'location'];

    /** Histórico congelado (fase 2b) -- ver Shipment.php. */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    public function guiasOrigen(): HasMany
    {
        return $this->hasMany(Guia::class, 'sucursal_origen_id');
    }

    public function ciudad(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class);
    }
}
