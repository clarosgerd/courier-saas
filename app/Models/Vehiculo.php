<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Vehiculo extends Model
{
    protected $table = 'vehiculo';

    protected $fillable = [
        'sucursal_id', 'placa', 'tipo_transporte', 'descripcion', 'marca', 'modelo', 'anio',
        'capacidad_kg', 'caja_largo_cm', 'caja_ancho_cm', 'caja_alto_cm', 'capacidad_m3', 'es_propio', 'activo',
    ];

    protected function casts(): array
    {
        return [
            'capacidad_kg' => 'decimal:2',
            'caja_largo_cm' => 'decimal:1',
            'caja_ancho_cm' => 'decimal:1',
            'caja_alto_cm' => 'decimal:1',
            'capacidad_m3' => 'decimal:3',
            'es_propio' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function tipoTransporte(): BelongsTo
    {
        return $this->belongsTo(TipoTransporte::class, 'tipo_transporte', 'codigo');
    }
}
