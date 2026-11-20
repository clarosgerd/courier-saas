<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReclamoDocumento extends Model
{
    protected $table = 'reclamo_documento';

    public const UPDATED_AT = null;

    protected $fillable = ['reclamo_id', 'tipo', 'url', 'texto', 'autor_tipo'];

    public function reclamo(): BelongsTo
    {
        return $this->belongsTo(Reclamo::class);
    }
}
