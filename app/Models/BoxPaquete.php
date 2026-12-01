<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** StageBOX: un paquete recibido en el warehouse (con su guía BOX cuando ya se sabe de quién es). */
class BoxPaquete extends Model
{
    protected $table = 'box_paquete';

    protected $attributes = ['estado' => 'EN_MIAMI', 'categoria' => 'NORMAL'];

    protected $fillable = [
        'numero', 'codigo', 'sucursal_id', 'casillero_id', 'prealerta_id', 'guia_id', 'tracking', 'etiqueta_nombre', 'tienda', 'contenido', 'valor_usd',
        'categoria', 'peso_kg', 'largo_cm', 'ancho_cm', 'alto_cm', 'peso_volumetrico_kg', 'peso_cobrable_kg', 'tarifa_id', 'usd_kg', 'importe_usd',
        'tipo_cambio', 'importe_bs', 'fotos', 'estado', 'observaciones', 'recibido_en', 'recibido_por', 'identificado_en', 'embarque_id', 'recibido_bolivia_en', 'recibido_bolivia_por', 'entregado_en',
    ];

    protected function casts(): array
    {
        return ['fotos' => 'array', 'peso_kg' => 'decimal:3', 'valor_usd' => 'decimal:2', 'importe_usd' => 'decimal:2', 'importe_bs' => 'decimal:2',
            'peso_cobrable_kg' => 'decimal:2', 'tipo_cambio' => 'decimal:4', 'recibido_en' => 'datetime', 'identificado_en' => 'datetime'];
    }

    public function casillero(): BelongsTo
    {
        return $this->belongsTo(Casillero::class);
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function prealerta(): BelongsTo
    {
        return $this->belongsTo(Prealerta::class);
    }
}
