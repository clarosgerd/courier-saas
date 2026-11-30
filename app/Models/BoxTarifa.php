<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** StageBOX: tarifa del casillero en USD por kg cobrable. */
class BoxTarifa extends Model
{
    protected $table = 'box_tarifa';

    protected $attributes = ['cobrable' => 'MAYOR_REAL_VOL', 'redondeo_kg' => 0.5, 'minimo_usd' => 0, 'activa' => true];

    protected $fillable = ['nombre', 'modalidad', 'usd_kg', 'cobrable', 'redondeo_kg', 'minimo_usd', 'activa'];

    protected function casts(): array
    {
        return ['usd_kg' => 'decimal:2', 'redondeo_kg' => 'decimal:2', 'minimo_usd' => 'decimal:2', 'activa' => 'boolean'];
    }
}
