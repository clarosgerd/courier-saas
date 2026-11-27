<?php

namespace App\Support\Log;

use App\Models\Excepcion;
use App\Models\Inventario;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\UbicacionAlmacen;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-16 Inventarios: contar lo que hay en un almacén, zona o ubicación y compararlo con
 * el sistema (`fn_inventario_abrir` carga lo esperado; `fn_inventario_leer` registra cada lectura).
 *
 * Resultado por pieza (columna calculada de `inventario_item`): OK, FALTANTE (esperada y todavía no
 * leída), SOBRANTE (leída sin estar esperada) o MAL_UBICADA (leída en otra ubicación). Se puede contar
 * desde varios lectores a la vez: cada lectura dice en qué ubicación se leyó.
 */
class Inventarios
{
    public function __construct(private AlmacenLog $almacen) {}

    public function abrir(array $d, User $user): Inventario
    {
        $u = isset($d['ubicacion_id']) ? UbicacionAlmacen::findOrFail($d['ubicacion_id']) : null;
        if ($u && $u->almacen_id !== (int) $d['almacen_id']) {
            throw ValidationException::withMessages(['ubicacion_id' => 'La ubicación es de otro almacén.']);
        }
        $zona = $d['zona_id'] ?? $u?->zona_id;
        if ($zona && ! DB::table('zona_almacen')->where('id', $zona)->where('almacen_id', $d['almacen_id'])->exists()) {
            throw ValidationException::withMessages(['zona_id' => 'La zona es de otro almacén.']);
        }
        // No dos inventarios abiertos sobre las mismas ubicaciones.
        $nuevas = $this->ubicaciones((int) $d['almacen_id'], $u ? null : $zona, $u?->id);
        $abierto = Inventario::where('almacen_id', $d['almacen_id'])->where('estado', 'ABIERTO')->get()
            ->first(fn (Inventario $o) => array_intersect($nuevas, $this->ubicaciones($o->almacen_id, $o->zona_id, $o->ubicacion_id)));
        if ($abierto) {
            throw ValidationException::withMessages(['almacen_id' => "Ya hay un inventario abierto ({$abierto->id}) que cubre esa parte del almacén."]);
        }

        return DB::transaction(function () use ($d, $user, $u, $zona) {
            $i = Inventario::create(['almacen_id' => $d['almacen_id'], 'zona_id' => $u ? null : $zona, 'ubicacion_id' => $u?->id,
                'tipo' => $d['tipo'] ?? 'TOTAL', 'iniciado_por' => $user->id, 'iniciado_en' => now()->format('Y-m-d H:i:s')]);
            DB::selectOne('select fn_inventario_abrir(?) as n', [$i->id]);

            return $i;
        });
    }

