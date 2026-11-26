<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClienteUsuario extends Model
{
    protected $table = 'cliente_usuario';

    protected $fillable = [
        'cliente_id', 'user_id', 'nombre', 'usuario', 'email', 'cargo', 'tipo_documento_codigo', 'nro_documento',
        'celular', 'area', 'puede_credito', 'ciudad_id', 'es_admin', 'activo',
    ];

    protected function casts(): array
    {
        return ['puede_credito' => 'boolean', 'es_admin' => 'boolean', 'activo' => 'boolean'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ciudad(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class);
    }

    public function contactos(): HasMany
    {
        return $this->hasMany(Contacto::class);
    }

    public function direcciones(): HasMany
    {
        return $this->hasMany(Direccion::class);
    }
}
