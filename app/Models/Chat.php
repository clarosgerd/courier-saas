<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Chat extends Model
{
    protected $table = 'chat';

    public const UPDATED_AT = null;

    protected $attributes = ['abierto' => true];

    protected $fillable = ['user_id', 'sucursal_id', 'tarea_id', 'abierto'];

    protected function casts(): array
    {
        return ['abierto' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(Tarea::class);
    }

    public function mensajes(): HasMany
    {
        return $this->hasMany(ChatMensaje::class)->orderBy('enviado_en');
    }
}
