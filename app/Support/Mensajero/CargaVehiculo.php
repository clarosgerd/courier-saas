<?php

namespace App\Support\Mensajero;

use App\Models\Excepcion;
use App\Models\Lectura;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Log\AlmacenLog;
use App\Support\Log\Minidespachos;
use App\Support\Log\ModoSimplificado;
use App\Support\Notificaciones\AvisoDosParadas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-05 Recepción de correspondencia (el minidespacho de reparto).
 *
 * Temprano, el mensajero recibe el minidespacho que la oficina armó para su ruta (LOG-18); si no se
 * armó, lleva lo de las paradas pendientes de la ruta. Resumen: número, zona, paradas, piezas por
 * tipo de envío y monto a cobrar. Cómo recibir:
 * - Teórica: "Recibir todo" (carga sin leer).
 * - Física: lectura continua, "12 de 15", OK / "No es de tu minidespacho" / "Ya leída".
 * - Aleatoria: se leen solo las de la muestra; si falta alguna, pasa a física.
 * "Salir a ruta": en física, lo no leído pide motivo (No la encontré, Dañada, La dejo para mañana) y
 * el minidespacho queda "Con diferencias" en LOG-18; lo recibido pasa a RUT, la ruta a EN_CURSO y las
 * paradas que se quedan sin piezas salen de la ruta.
 */
class CargaVehiculo
{
    public const MOTIVOS = ['NO_ENCONTRADA' => 'No la encontré', 'DANADA' => 'Dañada', 'MANANA' => 'La dejo para mañana'];

    public const MUESTRA_PCT = 20;

    public function __construct(private AlmacenLog $almacen, private Minidespachos $md) {}

    /** El minidespacho de reparto de la ruta de hoy; si la oficina no lo terminó, con todo lo de la ruta. */
    public function minidespacho(Ruta $ruta, User $u): object
    {
        $jornada = DB::table('jornada')->where('user_id', $u->id)->where('estado', 'ABIERTA')->latest('id')->value('id');
        if (! $jornada) {
            throw ValidationException::withMessages(['jornada' => 'Iniciá la jornada antes de cargar el vehículo.']);
        }
        $m = $this->md->deRuta($ruta);
        if ($m->estado === 'EN_PREPARACION' && ! $m->modo_recepcion) {
            $ya = DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->pluck('pieza_id')->all();
            $faltan = $this->md->esperadasRuta($ruta->id)->reject(fn ($p) => in_array($p->id, $ya, true));
            DB::table('minidespacho_item')->insert($faltan->map(fn ($p) => ['minidespacho_id' => $m->id, 'pieza_id' => $p->id])->values()->all());
        }
        if (! $m->jornada_id) {
            DB::table('minidespacho')->where('id', $m->id)->update(['jornada_id' => $jornada]);
        }

        return $this->md->obtener($m->id);
    }

