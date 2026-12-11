<?php

namespace App\Support\Mensajero;

use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Models\Guia;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use App\Support\ParametrosEmpresa;
use App\Support\Rutas\OptimizadorRutas;
use App\Support\Rutas\PlanificadorRutas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageMESSENGER · MSG-03 Tablero del día, MSG-06 Rutero y MSG-07 Detalle de parada.
 *
 * Las tareas del mensajero hoy: las ENTREGA de su ruta publicada del día y sus RECOJO (activos o
 * atendidos hoy). Cada tarjeta trae orden, nombre y zona, dirección corta, ventana, ETA, chips
 * (COLLECT y COD con monto, VALIOSO, CAMBIO DEL DESTINATARIO), piezas y estado. Avisos: el
 * destinatario cambió la fecha o pidió retirar en sucursal ("retira la guía de tu ruta") o cambió la
 * dirección (nuevo punto); "Entendido" lo aplica a la tarea. Horas de La Paz.
 */
class TareasMensajero
{
    public const ZONA = 'America/La_Paz';

    public const ACTIVA = ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO'];

    public function __construct(private OptimizadorRutas $optimizador, private PlanificadorRutas $plan) {}

    public static function hoy(): string
    {
        return now()->setTimezone(self::ZONA)->toDateString();
    }

    /** Ruta publicada de hoy del mensajero (la última, si hubiera varias). */
    public function rutaDeHoy(User $u): ?Ruta
    {
        return Ruta::where('user_id', $u->id)->whereDate('fecha', self::hoy())->whereNotNull('publicada_en')->where('estado', '<>', 'CERRADA')->latest('id')->first();
    }

    /** @return Collection<int, Tarea> */
    public function tareas(User $u): Collection
    {
        // Rango de hoy (La Paz) en la hora de pared con la que escribe la app.
        $local = now()->setTimezone(self::ZONA);
        [$desde, $hasta] = [$local->copy()->startOfDay()->utc()->format('Y-m-d H:i:s'), $local->copy()->endOfDay()->utc()->format('Y-m-d H:i:s')];
        $ruta = $this->rutaDeHoy($u);
        $entregas = $ruta ? Tarea::where('ruta_id', $ruta->id)->where('tipo', 'ENTREGA')->where('estado', '<>', 'CANCELADA')->get() : collect();
        $recojos = Tarea::where('user_id', $u->id)->where('tipo', 'RECOJO')
            ->where(fn ($q) => $q->whereIn('estado', self::ACTIVA)
                ->orWhereBetween(DB::raw('coalesce(cerrada_en, atendida_en)'), [$desde, $hasta]))
            ->get();

        return $entregas->merge($recojos)->sortBy(fn (Tarea $t) => [$t->tipo === 'ENTREGA' ? 0 : 1, $t->orden ?? 999, $t->id])->values();
    }

    public function resumen(Collection $tareas): array
    {
        $hechas = $tareas->whereIn('estado', ['COMPLETADA', 'FALLIDA'])->count();

        return [
            'entregas' => $tareas->where('tipo', 'ENTREGA')->count(), 'recojos' => $tareas->where('tipo', 'RECOJO')->count(),
            'completadas' => $tareas->where('estado', 'COMPLETADA')->count(), 'fallidas' => $tareas->where('estado', 'FALLIDA')->count(),
            'progreso_pct' => $tareas->count() ? (int) round(100 * $hechas / $tareas->count()) : 0,
        ];
    }

    /** Tarjeta de una tarea (MSG-03 y MSG-06). */
    public function tarjeta(Tarea $t): array
    {
        $g = $t->guia;
        $s = $t->solicitud;
        $hora = fn ($raw) => $raw ? substr((string) $raw, 11, 5) : null;
        $p = DB::selectOne('select ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng from tarea where id = ?', [$t->id]);
        $ventana = $t->getRawOriginal('ventana_desde') ? $hora($t->getRawOriginal('ventana_desde')).'–'.$hora($t->getRawOriginal('ventana_hasta')) : null;
        $direccion = $s ? DB::table('direccion')->where('id', $s->direccion_id)->first(['calle', 'numero', 'zona_barrio']) : null;

        return [
            'tarea_id' => $t->id, 'tipo' => $t->tipo, 'orden' => $t->orden, 'estado' => $t->estado,
            'nombre' => $g ? ($g->destinatario['nombre'] ?? null) : $s?->cliente?->nombre,
            'zona' => $g?->zona_entrega_id ? DB::table('zona_reparto')->where('id', $g->zona_entrega_id)->value('nombre') : $direccion?->zona_barrio,
            'direccion' => $g ? ($g->destinatario['direccion'] ?? null) : ($direccion ? trim($direccion->calle.' '.$direccion->numero) : null),
            'lat' => $p?->lat !== null ? (float) $p->lat : null, 'lng' => $p?->lng !== null ? (float) $p->lng : null,
            'ventana' => $ventana, 'eta' => $hora($t->getRawOriginal('eta')),
            /** Llegaría después de que cierre su ventana (ámbar en el rutero). */
            'en_riesgo' => $this->enRiesgo($t),
            'chips' => $g ? $this->chips($g) : ($s?->guia_asistida ? [['tipo' => 'GUIA_ASISTIDA', 'monto' => null]] : []),
            'piezas' => $g ? (int) $g->total_piezas : (int) ($s?->guias()->sum('total_piezas') ?: $s?->piezas_estimadas),
            'guia' => $g?->numero,
        ];
    }

