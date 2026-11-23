<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pedido de alta hecho desde el registro público -- ver migración `create_solicitudes_empresa_table`. */
class SolicitudEmpresa extends Model
{
    protected $table = 'solicitudes_empresa';

    protected $fillable = [
        'nombre_empresa', 'slug', 'contacto_nombre', 'email', 'telefono', 'ciudad', 'mensaje', 'plan_id',
        'estado', 'motivo_rechazo', 'tenant_id', 'revisado_por', 'revisado_at', 'ip',
    ];

    protected function casts(): array
    {
        return ['revisado_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(SuperAdmin::class, 'revisado_por');
    }

    public function scopePendientes($query)
    {
        return $query->where('estado', 'pendiente');
    }
}
