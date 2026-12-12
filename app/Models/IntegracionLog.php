<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una llamada a un servicio externo (ERPbo): ver la migración de `integracion_log`. */
class IntegracionLog extends Model
{
    protected $table = 'integracion_log';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ok' => 'boolean', 'request' => 'array', 'response' => 'array', 'created_at' => 'datetime'];
    }

    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class);
    }
}