    /** MSG-07: todo lo de la parada. */
    public function detalle(Tarea $t): array
    {
        $base = $this->tarjeta($t);
        if ($t->tipo === 'RECOJO') {
            $s = $t->solicitud;
            $d = DB::table('direccion')->where('id', $s->direccion_id)->first();

            return $base + [
                'cliente' => ['id' => $s->cliente?->id, 'nombre' => $s->cliente?->nombre, 'celular' => $s->cliente?->celular],
                'direccion_completa' => $d ? ['texto' => trim($d->calle.' '.$d->numero.' '.($d->piso_depto ?? '')), 'zona' => $d->zona_barrio, 'referencia' => $d->referencia,
                    'contacto' => $d->contacto_sitio, 'celular' => $d->celular_sitio, 'audio_url' => $d->audio_url, 'foto_url' => $d->foto_url] : null,
                'observaciones' => $s->observaciones,
                /** Pre-guías del recojo con sus piezas (MSG-12). */
                'guias' => $s->guias()->with('piezas:id,guia_id,codigo,nro_pieza,peso_kg,estado')->get()->map(fn (Guia $g) => [
                    'id' => $g->id, 'numero' => $g->numero, 'destinatario' => $g->destinatario['nombre'] ?? null, 'modalidad_pago' => $g->modalidad_pago,
                    /** Asegurada: al completar pide 2 fotos y el precinto. */
                    'asegurado' => (bool) $g->asegurado, 'importe_total' => (float) $g->importe_total,
                    /** Lo que se cobra en el recojo (envío al contado sin pagar). */
                    'por_cobrar' => app(RecojosMensajero::class)->porCobrar($g),
                    'piezas' => $g->piezas->map(fn ($p) => ['id' => $p->id, 'codigo' => $p->codigo, 'nro' => $p->nro_pieza, 'peso_kg' => $p->peso_kg !== null ? (float) $p->peso_kg : null, 'estado' => $p->estado])->values(),
                ])->values(),
            ];
        }
        $g = $t->guia;
        $d = $g->direccion_entrega_id ? DB::table('direccion')->where('id', $g->direccion_entrega_id)->first() : null;
        $cambio = fn (string $tipo) => DB::table('solicitud_cambio_entrega')->where('guia_id', $g->id)->where('tipo', $tipo)->where('estado', 'APLICADA')->latest('solicitado_en')->first();
        $autorizado = $cambio('AUTORIZADO');
        $instruccion = $cambio('INSTRUCCION');

        return $base + [
            'destinatario' => ['nombre' => $g->destinatario['nombre'] ?? null, 'celular' => $g->destinatario['telefono'] ?? null, 'documento' => $g->destinatario['documento'] ?? null],
            'direccion_completa' => [
                'texto' => $d ? trim($d->calle.' '.$d->numero.' '.($d->piso_depto ?? '')) : ($g->destinatario['direccion'] ?? null),
                'zona' => $d?->zona_barrio, 'referencia' => $d?->referencia, 'audio_url' => $d?->audio_url, 'foto_url' => $d?->foto_url,
                'horario_recepcion' => $d?->horario_recepcion ? json_decode($d->horario_recepcion, true) : null,
            ],
            'instrucciones' => $instruccion?->instrucciones, 'instrucciones_audio_url' => $instruccion?->audio_url,
            /** Persona autorizada por el destinatario (no aplica a envíos asegurados). */
            'autorizado' => $autorizado ? ['nombre' => $autorizado->autorizado_nombre, 'documento' => $autorizado->autorizado_doc, 'relacion' => $autorizado->autorizado_relacion] : null,
            'asegurado' => (bool) $g->asegurado,
            'piezas_detalle' => $g->piezas()->orderBy('nro_pieza')->get(['id', 'codigo', 'nro_pieza', 'estado', 'peso_kg'])->map(fn ($p) => [
                'id' => $p->id, 'codigo' => $p->codigo, 'nro' => $p->nro_pieza, 'estado' => $p->estado, 'peso_kg' => $p->peso_kg !== null ? (float) $p->peso_kg : null,
            ])->values(),
            'cobros' => $this->porCobrar($g),
            /** Radio del POD: más lejos del punto, la entrega pide `motivo_distancia` (la app lo pregunta antes, sin señal). */
            'radio_pod_m' => (int) ParametrosEmpresa::valor('operacion', 'radio_pod_metros'),
        ];
    }

