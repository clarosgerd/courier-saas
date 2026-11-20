<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuiaCargo extends Model
{
    public $timestamps = false;

    protected $table = 'guia_cargo';

    protected $fillable = ['guia_id', 'concepto', 'descripcion', 'base_calculo', 'importe'];

    protected function casts(): array
    {
        return ['base_calculo' => 'decimal:2', 'importe' => 'decimal:2'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }
}
