<?php

namespace App\Actions\Tarifas;

use App\Models\Ciudad;
use App\Models\TarifaDistancia;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use App\Support\Tarifas\TramosValidator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * ADM-08 -- carga de precios de un tarifario, compartida por el editor web (Livewire) y la API de
 * StageADMIN:
 * - MATRIZ: rangos de peso por ruta (ciudad origen → destino), con "copiar a" otras rutas.
 * - DISTANCIA: tramos de km del tarifario.
 *
 * Filas: `desde`, `hasta` (null/'' = sin tope), `base`, y además `adicional` (MATRIZ, por kg
 * adicional) o `por_km`, `por_kg`, `peso_minimo` (DISTANCIA). Cada guardado reemplaza las filas
 * de esa ruta/tarifario y deja un evento `precios` en la auditoría del tarifario.
 */
class PreciosTarifarioAction
{
    public const ALCANCES_COPIA = ['inversa', 'fila', 'vacias', 'todas'];

    /** @return Collection<int, TarifaRango> */
    public function rangos(Tarifario $tarifario, int $origenId, int $destinoId): Collection
    {
        return TarifaRango::where('tarifario_id', $tarifario->id)
            ->where('ciudad_origen_id', $origenId)->where('ciudad_destino_id', $destinoId)
            ->orderBy('peso_desde')->get();
    }

