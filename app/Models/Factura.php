<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Factura extends Model
{
    protected $table = 'factura';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'PENDIENTE'];

    protected $fillable = [
        'cliente_id', 'sucursal_id', 'nit_ci', 'razon_social', 'tipo', 'factura_origen_id', 'periodo',
        'importe_total', 'estado', 'erp_numero', 'erp_cuf', 'erp_url_pdf', 'erp_respuesta', 'emitida_en',
        'intentos', 'ultimo_error', 'ultimo_intento_en', 'anulada_en', 'motivo_anulacion', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'periodo' => 'date', 'importe_total' => 'decimal:2', 'erp_respuesta' => 'array', 'emitida_en' => 'datetime',
            'ultimo_intento_en' => 'datetime', 'anulada_en' => 'datetime', 'intentos' => 'integer',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** Dónde se cobró (NULL = de toda la empresa, ej. la agrupada del corte mensual). */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function facturaOrigen(): BelongsTo
    {
        return $this->belongsTo(Factura::class, 'factura_origen_id');
    }

    public function guias(): BelongsToMany
    {
        return $this->belongsToMany(Guia::class, 'factura_guia')->withPivot('importe');
    }

    public function movimientosCuentaCorriente(): HasMany
    {
        return $this->hasMany(CuentaCorrienteMov::class);
    }
}
