<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Equivalente a `manifiesto` del .sql -- no confundir con `Manifest`/`manifests` (T19), que sigue siendo el activo hoy (ver nota de la migración). */
class Manifiesto extends Model
{
    protected $table = 'manifiesto';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'ABIERTO'];

    protected $fillable = [
        'numero', 'sucursal_origen_id', 'sucursal_destino_id', 'estado', 'emitido_en', 'emitido_por',
        'entregado_a', 'firma_url', 'recibido_en', 'recibido_por', 'notas',
    ];

    protected function casts(): array
    {
        return ['emitido_en' => 'datetime', 'recibido_en' => 'datetime'];
    }

    public function sucursalOrigen(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_origen_id');
    }

    public function sucursalDestino(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_destino_id');
    }

    public function emitidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'emitido_por');
    }

    public function recibidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recibido_por');
    }

    public function despachos(): BelongsToMany
    {
        return $this->belongsToMany(Despacho::class, 'despacho_manifiesto')->withPivot('orden');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ManifiestoItem::class);
    }
}
