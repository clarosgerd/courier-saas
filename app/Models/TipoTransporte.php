<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TipoTransporte extends Model
{
    public $incrementing = false;

    protected $table = 'tipo_transporte';

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['codigo', 'descripcion', 'ambito'];
}