    public function estado(object $m): array
    {
        $items = DB::table('minidespacho_item as i')->join('pieza', 'pieza.id', '=', 'i.pieza_id')->join('guia', 'guia.id', '=', 'pieza.guia_id')
            ->where('i.minidespacho_id', $m->id)->orderBy('pieza.codigo')
            ->get(['i.*', 'pieza.codigo', 'pieza.tipo_envio', 'guia.id as guia_id', 'guia.numero', 'guia.destinatario', 'guia.modalidad_pago', 'guia.importe_total', 'guia.monto_cod']);
        $orden = Tarea::where('ruta_id', $m->ruta_id)->where('tipo', 'ENTREGA')->pluck('orden', 'guia_id');
        $leidas = $items->whereNotNull('leido_en')->count();
        $guias = $items->unique('guia_id');
        $pagado = DB::table('pago')->whereIn('guia_id', $guias->pluck('guia_id'))->where('estado', 'CONFIRMADO')->groupBy('guia_id', 'concepto')
            ->selectRaw("guia_id || ':' || concepto as k, sum(importe) as t")->pluck('t', 'k');
        $cobrar = $guias->sum(fn ($g) => ($g->modalidad_pago === 'COLLECT' ? max(0, (float) $g->importe_total - (float) ($pagado[$g->guia_id.':FLETE'] ?? 0)) : 0)
            + ($g->modalidad_pago === 'COD' && ! isset($pagado[$g->guia_id.':COD']) ? (float) $g->monto_cod : 0));
        $recibido = in_array($m->estado, ['RECIBIDO', 'CON_DIFERENCIAS'], true);

        return [
            'minidespacho_id' => $m->id, 'numero' => Minidespachos::codigo($m), 'estado' => $m->estado, 'modo' => $m->modo_recepcion,
            'zona' => $m->zona_id ? DB::table('zona_reparto')->where('id', $m->zona_id)->value('nombre') : null,
            'paradas' => $guias->count(), 'esperadas' => $items->count(), 'cargadas' => $recibido && $m->modo_recepcion !== 'FISICA' ? $items->whereIn('estado', ['RECIBIDO', 'RECIBIDO_TEORICO'])->count() : $leidas,
            'texto' => ($recibido && $m->modo_recepcion !== 'FISICA' ? $items->whereIn('estado', ['RECIBIDO', 'RECIBIDO_TEORICO'])->count() : $leidas).' de '.$items->count().' piezas cargadas',
            /** Piezas por tipo de envío (sobres, cajas aéreas, cajas terrestres). */
            'por_tipo' => $items->groupBy(fn ($i) => $i->tipo_envio ?? 'SIN_TIPO')->map->count(),
            'monto_a_cobrar' => round($cobrar, 2),
            /** Aleatoria: las piezas de la muestra que hay que leer. */
            'muestra' => $items->where('en_muestra', true)->map(fn ($i) => ['codigo' => $i->codigo, 'leida' => $i->leido_en !== null])->values(),
            /** Pendientes de leer, agrupadas por parada (orden de la ruta). */
            'pendientes' => $items->whereNull('leido_en')->where('estado', 'INCLUIDO')->groupBy('guia_id')->map(fn ($g, $guiaId) => [
                'orden' => $orden[$guiaId] ?? null, 'guia' => $g->first()->numero, 'destinatario' => json_decode($g->first()->destinatario, true)['nombre'] ?? null,
                'piezas' => $g->map(fn ($p) => ['id' => $p->pieza_id, 'codigo' => $p->codigo])->values()->all(),
            ])->sortBy('orden')->values()->all(),
            /** Conteo de bultos ("Recibo N bultos"): obligatorio antes de recibir sin leer en una sucursal simplificada. */
            'bultos' => app(ModoSimplificado::class)->bultosMinidespacho($m),
            'puede_salir' => ! $m->salio_en,
            'salio_en' => Calendario::localONull($m->salio_en),
        ];
    }

    /** Teórica: "Recibir todo". */
    public function recibirTodo(object $m, User $u): void
    {
        $this->exigirSinRecibir($m);
        app(ModoSimplificado::class)->exigirAntesDeRecibir($m, false);
        DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('estado', 'INCLUIDO')->update(['estado' => 'RECIBIDO_TEORICO']);
        DB::table('minidespacho')->where('id', $m->id)->update(['estado' => 'RECIBIDO', 'modo_recepcion' => 'TEORICA', 'recibido_por' => $u->id, 'recibido_en' => now()->format('Y-m-d H:i:s')]);
    }

    /** Aleatoria: elige al azar las piezas que hay que leer ("Lee 3 de 15"). */
    public function muestra(object $m, int $pct): int
    {
        $this->exigirSinRecibir($m);
        app(ModoSimplificado::class)->exigirAntesDeRecibir($m, false);
        $total = DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->count();
        $n = max(1, (int) ceil($total * $pct / 100));
        DB::transaction(function () use ($m, $n, $pct) {
            DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->update(['en_muestra' => false]);
            DB::table('minidespacho_item')->where('minidespacho_id', $m->id)
                ->whereIn('pieza_id', DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->inRandomOrder()->limit($n)->select('pieza_id'))->update(['en_muestra' => true]);
            DB::table('minidespacho')->where('id', $m->id)->update(['modo_recepcion' => 'ALEATORIA', 'muestra_pct' => $pct]);
        });

        return $n;
    }

