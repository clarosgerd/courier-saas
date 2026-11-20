<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Ciudad extends Model
{
    public $timestamps = false;

    protected $table = 'ciudad';

    protected $fillable = ['codigo', 'nombre', 'departamento', 'pais_codigo', 'zona_horaria', 'centro', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function pais(): BelongsTo
    {
        return $this->belongsTo(Pais::class, 'pais_codigo', 'codigo');
    }
}
