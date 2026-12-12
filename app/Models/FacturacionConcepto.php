<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Códigos SIN de un concepto facturable, para todos los servicios (`servicio_id` NULL) o uno en particular. */
class FacturacionConcepto extends Model
{
    protected $table = 'facturacion_concepto';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['codigo_producto_sin' => 'integer', 'unidad_medida' => 'integer'];
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class);
    }
}
