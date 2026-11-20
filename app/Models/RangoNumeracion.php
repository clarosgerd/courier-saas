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
        return ['activo' => 'boolean'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    /**
     * Reserva el siguiente número del rango activo de `$tipo` para la
     * sucursal dada (o cualquiera activo del mismo tipo si no hay uno
     * específico), bloqueando la fila para que 2 guías concurrentes no
     * reciban el mismo número. Si no existe ningún rango, se crea uno por
     * defecto (1..99 999 999) la primera vez que se necesita.
     */
    public static function reservarNumero(string $tipo = 'GUIA', ?int $sucursalId = null): int
    {
        return DB::transaction(function () use ($tipo, $sucursalId) {
            $rango = static::where('tipo', $tipo)->where('activo', true)
                ->where(function ($query) use ($sucursalId) {
                    $query->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id');
                })
                ->orderByRaw('sucursal_id is null') // prioriza el rango específico de la sucursal
                ->lockForUpdate()
                ->first();

            if (! $rango) {
                $rango = static::create(['tipo' => $tipo, 'sucursal_id' => $sucursalId, 'desde' => 1, 'hasta' => 99999999, 'siguiente' => 1]);
            }

            if ($rango->siguiente > $rango->hasta) {
                throw new \RuntimeException("Rango de numeración '{$tipo}' agotado (hasta {$rango->hasta})");
            }

            $numero = $rango->siguiente;
            $rango->increment('siguiente');

            return $numero;
        });
    }
}
