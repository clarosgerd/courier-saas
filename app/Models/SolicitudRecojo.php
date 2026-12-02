<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SolicitudRecojo extends Model
{
    protected $table = 'solicitud_recojo';

    public const UPDATED_AT = null;

    protected $attributes = ['origen' => 'CLIENTE', 'estado' => 'PUBLICADA'];

    protected $fillable = [
        'cliente_id', 'direccion_id', 'sucursal_id', 'ventana_desde', 'ventana_hasta',
        'piezas_estimadas', 'observaciones', 'origen', 'ventana_recojo_id', 'fuera_ventana_autorizado_por',
        'estado', 'publicada_en', 'aceptada_por', 'aceptada_en', 'created_by', 'cancelada_motivo', 'cancelada_por', 'cancelada_en',
        'guia_asistida',
    ];

    protected function casts(): array
    {
        return [
            'ventana_desde' => 'datetime', 'ventana_hasta' => 'datetime',
            'publicada_en' => 'datetime', 'aceptada_en' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function direccion(): BelongsTo
    {
        return $this->belongsTo(Direccion::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function ventanaRecojo(): BelongsTo
    {
        return $this->belongsTo(VentanaRecojo::class, 'ventana_recojo_id');
    }

    public function aceptadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aceptada_por');
    }

    public function guias(): BelongsToMany
    {
        return $this->belongsToMany(Guia::class, 'solicitud_recojo_guia', 'solicitud_id', 'guia_id');
    }
}
