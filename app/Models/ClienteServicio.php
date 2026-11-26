<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "Alta de servicio": un cliente pide que le habiliten un servicio que lo requiere (StageCLI). */
class ClienteServicio extends Model
{
    protected $table = 'cliente_servicio';

    protected $fillable = [
        'codigo', 'cliente_id', 'servicio_id', 'estado', 'ciudad_origen_id', 'destinos', 'descripcion',
        'solicitado_por', 'resuelto_por', 'resuelto_en', 'motivo_rechazo',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class);
    }

    public function ciudadOrigen(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_origen_id');
    }

    public function solicitadoPor(): BelongsTo
    {
        return $this->belongsTo(ClienteUsuario::class, 'solicitado_por');
    }
}
