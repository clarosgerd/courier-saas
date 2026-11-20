<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TarifaRango extends Model
{
    protected $table = 'tarifa_rango';

    public $timestamps = false;

    protected $fillable = ['tarifario_id', 'ciudad_origen_id', 'ciudad_destino_id', 'peso_desde', 'peso_hasta', 'importe_base', 'importe_kg_adicional'];

    protected function casts(): array
    {
        return [
            'peso_desde' => 'decimal:2',
            'peso_hasta' => 'decimal:2',
            'importe_base' => 'decimal:2',
            'importe_kg_adicional' => 'decimal:2',
        ];
    }

    public function tarifario(): BelongsTo
    {
        return $this->belongsTo(Tarifario::class);
    }

    public function ciudadOrigen(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_origen_id');
    }

    public function ciudadDestino(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_destino_id');
    }
}
