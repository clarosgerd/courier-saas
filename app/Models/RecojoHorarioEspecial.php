<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** StageCLI · CLI-10: pedido de un horario de recojo fuera de las ventanas asignadas al cliente. */
class RecojoHorarioEspecial extends Model
{
    protected $table = 'recojo_horario_especial';

    protected $fillable = ['solicitud_id', 'desde', 'hasta', 'motivo', 'estado', 'pedido_por', 'resuelto_por', 'resuelto_en', 'respuesta'];

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudRecojo::class, 'solicitud_id');
    }

    public function pedidoPor(): BelongsTo
    {
        return $this->belongsTo(ClienteUsuario::class, 'pedido_por');
    }
}
