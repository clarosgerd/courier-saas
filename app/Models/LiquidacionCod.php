<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** ADM-14 -- lo cobrado contra entrega que se le rinde a un remitente en un período, menos la comisión. `neto` es columna generada. */
class LiquidacionCod extends Model
{
    protected $table = 'liquidacion_cod';

    public const UPDATED_AT = null;

    protected $attributes = ['comision' => 0, 'estado' => 'BORRADOR'];

    protected $fillable = [
        'cliente_id', 'desde', 'hasta', 'total_cobrado', 'comision', 'estado', 'pagada_en', 'observaciones',
        'created_by', 'aprobada_por', 'aprobada_en', 'pagada_por', 'medio_pago', 'comprobante', 'comprobante_url',
    ];

    protected function casts(): array
    {
        return [
            'desde' => 'date', 'hasta' => 'date', 'total_cobrado' => 'decimal:2',
            'comision' => 'decimal:2', 'neto' => 'decimal:2', 'pagada_en' => 'datetime', 'aprobada_en' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function guias(): BelongsToMany
    {
        return $this->belongsToMany(Guia::class, 'liquidacion_cod_guia', 'liquidacion_id', 'guia_id')->withPivot(['importe_cod', 'comision']);
    }

    public function creadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function aprobadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobada_por');
    }

    public function pagadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pagada_por');
    }
}
