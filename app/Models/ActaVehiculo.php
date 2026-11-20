<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActaVehiculo extends Model
{
    protected $table = 'acta_vehiculo';

    public const UPDATED_AT = null;

    protected $attributes = ['piezas_esperadas' => 0, 'piezas_leidas' => 0, 'estado' => 'ABIERTA'];

    protected $fillable = [
        'tipo', 'jornada_id', 'ruta_id', 'user_id', 'operador_id', 'piezas_esperadas', 'piezas_leidas',
        'faltantes', 'observaciones', 'estado', 'confirmado_mensajero_en', 'confirmado_operador_en',
    ];

    protected function casts(): array
    {
        return ['faltantes' => 'array', 'confirmado_mensajero_en' => 'datetime', 'confirmado_operador_en' => 'datetime'];
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class);
    }

    public function ruta(): BelongsTo
    {
        return $this->belongsTo(Ruta::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function operador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operador_id');
    }
}
