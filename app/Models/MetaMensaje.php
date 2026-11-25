<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/** Central: a qué empresa pertenece cada mensaje de WhatsApp enviado (wamid de Meta). */
class MetaMensaje extends Model
{
    use CentralConnection;

    protected $table = 'meta_mensajes';

    protected $primaryKey = 'wamid';

    protected $keyType = 'string';

    public $incrementing = false;

    const UPDATED_AT = null;

    protected $fillable = ['wamid', 'tenant_id', 'notificacion_id', 'telefono'];
}
