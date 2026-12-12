<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    public const TIPOS = ['OFICINA', 'HUB', 'ALMACEN', 'AEROPUERTO', 'AGENCIA', 'WAREHOUSE'];

    protected $fillable = [
        'abreviatura', 'name', 'tipo', 'city', 'ciudad_id', 'address', 'location', 'telefono', 'email', 'activa', 'es_hub_transito',
        'modo_operacion', 'recepcion_fisica_hasta', 'motivo_escalamiento', 'sin_codigo_sucursal', 'sin_punto_venta',
    ];

    protected function casts(): array
    {
        return ['activa' => 'boolean', 'es_hub_transito' => 'boolean'];
    }

    /** ADM-03: franjas de atención, 1 = lunes ... 7 = domingo. */
    public function horarios(): HasMany
    {
        return $this->hasMany(HorarioAtencion::class)->orderBy('dia_semana')->orderBy('hora_desde');
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /** Histórico congelado (fase 2b) -- ver Shipment.php. */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    public function guiasOrigen(): HasMany
    {
        return $this->hasMany(Guia::class, 'sucursal_origen_id');
    }

    public function ciudad(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class);
    }
}
