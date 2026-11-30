<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vuelo extends Model
{
    protected $table = 'vuelo';

    public $timestamps = false;

    protected $attributes = ['estado' => 'PROGRAMADO'];

    protected $fillable = [
        'numero_vuelo', 'fecha', 'origen_id', 'destino_id', 'salida_prog', 'llegada_prog',
        'salida_real', 'llegada_real', 'matricula', 'capacidad_kg', 'capacidad_m3', 'cierre_carga', 'estado', 'cerrado_en', 'cerrado_por', 'despegue_por', 'recepcion_cerrada_en', 'recepcion_cerrada_por',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date', 'salida_prog' => 'datetime', 'llegada_prog' => 'datetime',
            'salida_real' => 'datetime', 'llegada_real' => 'datetime', 'capacidad_kg' => 'decimal:2',
            'capacidad_m3' => 'decimal:3', 'cierre_carga' => 'datetime',
        ];
    }

    public function origen(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'origen_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destino_id');
    }

    public function reservas(): HasMany
    {
        return $this->hasMany(VueloReserva::class);
    }

    public function despachos(): HasMany
    {
        return $this->hasMany(Despacho::class);
    }
}
