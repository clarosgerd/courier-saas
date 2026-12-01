<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** StageBOX: aviso del cliente de una compra que va a llegar al warehouse (tracking, tienda, valor). */
class Prealerta extends Model
{
    protected $table = 'prealerta';

    protected $attributes = ['estado' => 'PENDIENTE', 'categoria' => 'NORMAL'];

    protected $fillable = ['casillero_id', 'tienda', 'transportista_ext', 'tracking', 'contenido', 'valor_usd', 'categoria', 'factura_url', 'estado', 'guia_id'];

    protected function casts(): array
    {
        return ['valor_usd' => 'decimal:2'];
    }

    public function casillero(): BelongsTo
    {
        return $this->belongsTo(Casillero::class);
    }
}
