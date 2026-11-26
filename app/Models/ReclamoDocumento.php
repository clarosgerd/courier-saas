<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReclamoDocumento extends Model
{
    protected $table = 'reclamo_documento';

    public const UPDATED_AT = null;

    protected $fillable = ['reclamo_id', 'tipo', 'url', 'nombre', 'mime', 'texto', 'autor_tipo', 'user_id'];

    public function reclamo(): BelongsTo
    {
        return $this->belongsTo(Reclamo::class);
    }
}
