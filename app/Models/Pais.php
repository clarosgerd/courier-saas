<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pais extends Model
{
    public $incrementing = false;

    protected $table = 'pais';

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['codigo', 'nombre', 'prefijo_tel'];

    public function ciudades(): HasMany
    {
        return $this->hasMany(Ciudad::class, 'pais_codigo', 'codigo');
    }
}
