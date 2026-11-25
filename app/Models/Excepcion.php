<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Excepcion extends Model
{
    protected $table = 'excepcion';

    // Sin created_at/updated_at reales -- usa detectada_en/cerrada_en (mismo
    // bug ya conocido de EventoTracking/MensajeEntrante: UPDATED_AT=null solo
    // no alcanza si tampoco hay created_at de verdad).
    public $timestamps = false;

    protected $attributes = ['estado' => 'ABIERTA'];

    protected $fillable = [
        'regla_id', 'tipo', 'severidad', 'guia_id', 'pieza_id', 'manifiesto_id', 'sucursal_id', 'dispositivo_id',
        'detalle', 'estado', 'responsable_id', 'resolucion', 'detectada_en', 'cerrada_en',
    ];

    protected function casts(): array
    {
        return ['detectada_en' => 'datetime', 'cerrada_en' => 'datetime'];
    }

    public function regla(): BelongsTo
    {
        return $this->belongsTo(ReglaExcepcion::class, 'regla_id');
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function pieza(): BelongsTo
    {
        return $this->belongsTo(Pieza::class);
    }

    public function manifiesto(): BelongsTo
    {
        return $this->belongsTo(Manifiesto::class);
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function notas(): HasMany
    {
        return $this->hasMany(ExcepcionNota::class)->orderBy('created_at');
    }

    public function reclamos(): HasMany
    {
        return $this->hasMany(Reclamo::class, 'excepcion_id');
    }
}
