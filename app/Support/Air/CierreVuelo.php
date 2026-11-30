<?php

namespace App\Support\Air;

use App\Models\Contenedor;
use App\Models\Pieza;
use App\Models\User;
use App\Models\Vuelo;
use App\Models\VueloReserva;
use App\Support\Log\AlmacenLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageAIR · AIR-06 Manifiesto de carga y cierre.
 *
 * Manifiesto por vuelo: AWB confirmadas (o embarcadas), piezas, peso, naturaleza, origen, destino y
 * ULD (o "Granel"), con totales. "Cerrar vuelo": exige los ULD cerrados, baja las reservas que no se
 * confirmaron (vuelven a "sin vuelo"), embarca las confirmadas y bloquea los cambios. Se puede
 * reabrir mientras no despegó. "Marcar despegue": evento VUE para cada pieza embarcada y los ULD
 * quedan despachados. La interlínea (sacas de otros courriers) viene en una versión posterior.
 */
class CierreVuelo
{
    public const SIN_CONFIRMAR = 'Sin confirmar al cierre del vuelo.';

    public function __construct(private AlmacenLog $almacen, private Interlinea $interlinea) {}

    public function manifiesto(Vuelo $v): array
    {
        $reservas = VueloReserva::with(['guia.cliente:id,nombre', 'guia.sucursalOrigen:id,abreviatura', 'guia.sucursalDestino:id,abreviatura'])
            ->where('vuelo_id', $v->id)->whereIn('estado', ['CONFIRMADA', 'EMBARCADA'])->orderBy('id')->get();
        $ulds = Contenedor::where('vuelo_id', $v->id)->where('tipo', 'ULD')->orderBy('id')->get();
        $codigos = $ulds->pluck('codigo', 'id');
        $filas = $reservas->map(function (VueloReserva $x) use ($codigos) {
            $g = $x->guia;
            $en = Pieza::where('guia_id', $g->id)->pluck('contenedor_id')->map(fn ($id) => $codigos[$id] ?? 'Granel')->unique()->values();

            return [
                'guia_id' => $g->id, 'awb' => AceptacionAerea::awb($g), 'estado' => $x->estado, 'expedidor' => $g->cliente?->nombre,
                'consignatario' => $g->destinatario['nombre'] ?? null, 'piezas' => (int) $x->piezas, 'peso_kg' => (float) $x->peso_kg,
                'naturaleza' => $g->descripcion, 'tipo_carga' => $g->tipo_carga, 'origen' => $g->sucursalOrigen?->abreviatura, 'destino' => $g->sucursalDestino?->abreviatura,
                'uld' => $en->all(),
            ];
        })->sortBy('awb')->values();

        return [
            'vuelo' => VuelosAereos::resumen($v) + ['cerrado_en' => VuelosAereos::iso($v, 'cerrado_en')],
            'awb' => $filas->values(),
            'ulds' => $ulds->map(fn (Contenedor $c) => ['id' => $c->id, 'codigo' => $c->codigo, 'uld_tipo' => $c->uld_tipo, 'estado' => $c->estado, 'precinto' => $c->precinto,
                'peso_bruto_kg' => $c->peso_kg !== null ? (float) $c->peso_kg : null])->values(),
            'totales' => ['awb' => $filas->count(), 'piezas' => (int) $filas->sum('piezas'), 'peso_kg' => round((float) $filas->sum('peso_kg'), 2), 'ulds' => $ulds->count()],
            /** Reservas sin confirmar: al cerrar el vuelo se bajan. */
            'sin_confirmar' => VueloReserva::where('vuelo_id', $v->id)->where('estado', 'RESERVADA')->count(),
        ];
    }

