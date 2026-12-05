<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Calificacion extends Model
{
    protected $table = 'calificacion';

    public const UPDATED_AT = null;

    protected $fillable = ['guia_id', 'tarea_id', 'user_id', 'estrellas', 'comentario', 'origen', 'etiquetas'];

    protected function casts(): array
    {
        return ['estrellas' => 'integer', 'etiquetas' => 'array'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(Tarea::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
