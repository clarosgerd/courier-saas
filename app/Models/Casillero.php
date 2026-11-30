<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** StageBOX: el casillero de un cliente (código BOX1234) con su ciudad de entrega y tarifa. */
class Casillero extends Model
{
    protected $table = 'casillero';

    protected $attributes = ['estado' => 'ACTIVO'];

    protected $fillable = ['codigo', 'cliente_id', 'ciudad_id', 'tarifa_id', 'estado'];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function ciudad(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class);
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
