<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MensajeEntrante extends Model
{
    protected $table = 'mensaje_entrante';

    // No hay created_at/updated_at -- esta tabla usa recibido_en (ver la
    // migración). Mismo bug ya conocido de EventoTracking (fase 2): con solo
    // UPDATED_AT=null, Eloquent sigue intentando escribir created_at por
    // defecto.
    public $timestamps = false;

    protected $attributes = ['canal' => 'WHATSAPP'];

    protected $fillable = ['canal', 'celular', 'guia_id', 'notificacion_id', 'tipo', 'contenido', 'payload', 'proveedor_id', 'recibido_en'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'recibido_en' => 'datetime'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function notificacion(): BelongsTo
    {
        return $this->belongsTo(Notificacion::class);
    }
}
