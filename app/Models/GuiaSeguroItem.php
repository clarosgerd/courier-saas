<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuiaSeguroItem extends Model
{
    public $timestamps = false;

    protected $table = 'guia_seguro_item';

    protected $fillable = ['guia_id', 'articulo', 'marca', 'modelo', 'serie_imei', 'estado', 'cantidad', 'valor_unitario'];

    protected $attributes = ['cantidad' => 1];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'valor_unitario' => 'decimal:2', 'valor_total' => 'decimal:2'];
    }

    public function guiaSeguro(): BelongsTo
    {
        return $this->belongsTo(GuiaSeguro::class, 'guia_id', 'guia_id');
    }
}