    /** Montos a cobrar en la entrega: el envío por cobrar (COLLECT) y el valor contra entrega (COD), menos lo ya pagado. */
    public function porCobrar(Guia $g): array
    {
        $pagado = fn (string $concepto) => (float) DB::table('pago')->where('guia_id', $g->id)->where('concepto', $concepto)->where('estado', 'CONFIRMADO')->sum('importe');
        $items = [];
        if (in_array($g->modalidad_pago, ['PREPAGO', 'COD'], true) && ($m = EntregarEnVentanillaAction::diferenciaPrepago($g)) > 0) {
            $items[] = ['concepto' => 'FLETE', 'nombre' => 'Diferencia del envío', 'importe' => $m];
        }
        if ($g->modalidad_pago === 'COLLECT' && ($m = round((float) $g->importe_total - $pagado('FLETE'), 2)) > 0) {
            $items[] = ['concepto' => 'FLETE', 'nombre' => 'Envío por cobrar', 'importe' => $m];
        }
        if ($g->modalidad_pago === 'COD' && ($m = round((float) $g->monto_cod - $pagado('COD'), 2)) > 0) {
            $items[] = ['concepto' => 'COD', 'nombre' => 'Valor de la mercadería contra entrega', 'importe' => $m];
        }

        return $items;
    }

    /**
     * Avisos en línea: cambios del destinatario aplicados a guías de su ruta que todavía no se llevaron a
     * la tarea.
     */
    public function avisos(Collection $tareas): array
    {
        $avisos = [];
        foreach ($tareas->where('tipo', 'ENTREGA')->whereIn('estado', self::ACTIVA) as $t) {
            $c = DB::table('solicitud_cambio_entrega')->where('guia_id', $t->guia_id)->where('estado', 'APLICADA')
                ->whereIn('tipo', ['FECHA', 'RETIRO_SUCURSAL', 'DIRECCION'])->latest('solicitado_en')->first();
            if (! $c) {
                continue;
            }
            $numero = $t->guia->numero;
            $texto = match (true) {
                $c->tipo === 'FECHA' && $c->nueva_fecha > self::hoy() => "El destinatario cambió la fecha: retira la guía {$numero} de tu ruta",
                $c->tipo === 'RETIRO_SUCURSAL' => "El destinatario la retira en sucursal: retira la guía {$numero} de tu ruta",
                $c->tipo === 'DIRECCION' && $this->puntoCambio($t) => "El destinatario cambió la dirección de la guía {$numero}: revisá la nueva ubicación",
                default => null,
            };
            if ($texto) {
                $avisos[] = ['tarea_id' => $t->id, 'tipo' => $c->tipo, 'guia' => $numero, 'texto' => $texto];
            }
        }

        return $avisos;
    }

