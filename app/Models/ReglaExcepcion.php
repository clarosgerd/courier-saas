<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReglaExcepcion extends Model
{
    protected $table = 'regla_excepcion';

    public $timestamps = false;

    protected $attributes = ['activa' => true];

    protected $fillable = ['codigo', 'tipo', 'descripcion', 'parametros', 'severidad', 'rol_notificar', 'responsable_id', 'activa'];

    protected function casts(): array
    {
        return ['parametros' => 'array', 'activa' => 'boolean'];
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function excepciones(): HasMany
    {
        return $this->hasMany(Excepcion::class, 'regla_id');
    }
}
