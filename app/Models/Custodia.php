<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Custodia extends Model
{
    protected $table = 'custodia';

    // Sin created_at/updated_at reales -- usa inicio/cerrada_en (mismo bug ya
    // conocido de EventoTracking/MensajeEntrante/Excepcion).
    public $timestamps = false;

    protected $attributes = ['dias_gratis' => 5, 'tarifa_dia' => 0, 'accion_al_vencer' => 'DEVOLVER', 'estado' => 'VIGENTE'];

    protected $fillable = [
        'guia_id', 'sucursal_id', 'motivo', 'inicio', 'dias_gratis', 'tarifa_dia', 'vence_en',
        'accion_al_vencer', 'estado', 'cerrada_en', 'cargo_cobrado',
    ];

    protected function casts(): array
    {
        return [
            'inicio' => 'datetime', 'tarifa_dia' => 'decimal:2', 'vence_en' => 'date',
            'cerrada_en' => 'datetime', 'cargo_cobrado' => 'decimal:2',
        ];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }
}