    /**
     * Una lectura del conteo: una ubicación (queda activa) o una pieza leída en la ubicación activa.
     *
     * @return array{resultado: string, mensaje: string, ubicacion: array|null, pieza: array|null}
     */
    public function leer(Inventario $i, User $user, string $codigo, ?int $ubicacionId): array
    {
        $this->exigirAbierto($i);
        $codigo = trim($codigo);
        $s = DB::table('almacen')->where('id', $i->almacen_id)->value('sucursal_id');
        $u = UbicacionAlmacen::where('almacen_id', $i->almacen_id)->whereRaw('upper(codigo) = upper(?)', [$codigo])->first();
        if ($u) {
            if (! $this->enAlcance($i, $u)) {
                return ['resultado' => 'FUERA_DE_ALCANCE', 'mensaje' => "La ubicación {$u->codigo} no es parte de este inventario.", 'ubicacion' => null, 'pieza' => null];
            }

            return ['resultado' => 'UBICACION', 'mensaje' => "Ubicación {$u->codigo}: ahora leé las piezas.", 'ubicacion' => ['id' => $u->id, 'codigo' => $u->codigo], 'pieza' => null];
        }
        $ubicacion = $ubicacionId ? UbicacionAlmacen::where('almacen_id', $i->almacen_id)->find($ubicacionId) : null;
        if (! $ubicacion || ! $this->enAlcance($i, $ubicacion)) {
            return ['resultado' => 'SIN_UBICACION', 'mensaje' => 'Primero leé la ubicación (estante).', 'ubicacion' => null, 'pieza' => null];
        }
        $pieza = Pieza::with('guia')->where('codigo', $codigo)->first();
        $previo = $pieza ? DB::table('inventario_item')->where('inventario_id', $i->id)->where('pieza_id', $pieza->id)->first() : null;
        if ($previo?->encontrado && (int) $previo->ubicacion_encontrada_id === $ubicacion->id) {
            $resultado = 'DUPLICADA';
        } else {
            $resultado = DB::selectOne('select fn_inventario_leer(?, ?, ?) as r', [$i->id, $codigo, $ubicacion->id])->r;
        }
        Lectura::create([
            'tipo' => 'INVENTARIO', 'pieza_id' => $pieza?->id, 'almacen_id' => $i->almacen_id, 'ubicacion_id' => $ubicacion->id, 'inventario_id' => $i->id,
            'user_id' => $user->id, 'codigo_leido' => mb_substr($codigo, 0, 40), 'resultado' => match ($resultado) {
                'DESCONOCIDA' => 'DESCONOCIDA', 'DUPLICADA' => 'DUPLICADA', 'SOBRANTE' => 'AJENA', default => 'OK',
            }, 'leido_en' => now()->format('Y-m-d H:i:s'), 'sucursal_id' => $s, 'detalle' => "Inventario {$i->id}: {$resultado}",
        ]);
        $esperada = $previo?->ubicacion_esperada_id ? UbicacionAlmacen::whereKey($previo->ubicacion_esperada_id)->value('codigo') : null;

        return [
            'resultado' => $resultado,
            'mensaje' => match ($resultado) {
                'OK' => 'Correcta.', 'DUPLICADA' => 'Ya la contaste.', 'DESCONOCIDA' => 'Código desconocido.',
                'SOBRANTE' => 'No se esperaba en este inventario: sobrante.',
                'MAL_UBICADA' => "Mal ubicada: el sistema la tenía en {$esperada}.",
                default => $resultado,
            },
            'ubicacion' => ['id' => $ubicacion->id, 'codigo' => $ubicacion->codigo],
            'pieza' => $pieza ? $this->almacen->piezaJson($pieza) : null,
        ];
    }

