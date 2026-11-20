<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MotivoNoEntrega extends Model
{
    public $timestamps = false;

    protected $table = 'motivo_no_entrega';

    protected $fillable = ['codigo', 'descripcion', 'reprogramable'];

    protected function casts(): array
    {
        return ['reprogramable' => 'boolean'];
    }
}
