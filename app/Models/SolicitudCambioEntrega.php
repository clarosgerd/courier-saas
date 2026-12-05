<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `tg_valida_cambio_destinatario` (BEFORE INSERT) puede reescribir
 * `estado` (a PENDIENTE_APROBACION/PENDIENTE_PAGO según el caso) -- Eloquent
 * NO vuelve a leer la fila después del INSERT, así que el objeto en memoria
 * se queda con el valor que PHP mandó, no con el que el trigger decidió de
 * verdad. Llamar `->refresh()` después de `create()` si el código necesita
 * el `estado` real (bug real encontrado con el test de esta fase).
 */
class SolicitudCambioEntrega extends Model
{
    protected $table = 'solicitud_cambio_entrega';

    public $timestamps = false;

    protected $attributes = ['canal' => 'WHATSAPP', 'verificado_otp' => false, 'recargo' => 0, 'estado' => 'APLICADA'];

    protected $fillable = [
        'guia_id', 'tipo', 'canal', 'nueva_fecha', 'nueva_franja', 'nueva_direccion_id', 'sucursal_retiro_id',
        'autorizado_nombre', 'autorizado_doc', 'autorizado_relacion', 'autorizado_celular', 'instrucciones', 'audio_url',
        'valores_anteriores', 'verificado_otp', 'recargo', 'pago_id', 'estado', 'resuelto_por',
        'resuelto_en', 'motivo_rechazo', 'solicitado_en',
    ];

    protected function casts(): array
    {
        return [
            'nueva_fecha' => 'date', 'valores_anteriores' => 'array', 'verificado_otp' => 'boolean',
            'recargo' => 'decimal:2', 'resuelto_en' => 'datetime', 'solicitado_en' => 'datetime',
        ];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function nuevaDireccion(): BelongsTo
    {
        return $this->belongsTo(Direccion::class, 'nueva_direccion_id');
    }

    public function sucursalRetiro(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_retiro_id');
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }

    public function resueltoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resuelto_por');
    }
}
