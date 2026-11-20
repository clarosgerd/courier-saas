<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TipoCarga extends Model
{
    public $incrementing = false;

    protected $table = 'tipo_carga';

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['codigo', 'descripcion', 'restringida', 'prohibida_aerea'];

    protected function casts(): array
    {
        return ['restringida' => 'boolean', 'prohibida_aerea' => 'boolean'];
    }
}
