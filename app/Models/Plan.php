<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Plan de la plataforma: lo incluido (guías/mes) y los precios de referencia. Sin cobro todavía --
 * `CalcularUsoEmpresaAction` mide el uso contra el plan. Ver migración `add_publicacion_to_plans...`.
 */
class Plan extends Model
{
    protected $fillable = [
        'name', 'descripcion', 'monthly_price', 'included_shipments', 'extra_shipment_price', 'features',
        'activo', 'publico', 'orden',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'extra_shipment_price' => 'decimal:2',
            'included_shipments' => 'integer',
            'features' => 'array',
            'activo' => 'boolean',
            'publico' => 'boolean',
            'orden' => 'integer',
        ];
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class, 'plan_id');
    }

    /** @return list<string> */
    public function caracteristicas(): array
    {
        return array_values($this->features ?? []);
    }

    /** Los que se ofrecen en la landing y el registro. */
    public function scopeOfrecidos(Builder $query): Builder
    {
        return $query->where('activo', true)->where('publico', true)->orderBy('orden')->orderBy('monthly_price');
    }
}
