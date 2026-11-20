<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Contacto extends Model
{
    use SoftDeletes;

    protected $table = 'contacto';

    protected $fillable = [
        'cliente_id', 'cliente_usuario_id', 'nombre', 'empresa',
        'tipo_documento_codigo', 'nro_documento', 'nit', 'celular', 'email',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function clienteUsuario(): BelongsTo
    {
        return $this->belongsTo(ClienteUsuario::class);
    }

    public function direcciones(): HasMany
    {
        return $this->hasMany(Direccion::class);
    }
}
