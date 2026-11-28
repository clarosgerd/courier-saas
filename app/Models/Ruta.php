<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ruta extends Model
{
    protected $table = 'ruta';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'PLANIFICADA'];

    protected $fillable = ['jornada_id', 'user_id', 'vehiculo_id', 'fecha', 'estado', 'distancia_km', 'duracion_min', 'optimizada_en', 'sucursal_id', 'publicada_en', 'bloqueada', 'reordenada_motivo', 'reordenada_en'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'distancia_km' => 'decimal:2', 'optimizada_en' => 'datetime', 'publicada_en' => 'datetime', 'bloqueada' => 'boolean'];
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }

    public function tareas(): HasMany
    {
        return $this->hasMany(Tarea::class)->orderBy('orden');
    }

    public function actas(): HasMany
    {
        return $this->hasMany(ActaVehiculo::class);
    }
}
