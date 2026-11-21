<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Equivalente a `manifiesto` del .sql. Reemplaza a `Manifest`/`manifests`
 * (T19) -- cutover completo (decisión del usuario, posterior a la fase 10):
 * `ManifestController` y sus Actions ahora operan sobre este modelo +
 * `Despacho`/`ManifiestoItem`, no sobre `Manifest`. A diferencia de
 * `Manifest` (que ligaba `guia.manifest_id` directo), acá la guía entra vía
 * su `pieza` en `manifiesto_item` -- no hay relación `guias()` directa de
 * Eloquent porque `manifiesto_item` no tiene `guia_id` (ver `guias()` abajo).
 */
class Manifiesto extends Model
{
    protected $table = 'manifiesto';

    public const UPDATED_AT = null;

    protected $attributes = ['estado' => 'ABIERTO'];

    protected $fillable = [
        'numero', 'sucursal_origen_id', 'sucursal_destino_id', 'estado', 'emitido_en', 'emitido_por',
        'entregado_a', 'firma_url', 'recibido_en', 'recibido_por', 'notas',
    ];

    protected static function booted(): void
    {
        static::creating(function (Manifiesto $manifiesto) {
            $manifiesto->numero ??= RangoNumeracion::reservarNumero('MANIFIESTO', $manifiesto->sucursal_origen_id);
        });
    }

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

    /**
     * Las guías del manifiesto, vía `items.pieza.guia` -- no es una relación
     * `HasMany` real porque `manifiesto_item` no tiene `guia_id` (solo
     * `pieza_id`/`contenedor_id`). Hoy (cutover sin consolidación por
     * contenedor en esta primera vuelta) solo mira `pieza_id`.
     */
    public function guias(): Collection
    {
        return $this->items()->whereNotNull('pieza_id')->with('pieza.guia')->get()
            ->pluck('pieza.guia')->filter()->unique('id')->values();
    }
}
