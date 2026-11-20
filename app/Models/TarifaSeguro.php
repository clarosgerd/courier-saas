<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TarifaSeguro extends Model
{
    protected $table = 'tarifa_seguro';

    public $timestamps = false;

    protected $fillable = ['categoria', 'tasa', 'prima_minima', 'valor_max_asegurable', 'aseguradora', 'activa'];

    protected function casts(): array
    {
        return [
            'tasa' => 'decimal:4',
            'prima_minima' => 'decimal:2',
            'valor_max_asegurable' => 'decimal:2',
            'activa' => 'boolean',
        ];
    }
}
