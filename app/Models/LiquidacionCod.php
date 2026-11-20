<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LiquidacionCod extends Model
{
    protected $table = 'liquidacion_cod';

    public const UPDATED_AT = null;

    protected $attributes = ['comision' => 0, 'estado' => 'BORRADOR'];

    protected $fillable = ['cliente_id', 'desde', 'hasta', 'total_cobrado', 'comision', 'estado', 'pagada_en'];

    protected function casts(): array
    {
        return [
            'desde' => 'date', 'hasta' => 'date', 'total_cobrado' => 'decimal:2',
            'comision' => 'decimal:2', 'neto' => 'decimal:2', 'pagada_en' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function guias(): BelongsToMany
    {
        return $this->belongsToMany(Guia::class, 'liquidacion_cod_guia', 'liquidacion_id', 'guia_id');
    }
}