    public function cerrar(Vuelo $v, User $user): array
    {
        return DB::transaction(function () use ($v, $user) {
            $v = Vuelo::lockForUpdate()->findOrFail($v->id);
            if ($v->estado !== 'PROGRAMADO') {
                throw ValidationException::withMessages(['vuelo' => "El vuelo {$v->numero_vuelo} está {$v->estado}."]);
            }
            $abiertos = Contenedor::where('vuelo_id', $v->id)->where('estado', 'ABIERTO')->pluck('codigo');
            if ($abiertos->isNotEmpty()) {
                throw ValidationException::withMessages(['vuelo' => 'Hay ULD abiertos: '.$abiertos->implode(', ').'. Cerralos (o vacialos) antes.']);
            }
            $ahora = now()->format('Y-m-d H:i:s');
            $bajadas = VueloReserva::where('vuelo_id', $v->id)->where('estado', 'RESERVADA')
                ->update(['estado' => 'DESCARGADA', 'motivo_descarga' => self::SIN_CONFIRMAR, 'descargada_en' => $ahora, 'descargada_por' => $user->id]);
            $embarcadas = VueloReserva::where('vuelo_id', $v->id)->where('estado', 'CONFIRMADA')->update(['estado' => 'EMBARCADA']);
            $v->update(['estado' => 'CERRADO', 'cerrado_en' => $ahora, 'cerrado_por' => $user->id]);

            return $this->manifiesto($v->refresh()) + ['embarcadas' => $embarcadas, 'bajadas_sin_confirmar' => $bajadas];
        });
    }

    /** Reabrir un vuelo cerrado que todavía no despegó (las embarcadas vuelven a confirmadas). */
    public function reabrir(Vuelo $v): array
    {
        return DB::transaction(function () use ($v) {
            $v = Vuelo::lockForUpdate()->findOrFail($v->id);
            if ($v->estado !== 'CERRADO') {
                throw ValidationException::withMessages(['vuelo' => "Solo se reabre un vuelo cerrado (está {$v->estado})."]);
            }
            VueloReserva::where('vuelo_id', $v->id)->where('estado', 'EMBARCADA')->update(['estado' => 'CONFIRMADA']);
            $v->update(['estado' => 'PROGRAMADO', 'cerrado_en' => null, 'cerrado_por' => null]);

            return $this->manifiesto($v->refresh());
        });
    }

    /** "Marcar despegue": VUE para cada pieza embarcada y los ULD despachados. */
    public function despegue(Vuelo $v, ?string $salidaReal, User $user): array
    {
        $r = DB::transaction(function () use ($v, $salidaReal, $user) {
            $v = Vuelo::lockForUpdate()->findOrFail($v->id);
            if ($v->estado !== 'CERRADO') {
                throw ValidationException::withMessages(['vuelo' => $v->estado === 'PROGRAMADO' ? 'Primero cerrá el vuelo.' : "El vuelo {$v->numero_vuelo} está {$v->estado}."]);
            }
            $ruta = $this->almacen->abreviatura($v->origen_id).' → '.$this->almacen->abreviatura($v->destino_id);
            $guias = VueloReserva::where('vuelo_id', $v->id)->where('estado', 'EMBARCADA')->pluck('guia_id');
            $piezas = Pieza::with('guia')->whereIn('guia_id', $guias)->orderBy('guia_id')->orderBy('nro_pieza')->get();
            foreach ($piezas as $p) {
                $this->almacen->evento($p, 'VUE', $v->origen_id, $user, "Vuelo {$v->numero_vuelo} {$ruta}");
            }
            Contenedor::where('vuelo_id', $v->id)->where('estado', 'CERRADO')->update(['estado' => 'DESPACHADO']);
            $v->update(['estado' => 'DESPEGADO', 'salida_real' => VuelosAereos::aUtc($salidaReal) ?? now()->format('Y-m-d H:i:s'), 'despegue_por' => $user->id]);

            return ['vuelo' => VuelosAereos::resumen($v->refresh()), 'awb' => $guias->count(), 'piezas' => $piezas->count(), 'guias' => $guias->all()];
        });
        // Interlínea: VUE también en la base de cada courier, para las piezas de sus sacas.
        $r['piezas_courier'] = $this->interlinea->propagarDespegue(Vuelo::findOrFail($v->id), $r['guias']);
        unset($r['guias']);

        return $r;
    }
}
