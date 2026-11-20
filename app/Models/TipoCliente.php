<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TipoCliente extends Model
{
    public $timestamps = false;

    protected $table = 'tipo_cliente';

    protected $fillable = ['codigo', 'descripcion', 'permite_credito'];

    protected function casts(): array
    {
        return ['permite_credito' => 'boolean'];
    }
}