    /** @return int cantidad de rangos guardados */
    public function guardarRuta(Tarifario $tarifario, int $origenId, int $destinoId, array $filas, ?User $actor): int
    {
        $this->exigirMetodo($tarifario, 'MATRIZ');
        $filas = $this->validarFilas($filas, 'kg', [
            'filas.*.base' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.adicional' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);

        DB::transaction(function () use ($tarifario, $origenId, $destinoId, $filas) {
            $this->rangos($tarifario, $origenId, $destinoId)->each->delete();
            foreach ($filas as $f) {
                TarifaRango::create([
                    'tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $origenId, 'ciudad_destino_id' => $destinoId,
                    'peso_desde' => $f['desde'], 'peso_hasta' => self::tope($f['hasta'] ?? null),
                    'importe_base' => $f['base'], 'importe_kg_adicional' => $f['adicional'],
                ]);
            }
        });

        $this->registrar($tarifario, $actor, 'Precios de '.$this->nombreRuta($origenId, $destinoId).': '.count($filas).' rango(s)');

        return count($filas);
    }

    public function vaciarRuta(Tarifario $tarifario, int $origenId, int $destinoId, ?User $actor): void
    {
        $this->exigirMetodo($tarifario, 'MATRIZ');
        $this->rangos($tarifario, $origenId, $destinoId)->each->delete();
        $this->registrar($tarifario, $actor, 'Precios de '.$this->nombreRuta($origenId, $destinoId).' eliminados');
    }

    /**
     * Copia los rangos GUARDADOS de una ruta a: `inversa` (destino → origen), `fila` (mismo origen,
     * todos los destinos), `vacias` (toda ruta sin precios) o `todas`. Pisa lo que tuvieran.
     *
     * @return int cantidad de rutas a las que se copió
     */
    public function copiarRuta(Tarifario $tarifario, int $origenId, int $destinoId, string $alcance, ?User $actor): int
    {
        $this->exigirMetodo($tarifario, 'MATRIZ');
        $origen = $this->rangos($tarifario, $origenId, $destinoId);
        if ($origen->isEmpty()) {
            throw ValidationException::withMessages(['ruta' => 'Esta ruta no tiene precios guardados para copiar.']);
        }

        $ciudades = Ciudad::where('activo', true)->pluck('id');
        $conPrecio = TarifaRango::where('tarifario_id', $tarifario->id)
            ->get(['ciudad_origen_id', 'ciudad_destino_id'])->map(fn ($r) => $r->ciudad_origen_id.'-'.$r->ciudad_destino_id)->unique();

        $destinos = match ($alcance) {
            'inversa' => collect([[$destinoId, $origenId]]),
            'fila' => $ciudades->map(fn ($d) => [$origenId, $d]),
            'vacias', 'todas' => $ciudades->crossJoin($ciudades),
            default => throw ValidationException::withMessages(['alcance' => 'Alcance inválido: inversa, fila, vacias o todas.']),
        };
        $destinos = $destinos
            ->reject(fn ($par) => $par[0] === $origenId && $par[1] === $destinoId)
            ->reject(fn ($par) => $alcance === 'vacias' && $conPrecio->contains($par[0].'-'.$par[1]))
            ->values();

        DB::transaction(function () use ($tarifario, $destinos, $origen) {
            foreach ($destinos as [$o, $d]) {
                $this->rangos($tarifario, $o, $d)->each->delete();
                foreach ($origen as $r) {
                    TarifaRango::create(['ciudad_origen_id' => $o, 'ciudad_destino_id' => $d]
                        + $r->only(['tarifario_id', 'peso_desde', 'peso_hasta', 'importe_base', 'importe_kg_adicional']));
                }
            }
        });

        $this->registrar($tarifario, $actor, 'Precios de '.$this->nombreRuta($origenId, $destinoId)." copiados a {$destinos->count()} ruta(s)");

        return $destinos->count();
    }

    /** @return int cantidad de tramos guardados */
    public function guardarTramos(Tarifario $tarifario, array $filas, ?User $actor): int
    {
        $this->exigirMetodo($tarifario, 'DISTANCIA');
        $filas = $this->validarFilas($filas, 'km', [
            'filas.*.base' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.por_km' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.por_kg' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'filas.*.peso_minimo' => ['required', 'numeric', 'min:0', 'max:99999'],
        ]);

        DB::transaction(function () use ($tarifario, $filas) {
            $tarifario->distancias()->delete();
            foreach ($filas as $f) {
                TarifaDistancia::create([
                    'tarifario_id' => $tarifario->id, 'km_desde' => $f['desde'], 'km_hasta' => self::tope($f['hasta'] ?? null),
                    'importe_base' => $f['base'], 'importe_km' => $f['por_km'], 'importe_kg' => $f['por_kg'], 'peso_minimo' => $f['peso_minimo'],
                ]);
            }
        });

        $this->registrar($tarifario, $actor, 'Tramos de distancia: '.count($filas).' tramo(s)');

        return count($filas);
    }

    public function tienePrecios(Tarifario $tarifario): bool
    {
        return $tarifario->rangos()->exists() || $tarifario->distancias()->exists();
    }

    public function nombreRuta(int $origenId, int $destinoId): string
    {
        $nombres = Ciudad::whereIn('id', [$origenId, $destinoId])->pluck('nombre', 'id');

        return ($nombres[$origenId] ?? '?').' → '.($nombres[$destinoId] ?? '?');
    }

    /** Reglas por campo + `TramosValidator`; los errores de superposición van a `filas`. */
    private function validarFilas(array $filas, string $unidad, array $reglasExtra): array
    {
        $filas = Validator::make(['filas' => $filas], [
            'filas' => ['required', 'array', 'min:1', 'max:200'],
            'filas.*.desde' => ['required', 'numeric', 'min:0', 'max:99999'],
            'filas.*.hasta' => ['nullable', 'numeric', 'min:0', 'max:99999'],
        ] + $reglasExtra, [
            'filas.required' => 'Agregá al menos un tramo.',
        ], [
            'filas.*.desde' => 'desde', 'filas.*.hasta' => 'hasta', 'filas.*.base' => 'importe base',
            'filas.*.adicional' => 'por kg adicional', 'filas.*.por_km' => 'por km', 'filas.*.por_kg' => 'por kg',
            'filas.*.peso_minimo' => 'peso mínimo',
        ])->validate()['filas'];

        $errores = TramosValidator::errores($filas, $unidad);
        if ($errores !== []) {
            throw ValidationException::withMessages(['filas' => $errores]);
        }

        return collect($filas)->sortBy(fn ($f) => (float) $f['desde'])->values()->all();
    }

    private function exigirMetodo(Tarifario $tarifario, string $metodo): void
    {
        if ($tarifario->metodo !== $metodo) {
            throw ValidationException::withMessages(['metodo' => $metodo === 'MATRIZ'
                ? 'Este tarifario es por distancia: se carga por tramos de km, no por ruta.'
                : 'Este tarifario es por matriz: se carga por ruta (origen → destino), no por tramos de km.']);
        }
    }

    private function registrar(Tarifario $tarifario, ?User $actor, string $descripcion): void
    {
        activity()->performedOn($tarifario)->causedBy($actor)->event('precios')->log($descripcion);
    }

    private static function tope(mixed $valor): mixed
    {
        return $valor === null || $valor === '' ? null : $valor;
    }
}
