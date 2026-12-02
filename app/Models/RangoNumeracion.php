<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RangoNumeracion extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'rango_numeracion';

    protected $fillable = ['tipo', 'sucursal_id', 'dispositivo_id', 'desde', 'hasta', 'siguiente', 'activo',
        // ADM-26: talonario de guías impreso en papel, entregado a una sucursal o agencia.
        'talonario', 'entregado_a', 'entregado_en', 'impreso_en', 'motivo_anulacion', 'created_by'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'talonario' => 'boolean', 'desde' => 'integer', 'hasta' => 'integer', 'siguiente' => 'integer'];
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sucursal_id');
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    /**
     * ADM-18 · MSG-14: el celular numeró una guía sin conexión con su rango. Valida que el número
     * esté en un rango activo de ESE dispositivo y que no se haya usado, y corre `siguiente` (el
     * celular puede sincronizar fuera de orden: queda en el mayor usado + 1).
     *
     * @throws ValidationException
     */
    public static function usarNumeroDeDispositivo(int $dispositivoId, int $numero, string $tipo = 'GUIA'): void
    {
        DB::transaction(function () use ($dispositivoId, $numero, $tipo) {
            $rango = static::where('tipo', $tipo)->where('dispositivo_id', $dispositivoId)->where('activo', true)->where('talonario', false)
                ->where('desde', '<=', $numero)->where('hasta', '>=', $numero)->lockForUpdate()->first();
            if (! $rango) {
                throw ValidationException::withMessages(['numero' => "El número {$numero} no está en un rango activo asignado a este celular."]);
            }
            if (Guia::withTrashed()->where('numero', $numero)->exists()) {
                throw ValidationException::withMessages(['numero' => "El número {$numero} ya está usado por otra guía."]);
            }
            if ($numero >= $rango->siguiente) {
                $rango->update(['siguiente' => $numero + 1]);
            }
        });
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
            // Los rangos de dispositivo los usa solo el celular (numeración sin conexión).
            $rango = static::where('tipo', $tipo)->where('activo', true)->whereNull('dispositivo_id')->where('talonario', false)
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
                if (static::where('tipo', $tipo)->whereNull('dispositivo_id')->where('talonario', false)->exists()) {
                    throw new \RuntimeException("No hay ningún rango de numeración '{$tipo}' disponible: asigná uno nuevo en StageADMIN → Numeración.");
                }
                // Si ya hay bandas de celulares, el global arranca después de la última (no se superponen).
                $desde = (int) (static::where('tipo', $tipo)->where('talonario', false)->max('hasta') ?? 0) + 1;
                $rango = static::create(['tipo' => $tipo, 'sucursal_id' => null, 'desde' => $desde, 'hasta' => $desde + 99999998, 'siguiente' => $desde]);
            }

            // ADM-26: los números de un talonario impreso no se entregan nunca: se saltean.
            $numero = $rango->siguiente;
            while ($t = static::where('tipo', $tipo)->where('talonario', true)->where('desde', '<=', $numero)->where('hasta', '>=', $numero)->first()) {
                $numero = $t->hasta + 1;
            }
            if ($numero > $rango->hasta) {
                $rango->update(['siguiente' => $rango->hasta + 1]);

                return static::reservarNumero($tipo, $sucursalId);
            }
            $rango->update(['siguiente' => $numero + 1]);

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
