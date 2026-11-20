<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transportista extends Model
{
    protected $table = 'transportista';

    public const UPDATED_AT = null;

    protected $fillable = ['nombre', 'abreviatura', 'tipo_transporte', 'nit', 'telefono', 'contacto', 'direccion', 'ubicacion', 'tenant_vinculado_id', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function tipoTransporte(): BelongsTo
    {
        return $this->belongsTo(TipoTransporte::class, 'tipo_transporte', 'codigo');
    }

    public function itinerarios(): HasMany
    {
        return $this->hasMany(Itinerario::class);
    }

    public function despachos(): HasMany
    {
        return $this->hasMany(Despacho::class);
    }
}