    /** "124 de 130": esperadas encontradas / esperadas; y los totales por resultado. */
    public function contador(Inventario $i): array
    {
        $f = DB::selectOne("select count(*) filter (where esperado) as esperado, count(*) filter (where esperado and encontrado) as encontradas,
                count(*) filter (where resultado = 'OK') as ok, count(*) filter (where resultado = 'FALTANTE') as faltantes,
                count(*) filter (where resultado = 'SOBRANTE') as sobrantes, count(*) filter (where resultado = 'MAL_UBICADA') as mal_ubicadas
            from inventario_item where inventario_id = ?", [$i->id]);

        return ['esperado' => (int) $f->esperado, 'encontradas' => (int) $f->encontradas, 'texto' => "{$f->encontradas} de {$f->esperado}",
            'resultados' => ['ok' => (int) $f->ok, 'faltantes' => (int) $f->faltantes, 'sobrantes' => (int) $f->sobrantes, 'mal_ubicadas' => (int) $f->mal_ubicadas]];
    }

    /** Pendientes (esperadas sin leer) agrupados por su ubicación. */
    public function pendientes(Inventario $i): array
    {
        return DB::table('inventario_item')->join('pieza', 'pieza.id', '=', 'inventario_item.pieza_id')
            ->leftJoin('ubicacion_almacen as u', 'u.id', '=', 'inventario_item.ubicacion_esperada_id')
            ->where('inventario_item.inventario_id', $i->id)->where('inventario_item.esperado', true)->where('inventario_item.encontrado', false)
            ->orderBy('u.codigo')->orderBy('pieza.codigo')->get(['u.codigo as ubicacion', 'pieza.codigo'])
            ->groupBy('ubicacion')->map(fn ($g, $ub) => ['ubicacion' => $ub ?: null, 'piezas' => $g->pluck('codigo')->values()->all()])->values()->all();
    }

    /** Ítems por resultado (pestañas), con ubicación esperada → encontrada. */
    public function items(Inventario $i, ?string $resultado = null)
    {
        return DB::table('inventario_item as it')->join('pieza', 'pieza.id', '=', 'it.pieza_id')->join('guia', 'guia.id', '=', 'pieza.guia_id')
            ->leftJoin('ubicacion_almacen as ue', 'ue.id', '=', 'it.ubicacion_esperada_id')
            ->leftJoin('ubicacion_almacen as uf', 'uf.id', '=', 'it.ubicacion_encontrada_id')
            ->where('it.inventario_id', $i->id)->when($resultado, fn ($q) => $q->where('it.resultado', $resultado))
            ->orderBy('it.resultado')->orderBy('pieza.codigo')
            ->get(['it.pieza_id', 'pieza.codigo', 'guia.numero as guia', 'pieza.estado', 'it.resultado', 'ue.codigo as esperada', 'uf.codigo as encontrada',
                DB::raw('substr(it.leido_en::text, 1, 16) as leido_en')]);
    }

    /** "Corregir ubicación" en masa: las mal ubicadas y sobrantes pasan a donde se encontraron. */
    public function corregirUbicacion(Inventario $i, ?array $piezaIds): int
    {
        $items = DB::table('inventario_item')->where('inventario_id', $i->id)->whereIn('resultado', ['MAL_UBICADA', 'SOBRANTE'])
            ->whereNotNull('ubicacion_encontrada_id')->when($piezaIds, fn ($q) => $q->whereIn('pieza_id', $piezaIds))->get(['pieza_id', 'ubicacion_encontrada_id']);
        foreach ($items as $it) {
            Pieza::whereKey($it->pieza_id)->update(['ubicacion_id' => $it->ubicacion_encontrada_id]);
        }

        return $items->count();
    }

    /** Excepción por cada faltante (SIN_LECTURA, alta): se cierra sola si la pieza vuelve a leerse. */
    public function excepcionesFaltantes(Inventario $i, ?array $piezaIds): int
    {
        $s = DB::table('almacen')->where('id', $i->almacen_id)->value('sucursal_id');
        $n = 0;
        foreach ($this->items($i, 'FALTANTE')->when($piezaIds, fn ($c) => $c->whereIn('pieza_id', $piezaIds)) as $it) {
            if (Excepcion::where('pieza_id', $it->pieza_id)->where('tipo', 'SIN_LECTURA')->where('estado', '<>', 'CERRADA')->exists()) {
                continue;
            }
            Excepcion::create([
                'tipo' => 'SIN_LECTURA', 'severidad' => 'ALTA', 'guia_id' => Pieza::whereKey($it->pieza_id)->value('guia_id'), 'pieza_id' => $it->pieza_id,
                'sucursal_id' => $s, 'detalle' => "Pieza {$it->codigo}: faltante en el inventario {$i->id} (esperada en ".($it->esperada ?? 'el almacén').').',
                'estado' => 'ABIERTA', 'detectada_en' => now(),
            ]);
            $n++;
        }

        return $n;
    }

    public function cerrar(Inventario $i, User $user, ?string $observaciones): void
    {
        $this->exigirAbierto($i);
        $i->update(['estado' => 'CERRADO', 'cerrado_por' => $user->id, 'cerrado_en' => now()->format('Y-m-d H:i:s'), 'observaciones' => $observaciones]);
    }

    public function anular(Inventario $i, User $user, ?string $observaciones): void
    {
        $this->exigirAbierto($i);
        $i->update(['estado' => 'ANULADO', 'cerrado_por' => $user->id, 'cerrado_en' => now()->format('Y-m-d H:i:s'), 'observaciones' => $observaciones]);
    }

    /** @return list<int> ubicaciones que cubre un alcance (todo el almacén, una zona o una ubicación) */
    private function ubicaciones(int $almacen, ?int $zona, ?int $ubicacion): array
    {
        return $ubicacion ? [$ubicacion] : UbicacionAlmacen::where('almacen_id', $almacen)->when($zona, fn ($q) => $q->where('zona_id', $zona))->pluck('id')->all();
    }

    private function enAlcance(Inventario $i, UbicacionAlmacen $u): bool
    {
        return $u->almacen_id === $i->almacen_id && (! $i->zona_id || $u->zona_id === $i->zona_id) && (! $i->ubicacion_id || $u->id === $i->ubicacion_id);
    }

    private function exigirAbierto(Inventario $i): void
    {
        if ($i->estado !== 'ABIERTO') {
            throw ValidationException::withMessages(['inventario' => 'El inventario está '.mb_strtolower($i->estado).'.']);
        }
    }
}
