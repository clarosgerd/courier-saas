<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Arqueo extends Model
{
    protected $table = 'arqueo';

    public $timestamps = false;

    protected $attributes = ['estado' => 'DECLARADO'];

    protected $fillable = [
        'sucursal_id', 'jornada_id', 'responsable_id', 'importe_esperado', 'importe_entregado',
        'denominaciones', 'estado', 'declarado_en', 'confirmado_por', 'confirmado_en',
        'observaciones', 'realizado_en', 'realizado_por',
    ];

    protected function casts(): array
    {
        return [
            'importe_esperado' => 'decimal:2', 'importe_entregado' => 'decimal:2', 'diferencia' => 'decimal:2',
            'denominaciones' => 'array', 'declarado_en' => 'datetime', 'confirmado_en' => 'datetime', 'realizado_en' => 'datetime',
        ];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(Jornada::class);
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function confirmadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmado_por');
    }

    public function realizadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'realizado_por');
    }
}
