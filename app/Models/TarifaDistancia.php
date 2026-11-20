<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TarifaDistancia extends Model
{
    protected $table = 'tarifa_distancia';

    public $timestamps = false;

    protected $fillable = ['tarifario_id', 'km_desde', 'km_hasta', 'importe_base', 'importe_km', 'importe_kg', 'peso_minimo'];

    protected $attributes = ['peso_minimo' => 1];

    protected function casts(): array
    {
        return [
            'km_desde' => 'decimal:2',
            'km_hasta' => 'decimal:2',
            'importe_base' => 'decimal:2',
            'importe_km' => 'decimal:2',
            'importe_kg' => 'decimal:2',
            'peso_minimo' => 'decimal:2',
        ];
    }

    public function tarifario(): BelongsTo
    {
        return $this->belongsTo(Tarifario::class);
    }
}
