<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TipoEmbalaje extends Model
{
    public $incrementing = false;

    protected $table = 'tipo_embalaje';

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['codigo', 'descripcion', 'requiere_dimensiones', 'peso_maximo_kg'];

    protected function casts(): array
    {
        return ['requiere_dimensiones' => 'boolean', 'peso_maximo_kg' => 'decimal:2'];
    }
}
