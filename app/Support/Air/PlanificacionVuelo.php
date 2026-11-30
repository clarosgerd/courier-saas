<?php

namespace App\Support\Air;

use App\Models\Contenedor;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\User;
use App\Models\Vuelo;
use App\Models\VueloReserva;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageAIR · AIR-04 Planificación de carga del vuelo.
 *
 * Izquierda: AWB aceptadas de la ruta que no están en ningún vuelo (prioridad, peso, antigüedad y
 * candado si les falta la inspección). Derecha: las asignadas al vuelo. Asignar reserva lugar (o
 * lo confirma, solo con inspección aprobada o expedidor conocido); "Desembarcar" saca la AWB con
 * motivo y, si se elige, la pasa a otro vuelo de la misma ruta. Nunca se supera la capacidad (kg ni
 * m³) y todo se hace con el vuelo bloqueado para que dos agentes no vendan el mismo lugar.
 */
class PlanificacionVuelo
{
    public const ACTIVAS = ['RESERVADA', 'CONFIRMADA'];

    public function tablero(Vuelo $v): array
    {
        $r = VuelosAereos::resumen($v);
        $asignadas = VueloReserva::with('guia.cliente:id,nombre')->where('vuelo_id', $v->id)->whereIn('estado', VuelosAereos::OCUPAN)->orderBy('id')->get();
        $sinInspeccion = $asignadas->filter(fn ($x) => $x->estado === 'RESERVADA' && ! AceptacionAerea::habilitada($x->guia))->count();
        $alertas = array_values(array_filter([
            $r['exceso_kg'] > 0 ? ['nivel' => 'ROJA', 'mensaje' => "Supera la capacidad por {$r['exceso_kg']} kg."] : null,
            $r['capacidad_m3'] && $r['ocupado_m3'] > $r['capacidad_m3'] ? ['nivel' => 'ROJA', 'mensaje' => 'Supera el volumen por '.round($r['ocupado_m3'] - $r['capacidad_m3'], 3).' m³.'] : null,
            $r['minutos_para_cierre'] !== null && $r['minutos_para_cierre'] >= 0 && $r['minutos_para_cierre'] <= 30 && $v->estado === 'PROGRAMADO'
                ? ['nivel' => 'AMARILLA', 'mensaje' => "Cierra la carga en {$r['minutos_para_cierre']} min."] : null,
            $sinInspeccion ? ['nivel' => 'AMARILLA', 'mensaje' => "{$sinInspeccion} AWB sin inspección: no se pueden confirmar."] : null,
        ]));

        return [
            'vuelo' => $r, 'alertas' => $alertas,
            'pendientes' => $this->pendientes($v)->values(),
            'asignadas' => $asignadas->map(fn (VueloReserva $x) => $this->fila($x->guia) + ['estado' => $x->estado,
                'peso_kg' => (float) $x->peso_kg, 'volumen_m3' => $x->volumen_m3 !== null ? (float) $x->volumen_m3 : null])->values(),
        ];
    }

    /** AWB de la ruta sin vuelo: primero las restringidas (perecibles, animales vivos, valores), después las más antiguas. */
    public function pendientes(Vuelo $v): Collection
    {
        return Guia::with('cliente:id,nombre')->where('tipo', 'AWB')->where('sucursal_origen_id', $v->origen_id)->where('sucursal_destino_id', $v->destino_id)
            ->whereNotIn('estado', ['ANU', 'ENT'])
            ->whereNotExists(fn ($q) => $q->from('vuelo_reserva')->whereColumn('vuelo_reserva.guia_id', 'guia.id')->whereIn('vuelo_reserva.estado', VuelosAereos::OCUPAN))
            ->orderBy('created_at')->limit(300)->get()
            ->map(fn (Guia $g) => $this->fila($g) + ['peso_kg' => (float) $g->peso_real_kg, 'volumen_m3' => VuelosAereos::volumen($g)])
            ->sortBy(fn ($f) => [$f['prioridad'] === 'ALTA' ? 0 : 1, -$f['horas_en_espera']]);
    }