    /** "Entendido": fecha o retiro en sucursal → la tarea sale de la ruta; dirección → la parada toma el nuevo punto. */
    public function entendido(Tarea $t): void
    {
        $aviso = collect($this->avisos(collect([$t])))->first();
        if (! $aviso) {
            throw ValidationException::withMessages(['tarea' => 'No hay ningún aviso pendiente para esta parada.']);
        }
        if ($aviso['tipo'] === 'DIRECCION') {
            $d = DB::selectOne('select d.punto from guia g join direccion d on d.id = g.direccion_entrega_id where g.id = ?', [$t->guia_id]);
            $t->update(['punto' => $d->punto]);

            return;
        }
        $t->update(['estado' => 'CANCELADA', 'observaciones' => 'CAMBIO_'.$aviso['tipo'], 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
    }

    /** Reordenar a mano (con motivo): las pendientes en el orden dado; se recalculan las ETA desde donde está. */
    public function reordenar(Ruta $ruta, User $u, array $tareaIds, string $motivo): void
    {
        $pendientes = Tarea::where('ruta_id', $ruta->id)->whereIn('estado', self::ACTIVA)->pluck('id')->all();
        sort($pendientes);
        $pedidas = $tareaIds;
        sort($pedidas);
        if ($pendientes !== $pedidas) {
            throw ValidationException::withMessages(['tarea_ids' => 'Mandá todas las paradas pendientes de tu ruta, en el orden nuevo.']);
        }
        $this->guardarOrden($ruta, $u, $tareaIds, false);
        $ruta->update(['reordenada_motivo' => $motivo, 'reordenada_en' => now()->format('Y-m-d H:i:s')]);
    }

    /** "Recalcular ruta": optimiza las pendientes desde su posición actual (o la sucursal) y la hora actual. */
    public function recalcular(Ruta $ruta, User $u): void
    {
        $ids = Tarea::where('ruta_id', $ruta->id)->whereIn('estado', self::ACTIVA)->orderBy('orden')->pluck('id')->all();
        $this->guardarOrden($ruta, $u, $ids, true);
    }

    private function guardarOrden(Ruta $ruta, User $u, array $ids, bool $optimizar): void
    {
        $hechas = Tarea::where('ruta_id', $ruta->id)->whereNotIn('estado', self::ACTIVA)->where('estado', '<>', 'CANCELADA')->count();
        $tareas = Tarea::whereIn('id', $ids)->selectRaw('tarea.*, ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng')->get()->keyBy('id');
        $paradas = array_map(function ($id) use ($tareas) {
            $t = $tareas[$id];
            $v = fn ($c) => $t->getRawOriginal($c) ? Carbon::parse(substr((string) $t->getRawOriginal($c), 0, 19), self::ZONA) : null;

            return ['id' => $id, 'lat' => (float) $t->lat, 'lng' => (float) $t->lng, 'desde' => $v('ventana_desde'), 'hasta' => $v('ventana_hasta')];
        }, $ids);
        $pos = DB::selectOne('select ST_Y(ultima_posicion::geometry) as lat, ST_X(ultima_posicion::geometry) as lng from users where id = ?', [$u->id]);
        $inicio = $pos?->lat !== null ? ['lat' => (float) $pos->lat, 'lng' => (float) $pos->lng] : ['lat' => $paradas[0]['lat'] ?? 0.0, 'lng' => $paradas[0]['lng'] ?? 0.0];
        $salida = now()->setTimezone(self::ZONA);
        $r = $optimizar ? $this->optimizador->optimizar($inicio, $paradas, $salida, $this->plan->opciones())
            : $this->optimizador->horario($inicio, $paradas, $salida, $this->plan->opciones());
        DB::transaction(function () use ($r, $hechas) {
            foreach ($r['orden'] as $i => $id) {
                Tarea::whereKey($id)->update(['orden' => $hechas + $i + 1, 'eta' => $r['eta'][$id]->format('Y-m-d H:i:s'),
                    'observaciones' => in_array($id, $r['fuera_ventana'], true) ? 'FUERA_VENTANA' : null]);
            }
        });
    }

    private function chips(Guia $g): array
    {
        $chips = [];
        foreach ($this->porCobrar($g) as $c) {
            $chips[] = ['tipo' => $c['concepto'] === 'COD' ? 'COD' : 'COLLECT', 'monto' => $c['importe']];
        }
        if ($g->asegurado) {
            $chips[] = ['tipo' => 'VALIOSO', 'monto' => null];
        }
        if (DB::table('solicitud_cambio_entrega')->where('guia_id', $g->id)->where('estado', 'APLICADA')->exists()) {
            $chips[] = ['tipo' => 'CAMBIO_DESTINATARIO', 'monto' => null];
        }

        return $chips;
    }

    private function enRiesgo(Tarea $t): bool
    {
        $hasta = $t->getRawOriginal('ventana_hasta');
        if (! $hasta || ! in_array($t->estado, self::ACTIVA, true)) {
            return false;
        }
        $limite = Carbon::parse(substr((string) $hasta, 0, 19), self::ZONA);
        $eta = $t->getRawOriginal('eta') ? Carbon::parse(substr((string) $t->getRawOriginal('eta'), 0, 19), self::ZONA) : null;
        $ahora = now()->setTimezone(self::ZONA);

        return ($eta && $eta->gt($limite)) || $ahora->gt($limite);
    }

    private function puntoCambio(Tarea $t): bool
    {
        $r = DB::selectOne('select ST_Distance(t.punto, d.punto) as m from tarea t join guia g on g.id = t.guia_id join direccion d on d.id = g.direccion_entrega_id where t.id = ?', [$t->id]);

        return $r !== null && (float) $r->m > 20;
    }
}
