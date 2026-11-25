<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Comentario en una excepción (panel de detalle de la bandeja). */
class ExcepcionNota extends Model
{
    protected $table = 'excepcion_nota';

    const UPDATED_AT = null;

    protected $fillable = ['excepcion_id', 'user_id', 'texto'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