    /**
     * Asignar AWB al vuelo (reservar o, con `confirmar`, confirmar).
     *
     * @param  list<string>  $guiaIds
     */
    public function asignar(Vuelo $v, array $guiaIds, bool $confirmar, User $agente): array
    {
        return DB::transaction(function () use ($v, $guiaIds, $confirmar, $agente) {
            $v = $this->bloquear($v);
            $guias = Guia::where('tipo', 'AWB')->whereIn('id', $guiaIds)->get();
            if ($guias->count() !== count(array_unique($guiaIds))) {
                throw ValidationException::withMessages(['guia_ids' => 'Alguna AWB no existe.']);
            }
            foreach ($guias as $g) {
                $this->validarRuta($v, $g);
                $otra = VueloReserva::with('vuelo:id,numero_vuelo')->where('guia_id', $g->id)->whereIn('estado', VuelosAereos::OCUPAN)->first();
                if ($otra) {
                    $donde = $otra->vuelo_id === $v->id ? 'ya está en este vuelo' : "ya está en el vuelo {$otra->vuelo->numero_vuelo}: usá Desembarcar para moverla";
                    throw ValidationException::withMessages(['guia_ids' => AceptacionAerea::awb($g).": {$donde}."]);
                }
            }
            if ($confirmar) {
                $this->candado($guias);
            }
            $filas = $guias->map(fn (Guia $g) => ['guia' => $g, 'kg' => (float) $g->peso_real_kg, 'm3' => VuelosAereos::volumen($g)]);
            $this->capacidad($v, $filas->sum('kg'), $filas->sum('m3'));
            foreach ($filas as $f) {
                $this->reservar($v, $f['guia'], $f['kg'], $f['m3'], $confirmar ? 'CONFIRMADA' : 'RESERVADA', $agente);
            }

            return $this->tablero($v);
        });
    }

    /** Pasar a CONFIRMADA las reservas del vuelo (con candado de seguridad). */
    public function confirmar(Vuelo $v, array $guiaIds): array
    {
        return DB::transaction(function () use ($v, $guiaIds) {
            $v = $this->bloquear($v);
            $reservas = VueloReserva::with('guia')->where('vuelo_id', $v->id)->whereIn('guia_id', $guiaIds)->where('estado', 'RESERVADA')->get();
            if ($reservas->count() !== count(array_unique($guiaIds))) {
                throw ValidationException::withMessages(['guia_ids' => 'Alguna AWB no está reservada en este vuelo.']);
            }
            $this->candado($reservas->pluck('guia'));
            foreach ($reservas as $x) {
                $x->update(['estado' => 'CONFIRMADA', 'confirmada_en' => now()->format('Y-m-d H:i:s')]);
            }

            return $this->tablero($v);
        });
    }

    /** "Desembarcar": saca la AWB del vuelo con motivo y, si se indica, la pasa a otro vuelo de la ruta. */
    public function desembarcar(Vuelo $v, string $guiaId, string $motivo, ?int $destinoId, User $agente): array
    {
        return DB::transaction(function () use ($v, $guiaId, $motivo, $destinoId, $agente) {
            $v = $this->bloquear($v);
            $x = VueloReserva::with('guia')->where('vuelo_id', $v->id)->where('guia_id', $guiaId)->whereIn('estado', VuelosAereos::OCUPAN)->first()
                ?? throw ValidationException::withMessages(['guia_id' => 'La AWB no está en este vuelo.']);
            if ($x->estado === 'EMBARCADA') {
                throw ValidationException::withMessages(['guia_id' => 'Ya está embarcada: el vuelo cerró.']);
            }
            if (Pieza::where('guia_id', $x->guia_id)->whereIn('contenedor_id', Contenedor::where('vuelo_id', $v->id)->select('id'))->exists()) {
                throw ValidationException::withMessages(['guia_id' => 'Tiene piezas armadas en un ULD de este vuelo: quitalas primero.']);
            }
            $hacia = null;
            if ($destinoId) {
                if ($destinoId === $v->id) {
                    throw ValidationException::withMessages(['vuelo_destino_id' => 'Elegí otro vuelo.']);
                }
                $hacia = $this->bloquear(Vuelo::findOrFail($destinoId));
                $this->validarRuta($hacia, $x->guia);
                $this->capacidad($hacia, (float) $x->peso_kg, (float) $x->volumen_m3);
            }
            $estabaConfirmada = $x->estado === 'CONFIRMADA';
            $x->update(['estado' => 'DESCARGADA', 'motivo_descarga' => $motivo, 'descargada_en' => now()->format('Y-m-d H:i:s'),
                'descargada_por' => $agente->id, 'movida_a_vuelo_id' => $hacia?->id]);
            if ($hacia) {
                $this->reservar($hacia, $x->guia, (float) $x->peso_kg, $x->volumen_m3 !== null ? (float) $x->volumen_m3 : null, $estabaConfirmada ? 'CONFIRMADA' : 'RESERVADA', $agente);
            }

            return ['awb' => AceptacionAerea::awb($x->guia), 'desde' => VuelosAereos::resumen($v), 'hacia' => $hacia ? VuelosAereos::resumen($hacia) : null];
        });
    }

