<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notificacion extends Model
{
    protected $table = 'notificacion';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'PENDIENTE'];

    protected $fillable = ['guia_id', 'plantilla_id', 'evento', 'canal', 'destino', 'contenido', 'estado', 'clics', 'proveedor_id', 'error', 'enviada_en', 'entregada_en', 'leida_en'];

    protected function casts(): array
    {
        return ['enviada_en' => 'datetime', 'entregada_en' => 'datetime', 'leida_en' => 'datetime'];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(PlantillaNotificacion::class, 'plantilla_id');
    }
}
