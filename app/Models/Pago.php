<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pago extends Model
{
    protected $table = 'pago';

    public const UPDATED_AT = null;

    protected $attributes = ['moneda' => 'BOB', 'estado' => 'PENDIENTE'];

    protected $fillable = [
        'cliente_id', 'guia_id', 'concepto', 'medio', 'importe', 'moneda', 'estado',
        'referencia_externa', 'cobrado_por', 'jornada_id', 'sucursal_id', 'pagado_en',
    ];

    protected function casts(): array
    {
        return ['importe' => 'decimal:2', 'pagado_en' => 'datetime'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function cobradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cobrado_por');
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }
}
