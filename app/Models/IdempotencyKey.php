<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only -- un intento ya registrado nunca se edita, solo se consulta. */
class IdempotencyKey extends Model
{
    const UPDATED_AT = null;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'fingerprint', 'status_code', 'response_body'];
}
