<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reclamo extends Model
{
    protected $table = 'reclamo';

    public const UPDATED_AT = null;

    protected $attributes = ['monto_reclamado' => 0, 'estado' => 'RECIBIDO'];

    protected $fillable = [
        'numero', 'guia_id', 'cliente_id', 'cliente_usuario_id', 'resuelto_por', 'resuelto_en', 'tipo', 'descripcion', 'monto_reclamado', 'monto_aprobado',
        'tope_asegurado', 'estado', 'plazo_respuesta', 'resolucion', 'excepcion_id', 'datos_pago',
        'pagado_en', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'monto_reclamado' => 'decimal:2', 'monto_aprobado' => 'decimal:2', 'tope_asegurado' => 'decimal:2',
            'plazo_respuesta' => 'date', 'datos_pago' => 'array', 'pagado_en' => 'datetime',
        ];
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function excepcion(): BelongsTo
    {
        return $this->belongsTo(Excepcion::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(ReclamoDocumento::class);
    }
}
