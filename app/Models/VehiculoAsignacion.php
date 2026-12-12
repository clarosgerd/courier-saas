<?php

namespace App\Models;

use App\Support\Calendario\Calendario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ADM-06 -- un mensajero usando un vehículo desde/hasta (hasta null = sigue). Un vehículo a la vez por mensajero. */
class VehiculoAsignacion extends Model
{
    protected $table = 'vehiculo_asignacion';

    public const UPDATED_AT = null;

    protected $fillable = ['vehiculo_id', 'user_id', 'desde', 'hasta', 'asignado_por'];

    protected function casts(): array
    {
        return ['desde' => 'date', 'hasta' => 'date'];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function asignadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_por');
    }

    /** Vigente hoy: ya empezó y no terminó. */
    public function scopeVigente(Builder $query): Builder
    {
        $hoy = Calendario::hoy();

        return $query->where('desde', '<=', $hoy)->where(fn ($q) => $q->whereNull('hasta')->orWhere('hasta', '>=', $hoy));
    }

    /** Sigue vigente en `$fecha` o después (sin fin, o termina ese día o más tarde). */
    public function scopeCruzaCon(Builder $query, \DateTimeInterface $fecha): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('hasta')->orWhere('hasta', '>=', $fecha->format('Y-m-d')));
    }

    /** Abierta: sin fin, o con fin desde hoy en adelante (incluye las que arrancan en el futuro). */
    public function scopeAbierta(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('hasta')->orWhere('hasta', '>=', Calendario::hoy()));
    }
}
