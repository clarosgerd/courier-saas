<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Línea de una factura: concepto (flete, almacenaje...), guía e importe; los códigos SIN se fijan al emitir. */
class FacturaDetalle extends Model
{
    protected $table = 'factura_detalle';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cantidad' => 'decimal:2', 'precio_unitario' => 'decimal:2', 'descuento' => 'decimal:2', 'subtotal' => 'decimal:2',
            'codigo_producto_sin' => 'integer', 'unidad_medida' => 'integer', 'nro' => 'integer',
        ];
    }

    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class);
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }
}