    private function fila(Guia $g): array
    {
        $tipo = DB::table('tipo_carga')->where('codigo', $g->tipo_carga)->first(['descripcion', 'restringida']);

        return [
            'guia_id' => $g->id, 'awb' => AceptacionAerea::awb($g), 'expedidor' => $g->cliente?->nombre, 'naturaleza' => $g->descripcion,
            'tipo_carga' => $g->tipo_carga, 'tipo_carga_descripcion' => $tipo?->descripcion,
            'prioridad' => $tipo?->restringida ? 'ALTA' : 'NORMAL', 'piezas' => (int) $g->total_piezas,
            'horas_en_espera' => (int) floor((strtotime(now()->format('Y-m-d H:i:s')) - strtotime(substr((string) $g->getRawOriginal('created_at'), 0, 19))) / 3600),
            /** Sin inspección aprobada ni expedidor conocido: candado, no se confirma. */
            'candado' => ! AceptacionAerea::habilitada($g),
            /** Sacas de un courier de la plataforma (interlínea): courier, despacho y cantidad de sacas. */
            'interlinea' => Interlinea::deGuia($g->id),
        ];
    }

    private function bloquear(Vuelo $v): Vuelo
    {
        $v = Vuelo::lockForUpdate()->findOrFail($v->id);
        if ($v->estado !== 'PROGRAMADO') {
            throw ValidationException::withMessages(['vuelo' => "El vuelo {$v->numero_vuelo} está {$v->estado}: no admite cambios de carga."]);
        }

        return $v;
    }

    private function validarRuta(Vuelo $v, Guia $g): void
    {
        if ((int) $g->sucursal_origen_id !== (int) $v->origen_id || (int) $g->sucursal_destino_id !== (int) $v->destino_id) {
            throw ValidationException::withMessages(['guia_ids' => AceptacionAerea::awb($g)." no es de la ruta del vuelo {$v->numero_vuelo}."]);
        }
        if (in_array($g->estado, ['ANU', 'ENT'], true)) {
            throw ValidationException::withMessages(['guia_ids' => AceptacionAerea::awb($g).' está anulada o entregada.']);
        }
    }

    private function candado(Collection $guias): void
    {
        $bloqueadas = $guias->reject(fn (Guia $g) => AceptacionAerea::habilitada($g))->map(fn (Guia $g) => AceptacionAerea::awb($g));
        if ($bloqueadas->isNotEmpty()) {
            throw ValidationException::withMessages(['guia_ids' => 'Sin inspección de seguridad aprobada: '.$bloqueadas->implode(', ').'.']);
        }
    }

    private function capacidad(Vuelo $v, float $kg, float $m3): void
    {
        $r = VuelosAereos::resumen($v);
        $sobra = round($kg - $r['disponible_kg'], 2);
        if ($sobra > 0) {
            throw ValidationException::withMessages(['capacidad' => "Supera la capacidad del vuelo {$v->numero_vuelo} por {$sobra} kg (quedan {$r['disponible_kg']} kg)."]);
        }
        if ($r['capacidad_m3'] && $m3 > 0 && $r['capacidad_m3'] < $r['ocupado_m3'] + $m3) {
            throw ValidationException::withMessages(['capacidad' => "Supera el volumen del vuelo {$v->numero_vuelo} (quedan ".round($r['capacidad_m3'] - $r['ocupado_m3'], 3).' m³).']);
        }
    }

    private function reservar(Vuelo $v, Guia $g, float $kg, ?float $m3, string $estado, User $agente): VueloReserva
    {
        // Una AWB que ya estuvo en este vuelo (desembarcada o cancelada) reusa su fila.
        $x = VueloReserva::firstOrNew(['vuelo_id' => $v->id, 'guia_id' => $g->id]);
        $x->fill(['piezas' => $g->total_piezas, 'peso_kg' => $kg, 'volumen_m3' => $m3, 'estado' => $estado]);
        $x->forceFill(['asignada_por' => $agente->id, 'confirmada_en' => $estado === 'CONFIRMADA' ? now()->format('Y-m-d H:i:s') : null,
            'motivo_descarga' => null, 'descargada_en' => null, 'descargada_por' => null, 'movida_a_vuelo_id' => null])->save();

        return $x;
    }
}
