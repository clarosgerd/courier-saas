<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** StageBOX: tarifa del casillero en USD por kg cobrable. */
class BoxTarifa extends Model
{
    protected $table = 'box_tarifa';

    protected $attributes = ['modalidad' => 'TODAS', 'cobrable' => 'MAYOR_REAL_VOL', 'redondeo_kg' => 0.5, 'minimo_kg' => 1, 'factor_volumetrico' => 6000,
        'predeterminada' => false, 'activa' => true];

    protected $fillable = ['nombre', 'modalidad', 'usd_kg', 'cobrable', 'redondeo_kg', 'minimo_kg', 'factor_volumetrico', 'predeterminada', 'vigente_desde', 'activa'];

    protected function casts(): array
    {
        return ['usd_kg' => 'decimal:2', 'redondeo_kg' => 'decimal:2', 'minimo_kg' => 'decimal:2', 'factor_volumetrico' => 'decimal:2',
            'predeterminada' => 'boolean', 'activa' => 'boolean', 'vigente_desde' => 'date'];
    }
}
