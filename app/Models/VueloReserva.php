<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VueloReserva extends Model
{
    protected $table = 'vuelo_reserva';

    public $timestamps = false;

    protected $attributes = ['estado' => 'RESERVADA'];

    protected $fillable = ['vuelo_id', 'guia_id', 'piezas', 'peso_kg', 'volumen_m3', 'estado', 'asignada_por', 'confirmada_en', 'motivo_descarga', 'descargada_en', 'descargada_por', 'movida_a_vuelo_id'];

    protected function casts(): array
    {
        return ['peso_kg' => 'decimal:2', 'volumen_m3' => 'decimal:3'];
    }

    public function vuelo(): BelongsTo
    {
        return $this->belongsTo(Vuelo::class);
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }
}