    /** @return array{resultado: string, mensaje: string} */
    public function leer(object $m, User $u, string $codigo): array
    {
        $this->exigirSinRecibir($m);
        $codigo = trim($codigo);
        $pieza = Pieza::leida($codigo)->first();
        $item = $pieza ? DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $pieza->id)->first() : null;
        $resultado = match (true) {
            ! $pieza => 'DESCONOCIDA',
            ! $item => 'AJENA',
            $item->leido_en !== null => 'DUPLICADA',
            default => 'OK',
        };
        DB::transaction(function () use ($m, $u, $pieza, $codigo, $resultado) {
            Lectura::create(['tipo' => 'CARGA_VEHICULO', 'pieza_id' => $pieza?->id, 'ruta_id' => $m->ruta_id, 'minidespacho_id' => $m->id, 'user_id' => $u->id,
                'codigo_leido' => mb_substr($codigo, 0, 40), 'resultado' => $resultado, 'leido_en' => now()->format('Y-m-d H:i:s'), 'sucursal_id' => $m->sucursal_id]);
            if ($resultado === 'OK') {
                DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $pieza->id)->update(['leido_en' => now()->format('Y-m-d H:i:s')]);
                if (! $m->modo_recepcion) {
                    DB::table('minidespacho')->where('id', $m->id)->update(['modo_recepcion' => 'FISICA']);
                }
            }
        });

        return ['resultado' => $resultado, 'mensaje' => match ($resultado) {
            'OK' => 'OK', 'AJENA' => 'No es de tu minidespacho', 'DUPLICADA' => 'Ya leída', default => 'Código desconocido',
        }];
    }

    /**
     * "Salir a ruta". `$faltantes`: [pieza_id => motivo] de lo no leído en una recepción física.
     */
    public function salir(Ruta $ruta, object $m, User $u, array $faltantes): void
    {
        if ($m->salio_en) {
            throw ValidationException::withMessages(['minidespacho' => 'Ya saliste a ruta.']);
        }
        $this->cerrarRecepcion($m, $u, $faltantes);
        $m = $this->md->obtener($m->id);
        $cargadas = $this->md->piezas($m, ['RECIBIDO', 'RECIBIDO_TEORICO']);
        $faltan = DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('estado', 'FALTANTE')->get(['pieza_id', 'motivo']);

        DB::transaction(function () use ($ruta, $m, $u, $cargadas, $faltan) {
            foreach ($cargadas as $p) {
                $this->almacen->evento($p, 'RUT', $ruta->sucursal_id ?? $m->sucursal_id, $u, 'Cargada en el vehículo: en ruta de entrega');
            }
            foreach ($faltan as $f) {
                if ($f->motivo === 'MANANA') {
                    continue;
                }
                $p = Pieza::find($f->pieza_id);
                Excepcion::create([
                    'tipo' => $f->motivo === 'DANADA' ? 'DANO' : 'SIN_LECTURA', 'severidad' => 'ALTA', 'guia_id' => $p->guia_id, 'pieza_id' => $p->id,
                    'sucursal_id' => $m->sucursal_id, 'estado' => 'ABIERTA', 'detectada_en' => now(),
                    'detalle' => "Pieza {$p->codigo}: ".mb_strtolower(self::MOTIVOS[$f->motivo] ?? $f->motivo).' al recibir el minidespacho '.Minidespachos::codigo($m)." ({$u->name}).",
                ]);
            }
            // Paradas que se quedan sin ninguna pieza cargada: salen de la ruta (mañana se vuelven a planificar).
            $conCarga = $cargadas->pluck('guia_id')->unique();
            foreach (Tarea::where('ruta_id', $ruta->id)->where('tipo', 'ENTREGA')->whereIn('estado', ['PENDIENTE', 'ASIGNADA'])->whereNotIn('guia_id', $conCarga)->get() as $t) {
                $motivos = $faltan->whereIn('pieza_id', Pieza::where('guia_id', $t->guia_id)->pluck('id'));
                $t->update(['estado' => 'CANCELADA', 'observaciones' => $motivos->contains('motivo', 'MANANA') ? 'POSPUESTA' : 'NO_CARGADA', 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
            }
            Tarea::where('ruta_id', $ruta->id)->whereIn('estado', ['PENDIENTE', 'ASIGNADA'])->update(['estado' => 'EN_CAMINO']);
            $ruta->update(['estado' => 'EN_CURSO']);
            DB::table('minidespacho')->where('id', $m->id)->update(['salio_en' => now()->format('Y-m-d H:i:s')]);
        });
        // ADM-15: aviso "A 2 paradas" a quien queda tercero en la ruta.
        app(AvisoDosParadas::class)->evaluar($ruta->id);
    }

    /** Cierra la recepción si todavía no se cerró (física o aleatoria). */
    private function cerrarRecepcion(object $m, User $u, array $faltantes): void
    {
        if (in_array($m->estado, ['RECIBIDO', 'CON_DIFERENCIAS'], true)) {
            return;
        }
        if ($m->modo_recepcion === 'ALEATORIA') {
            $falta = DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('en_muestra', true)->whereNull('leido_en')->exists();
            if (! $falta) {
                DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->whereNotNull('leido_en')->update(['estado' => 'RECIBIDO']);
                DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('estado', 'INCLUIDO')->update(['estado' => 'RECIBIDO_TEORICO']);
                DB::table('minidespacho')->where('id', $m->id)->update(['estado' => 'RECIBIDO', 'recibido_por' => $u->id, 'recibido_en' => now()->format('Y-m-d H:i:s')]);

                return;
            }
            DB::table('minidespacho')->where('id', $m->id)->update(['modo_recepcion' => 'FISICA']);
            abort(response()->json(['message' => 'Falta una pieza de la muestra: debes recibir en forma física.', 'codigo' => 'PASAR_A_FISICA',
                'errors' => ['muestra' => ['Falta una pieza de la muestra: debes recibir en forma física.']]], 422));
        }
        $sinLeer = $this->md->piezas($m, ['INCLUIDO'])->filter(fn ($p) => ! DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $p->id)->value('leido_en'));
        if ($sinMotivo = $sinLeer->reject(fn ($p) => isset($faltantes[$p->id]))->pluck('codigo')->all()) {
            throw ValidationException::withMessages(['faltantes' => 'Indicá el motivo de las piezas que no cargaste: '.implode(', ', $sinMotivo).'.']);
        }
        DB::transaction(function () use ($m, $u, $sinLeer, $faltantes) {
            DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->whereNotNull('leido_en')->update(['estado' => 'RECIBIDO']);
            foreach ($sinLeer as $p) {
                DB::table('minidespacho_item')->where('minidespacho_id', $m->id)->where('pieza_id', $p->id)->update(['estado' => 'FALTANTE', 'motivo' => $faltantes[$p->id]]);
            }
            DB::table('minidespacho')->where('id', $m->id)->update(['estado' => $sinLeer->isEmpty() ? 'RECIBIDO' : 'CON_DIFERENCIAS', 'modo_recepcion' => 'FISICA',
                'recibido_por' => $u->id, 'recibido_en' => now()->format('Y-m-d H:i:s')]);
        });
    }

    private function exigirSinRecibir(object $m): void
    {
        if ($m->recibido_en || $m->salio_en) {
            throw ValidationException::withMessages(['minidespacho' => 'Ya recibiste este minidespacho.']);
        }
    }

    /** Compatibilidad: piezas esperadas de la ruta (las del minidespacho). */
    public function esperadas(Ruta $ruta): Collection
    {
        return $this->md->esperadasRuta($ruta->id);
    }
}
