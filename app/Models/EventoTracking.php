<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Inmutable a nivel de BD (triggers en la migración que crea esta tabla) --
 * `Eloquent::update()`/`delete()` sobre un evento existente revienta con el
 * QueryException del trigger de Postgres, a propósito. Para "corregir" un
 * evento se crea uno nuevo con `anula_evento_id` apuntando al anterior.
 */
class EventoTracking extends Model
{
    use HasUuids;

    // No hay created_at/updated_at -- esta tabla usa ocurrido_en/registrado_en
    // (ver la migración). Bug real encontrado en el smoke test de esta fase:
    // Eloquent intenta escribir created_at por defecto si no se desactiva esto.
    public $timestamps = false;

    protected $table = 'evento_tracking';

    protected $fillable = [
        'pieza_id', 'guia_id', 'estado', 'ocurrido_en', 'user_id', 'sucursal_id',
        'punto', 'referencia', 'descripcion', 'nota_interna', 'anula_evento_id',
    ];

    protected function casts(): array
    {
        return [
            'ocurrido_en' => 'datetime',
            'registrado_en' => 'datetime',
            'referencia' => 'array',
        ];
    }

    public function setPuntoAttribute(mixed $value): void
    {
        if (is_array($value)) {
            [$lng, $lat] = [(float) $value[0], (float) $value[1]];
            $value = DB::raw("ST_GeogFromText('POINT({$lng} {$lat})')");
        }

        $this->attributes['punto'] = $value;
    }

    public function pieza(): BelongsTo
    {
        return $this->belongsTo(Pieza::class);
    }

    public function guia(): BelongsTo
    {
        return $this->belongsTo(Guia::class);
    }

    public function estadoTracking(): BelongsTo
    {
        return $this->belongsTo(EstadoTracking::class, 'estado', 'codigo');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function anulaEvento(): BelongsTo
    {
        return $this->belongsTo(EventoTracking::class, 'anula_evento_id');
    }
}
