<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class RangoNumeracion extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'rango_numeracion';

    protected $fillable = ['tipo', 'sucursal_id', 'desde', 'hasta', 'siguiente', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'desde' => 'integer', 'hasta' => 'integer', 'siguiente' => 'integer'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    /**
     * Reserva el siguiente número del rango activo de `$tipo` para la
     * sucursal dada (o cualquiera activo del mismo tipo si no hay uno
     * específico), bloqueando la fila para que 2 guías concurrentes no
     * reciban el mismo número.
     *
     * Bug real encontrado con el primer test que usó 2 sucursales (fase 4):
     * si el resguardo de "no existe ningún rango" crea uno DISTINTO por cada
     * sucursal, los dos arrancan en el mismo `siguiente=1` -- y `numero` es
     * único por `tipo` en toda la guía, no por sucursal, así que la segunda
     * guía de la segunda sucursal choca con la primera de la primera. Rangos
     * por sucursal tienen que tener bandas sin superponerse (una decisión de
     * negocio real, administrable), así que el resguardo automático solo
     * crea un rango GLOBAL (`sucursal_id = NULL`), nunca uno por sucursal --
     * asignar bandas específicas por sucursal queda para cuando se
     * administren a mano.
     */
    public static function reservarNumero(string $tipo = 'GUIA', ?int $sucursalId = null): int
    {
        return DB::transaction(function () use ($tipo, $sucursalId) {
            // StageADMIN (ADM-18): los rangos agotados se saltean -- "asignar nuevo rango" agrega uno
            // y el viejo queda como historial. Entre los usables: primero el de la sucursal, después
            // el global; dentro de cada uno, el de banda más baja.
            $rango = static::where('tipo', $tipo)->where('activo', true)
                ->whereColumn('siguiente', '<=', 'hasta')
                ->where(function ($query) use ($sucursalId) {
                    $query->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id');
                })
                ->orderByRaw('sucursal_id is null')
                ->orderBy('desde')
                ->lockForUpdate()
                ->first();

            if (! $rango) {
                // El resguardo automático solo vale para una empresa que TODAVÍA no tiene ningún
                // rango de este tipo: si ya hubo rangos (agotados o desactivados), crear 1..99999999
                // volvería a entregar números ya usados.
                if (static::where('tipo', $tipo)->exists()) {
                    throw new \RuntimeException("No hay ningún rango de numeración '{$tipo}' disponible: asigná uno nuevo en StageADMIN → Numeración.");
                }
                $rango = static::create(['tipo' => $tipo, 'sucursal_id' => null, 'desde' => 1, 'hasta' => 99999999, 'siguiente' => 1]);
            }

            $numero = $rango->siguiente;
            $rango->increment('siguiente');

            return $numero;
        });
    }

    public function consumidoPct(): float
    {
        $total = $this->hasta - $this->desde + 1;

        return $total > 0 ? round(($this->siguiente - $this->desde) * 100 / $total, 1) : 100.0;
    }

    public function disponibles(): int
    {
        return max(0, $this->hasta - $this->siguiente + 1);
    }
}
