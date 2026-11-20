<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecargoVigencia extends Model
{
    protected $table = 'recargo_vigencia';

    public $timestamps = false;

    protected $fillable = ['recargo_id', 'valor', 'vigente_desde', 'vigente_hasta', 'created_by'];

    protected function casts(): array
    {
        return ['valor' => 'decimal:4', 'vigente_desde' => 'date', 'vigente_hasta' => 'date'];
    }

    public function recargo(): BelongsTo
    {
        return $this->belongsTo(Recargo::class);
    }
}
