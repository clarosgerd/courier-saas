<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EstadoTracking extends Model
{
    public $incrementing = false;

    protected $table = 'estado_tracking';

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['codigo', 'nombre_interno', 'nombre_publico', 'visible_publico', 'orden', 'es_final'];

    protected function casts(): array
    {
        return ['visible_publico' => 'boolean', 'es_final' => 'boolean'];
    }
}
