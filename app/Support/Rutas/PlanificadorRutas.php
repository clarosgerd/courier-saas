<?php

namespace App\Support\Rutas;

use App\Models\Notificacion;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Notificaciones\NotificadorGuia;
use App\Support\ParametrosEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-04 Planificación de rutas de entrega.
 *
 * 1. Disponibles para reparto en la fecha: guías con destino en la sucursal, ya en ella (ARR / ALD,
 *    o ALO si es local, o NEN para un nuevo intento), sin retiro en sucursal, sin una tarea de
 *    entrega vigente; excluye las que el destinatario pasó a otra fecha y las pospuestas. Agrupadas
 *    por zona con cantidad, peso y volumen.
 * 2. Mensajeros de la sucursal con su vehículo (capacidad kg y m³), zonas habituales y ocupación.
 * 3. Optimizar: por cada mensajero, sus zonas → una ruta borrador (PLANIFICADA, sin publicar) con
 *    tareas ENTREGA en orden, ETA y ventana (la pedida por el remitente o el horario de recepción
 *    habitual de la dirección). Lo que no entra en el vehículo o no tiene ubicación queda sin asignar.
 *
 * Después: mover paradas entre rutas, posponer al día siguiente, bloquear una ruta (no se toca al
 * volver a optimizar) y publicar (las tareas pasan a ASIGNADA y sale el WhatsApp "Día de entrega"
 * con la ventana estimada de 2 h). Horas de La Paz.
 */
class PlanificadorRutas
{
    public const ZONA = 'America/La_Paz';

    public const TAREA_VIGENTE = ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO'];

    /** Ancho de la ventana que se le avisa al destinatario. */
    private const VENTANA_AVISO_MIN = 120;

    public function __construct(private OptimizadorRutas $optimizador, private NotificadorGuia $notificador) {}

    public function opciones(): array
    {
        return [
            'velocidad_kmh' => (float) ParametrosEmpresa::valor('operacion', 'velocidad_reparto_kmh'),
            'minutos_por_parada' => (int) ParametrosEmpresa::valor('operacion', 'minutos_por_parada'),
        ];
    }

    public function salida(string $fecha): Carbon
    {
        return Carbon::parse($fecha.' '.ParametrosEmpresa::valor('operacion', 'hora_inicio_reparto'), self::ZONA);
    }

    /**
     * Paradas disponibles (una por guía) con su punto, zona, peso, volumen y ventana.
     *
     * @return Collection<int, array>
     */
    public function disponibles(int $s, string $fecha): Collection
    {
        $filas = DB::select("
            select g.id, g.numero, g.zona_entrega_id, g.destinatario, g.estado,
                   substr(g.ventana_desde::text, 1, 19) as v_desde, substr(g.ventana_hasta::text, 1, 19) as v_hasta,
                   d.horario_recepcion,
                   ST_Y(coalesce(g.punto_entrega, d.punto)::geometry) as lat, ST_X(coalesce(g.punto_entrega, d.punto)::geometry) as lng,
                   (select coalesce(sum(p.peso_kg), 0) from pieza p where p.guia_id = g.id) as kg,
                   (select coalesce(sum(p.largo_cm * p.ancho_cm * p.alto_cm), 0) / 1000000.0 from pieza p where p.guia_id = g.id) as m3,
                   g.total_piezas
            from guia g
            left join direccion d on d.id = g.direccion_entrega_id
            where g.sucursal_destino_id = ? and g.sucursal_retiro_id is null
              and (g.estado in ('ARR', 'ALD', 'NEN') or (g.estado = 'ALO' and g.sucursal_origen_id = g.sucursal_destino_id))
              and not exists (select 1 from tarea t where t.guia_id = g.id and t.tipo = 'ENTREGA' and t.estado in ('PENDIENTE', 'ASIGNADA', 'EN_CAMINO'))
              and not exists (select 1 from tarea t join ruta r on r.id = t.ruta_id
                              where t.guia_id = g.id and t.tipo = 'ENTREGA' and t.observaciones = 'POSPUESTA' and r.fecha = ?::date)
              and coalesce((select c.nueva_fecha from solicitud_cambio_entrega c where c.guia_id = g.id and c.tipo = 'FECHA' and c.estado = 'APLICADA'
                            order by c.solicitado_en desc limit 1), ?::date) <= ?::date
            order by g.numero", [$s, $fecha, $fecha, $fecha]);

        return collect($filas)->map(fn ($f) => $this->parada($f, $fecha));
    }

    /** Paso 1: tarjetas por zona. */
    public function porZona(Collection $paradas): array
    {
        $zonas = DB::table('zona_reparto')->whereIn('id', $paradas->pluck('zona_id')->filter()->unique())->get(['id', 'codigo', 'nombre'])->keyBy('id');

        return $paradas->groupBy(fn ($p) => $p['zona_id'] ?? 0)->map(fn ($grupo, $zonaId) => [
            'zona_id' => $zonaId ?: null,
            'codigo' => $zonas[$zonaId]->codigo ?? null, 'nombre' => $zonas[$zonaId]->nombre ?? 'Sin zona',
            'guias' => $grupo->count(), 'piezas' => $grupo->sum('piezas'),
            'peso_kg' => round($grupo->sum('kg'), 2), 'volumen_m3' => round($grupo->sum('m3'), 3),
            'con_ventana' => $grupo->filter(fn ($p) => $p['desde'] !== null)->count(),
            'sin_ubicacion' => $grupo->filter(fn ($p) => $p['lat'] === null)->count(),
        ])->values()->all();
    }

    /** Paso 2: mensajeros de la sucursal con vehículo, zonas habituales y ocupación de sus rutas de la fecha. */
    public function mensajeros(int $s, string $fecha): array
    {
        $users = User::where('role', 'mensajero')->where('is_active', true)
            ->where(fn ($q) => $q->whereHas('sucursales', fn ($b) => $b->where('branches.id', $s))
                ->orWhereIn('id', DB::table('jornada')->where('sucursal_id', $s)->where('estado', 'ABIERTA')->select('user_id')))
            ->with('zonas:id,codigo')->orderBy('name')->get();

        return $users->map(function (User $u) use ($fecha) {
            $v = $this->vehiculo($u->id, $fecha);
            $ruta = Ruta::where('user_id', $u->id)->whereDate('fecha', $fecha)->where('estado', '<>', 'CERRADA')->latest('id')->first();
            $carga = $ruta ? $this->carga($ruta) : ['kg' => 0.0, 'm3' => 0.0];

            return [
                'id' => $u->id, 'nombre' => $u->name,
                'vehiculo' => $v ? ['id' => $v->id, 'placa' => $v->placa, 'capacidad_kg' => (float) $v->capacidad_kg, 'capacidad_m3' => (float) $v->capacidad_m3] : null,
                'zonas_habituales' => $u->zonas->pluck('id')->values(),
                'ocupacion' => [
                    'kg' => $carga['kg'], 'm3' => $carga['m3'],
                    'pct_kg' => $v ? round(100 * $carga['kg'] / (float) $v->capacidad_kg, 1) : null,
                    'pct_m3' => $v ? round(100 * $carga['m3'] / (float) $v->capacidad_m3, 1) : null,
                ],
                'ruta_id' => $ruta?->id,
            ];
        })->values()->all();
    }

    /**
     * Paso 3: rutas borrador. Las rutas bloqueadas o publicadas de la fecha no se tocan.
     *
     * @param  list<array{user_id: int, zona_ids: list<int|null>}>  $asignaciones
     * @return array{rutas: list<int>, sin_asignar: list<array>}
     */
    public function optimizar(int $s, string $fecha, array $asignaciones): array
    {
        $paradas = $this->disponibles($s, $fecha);
        $inicio = $this->inicio($s, $paradas);
        $salida = $this->salida($fecha);
        $o = $this->opciones();
        $rutas = [];
        $sinAsignar = [];
        $asignadas = [];

        DB::transaction(function () use ($s, $fecha, $asignaciones, $paradas, $inicio, $salida, $o, &$rutas, &$sinAsignar, &$asignadas) {
            foreach ($asignaciones as $a) {
                $existente = Ruta::where('user_id', $a['user_id'])->whereDate('fecha', $fecha)->where('estado', '<>', 'CERRADA')->latest('id')->first();
                if ($existente && ($existente->bloqueada || $existente->publicada_en)) {
                    throw ValidationException::withMessages(['asignaciones' => 'La ruta de '.User::whereKey($a['user_id'])->value('name').' está '.($existente->bloqueada ? 'bloqueada' : 'publicada').': no se vuelve a optimizar.']);
                }
                $zonas = array_map(fn ($z) => $z ?: 0, $a['zona_ids']);
                $mias = $paradas->filter(fn ($p) => in_array($p['zona_id'] ?? 0, $zonas, true) && ! isset($asignadas[$p['guia_id']]));
                $v = $this->vehiculo($a['user_id'], $fecha);
                // Capacidad: primero las que tienen ventana (más temprano), después el resto.
                [$kg, $m3, $entran] = [0.0, 0.0, []];
                foreach ($mias->sortBy(fn ($p) => [$p['desde'] ? 0 : 1, $p['desde']?->getTimestamp() ?? 0]) as $p) {
                    if ($p['lat'] === null) {
                        $sinAsignar[] = ['guia_id' => $p['guia_id'], 'numero' => $p['numero'], 'motivo' => 'SIN_UBICACION'];
                        $asignadas[$p['guia_id']] = true;

                        continue;
                    }
                    if ($v && ($kg + $p['kg'] > (float) $v->capacidad_kg || $m3 + $p['m3'] > (float) $v->capacidad_m3)) {
                        $sinAsignar[] = ['guia_id' => $p['guia_id'], 'numero' => $p['numero'], 'motivo' => 'CAPACIDAD'];

                        continue;
                    }
                    [$kg, $m3] = [$kg + $p['kg'], $m3 + $p['m3']];
                    $entran[] = $p;
                    $asignadas[$p['guia_id']] = true;
                }
                if ($existente) {
                    Tarea::where('ruta_id', $existente->id)->delete();
                }
                $ruta = $existente ?? Ruta::create(['user_id' => $a['user_id'], 'sucursal_id' => $s, 'fecha' => $fecha, 'estado' => 'PLANIFICADA']);
                $ruta->update(['vehiculo_id' => $v?->id]);
                $r = $this->optimizador->optimizar($inicio, array_map(fn ($p) => ['id' => $p['guia_id']] + $p, $entran), $salida, $o);
                $this->guardar($ruta, collect($entran)->keyBy('guia_id'), $r);
                $rutas[] = $ruta->id;
            }
        });
        foreach ($paradas as $p) {
            if (! isset($asignadas[$p['guia_id']]) && ! collect($sinAsignar)->contains('guia_id', $p['guia_id'])) {
                $sinAsignar[] = ['guia_id' => $p['guia_id'], 'numero' => $p['numero'], 'motivo' => 'ZONA_SIN_MENSAJERO'];
            }
        }

        return ['rutas' => $rutas, 'sin_asignar' => $sinAsignar];
    }

    /** Re-optimiza una ruta borrador (después de mover paradas). */
    public function reoptimizar(Ruta $ruta): void
    {
        $this->exigirEditable($ruta);
        $paradas = $this->paradasDeRuta($ruta);
        $r = $this->optimizador->optimizar($this->inicio($ruta->sucursal_id, $paradas), $paradas->map(fn ($p) => ['id' => $p['guia_id']] + $p)->values()->all(),
            $this->salida($ruta->fecha->toDateString()), $this->opciones());
        $this->guardar($ruta, $paradas->keyBy('guia_id'), $r);
    }

    /** Mueve una parada a otra ruta borrador de la misma fecha (al final, o en `posicion`), y recalcula ambas. */
    public function mover(Tarea $tarea, Ruta $destino, ?int $posicion): void
    {
        $origen = $tarea->ruta;
        $this->exigirEditable($origen);
        $this->exigirEditable($destino);
        if (! $destino->fecha->isSameDay($origen->fecha) || $destino->sucursal_id !== $origen->sucursal_id) {
            throw ValidationException::withMessages(['ruta_id' => 'La ruta de destino es de otra fecha o sucursal.']);
        }
        DB::transaction(function () use ($tarea, $origen, $destino, $posicion) {
            $tarea->update(['ruta_id' => $destino->id, 'user_id' => $destino->user_id, 'orden' => null]);
            foreach ([$origen, $destino] as $ruta) {
                $paradas = $this->paradasDeRuta($ruta);
                $ids = $paradas->pluck('guia_id')->reject(fn ($g) => $ruta->is($destino) && $g === $tarea->guia_id)->values()->all();
                if ($ruta->is($destino)) {
                    array_splice($ids, $posicion === null ? count($ids) : max(0, min($posicion - 1, count($ids))), 0, [$tarea->guia_id]);
                }
                $porId = $paradas->keyBy('guia_id');
                $r = $this->optimizador->horario($this->inicio($ruta->sucursal_id, $paradas), array_map(fn ($g) => ['id' => $g] + $porId[$g], $ids),
                    $this->salida($ruta->fecha->toDateString()), $this->opciones());
                $this->guardar($ruta, $porId, $r);
            }
        });
    }

    /** Al día siguiente: sale de la ruta y no vuelve a ofrecerse para esta fecha. */
    public function posponer(Tarea $tarea): void
    {
        $ruta = $tarea->ruta;
        $this->exigirEditable($ruta);
        DB::transaction(function () use ($tarea, $ruta) {
            $tarea->update(['estado' => 'CANCELADA', 'observaciones' => 'POSPUESTA', 'orden' => null, 'cerrada_en' => now()->format('Y-m-d H:i:s')]);
            $paradas = $this->paradasDeRuta($ruta);
            $r = $this->optimizador->horario($this->inicio($ruta->sucursal_id, $paradas), $paradas->map(fn ($p) => ['id' => $p['guia_id']] + $p)->values()->all(),
                $this->salida($ruta->fecha->toDateString()), $this->opciones());
            $this->guardar($ruta, $paradas->keyBy('guia_id'), $r);
        });
    }

    /**
     * Publicar: las tareas llegan a los celulares (ASIGNADA) y sale el WhatsApp del día con la
     * ventana estimada ("entre 10:00 y 12:00"), una vez por guía y día.
     *
     * @return array{rutas: int, avisos: int}
     */
    public function publicar(Collection $rutas): array
    {
        $avisos = 0;
        foreach ($rutas as $ruta) {
            DB::transaction(function () use ($ruta) {
                Tarea::where('ruta_id', $ruta->id)->where('estado', 'PENDIENTE')->update(['estado' => 'ASIGNADA', 'asignada_en' => now()->format('Y-m-d H:i:s')]);
                $ruta->update(['publicada_en' => now()->format('Y-m-d H:i:s')]);
            });
            foreach (Tarea::with('guia')->where('ruta_id', $ruta->id)->where('estado', 'ASIGNADA')->orderBy('orden')->get() as $t) {
                if (! $t->guia || Notificacion::where('evento', 'DIA_ENTREGA')->where('guia_id', $t->guia_id)->where('created_at', '>=', Calendario::inicioDelDia())->exists()) {
                    continue;
                }
                [$desde, $hasta] = self::ventanaAviso($t);
                if ($this->notificador->notificar($t->guia, 'DIA_ENTREGA', ['ventana' => "{$desde}–{$hasta}"])) {
                    $avisos++;
                }
            }
        }

        return ['rutas' => $rutas->count(), 'avisos' => $avisos];
    }

    /** Ventana de 2 h que se le avisa al destinatario: desde la hora en punto antes de la ETA (dentro de su ventana si tiene). */
    public static function ventanaAviso(Tarea $t): array
    {
        $eta = Carbon::parse(substr((string) $t->getRawOriginal('eta'), 0, 19), self::ZONA);
        $desde = $eta->copy()->minute(0)->second(0);
        $vd = $t->getRawOriginal('ventana_desde') ? Carbon::parse(substr((string) $t->getRawOriginal('ventana_desde'), 0, 19), self::ZONA) : null;
        $vh = $t->getRawOriginal('ventana_hasta') ? Carbon::parse(substr((string) $t->getRawOriginal('ventana_hasta'), 0, 19), self::ZONA) : null;
        if ($vd && $desde->lt($vd)) {
            $desde = $vd->copy();
        }
        $hasta = $desde->copy()->addMinutes(self::VENTANA_AVISO_MIN);
        // Dentro de su ventana (si la ETA ya la pasó, se avisa la estimada).
        if ($vh && $hasta->gt($vh) && $vh->gt($desde)) {
            $hasta = $vh->copy();
        }

        return [$desde->format('H:i'), $hasta->format('H:i')];
    }

    /** Carga de una ruta (kg y m³ de las piezas de sus paradas). */
    public function carga(Ruta $ruta): array
    {
        $f = DB::selectOne("select coalesce(sum(p.peso_kg), 0) as kg, coalesce(sum(p.largo_cm * p.ancho_cm * p.alto_cm), 0) / 1000000.0 as m3
            from tarea t join pieza p on p.guia_id = t.guia_id where t.ruta_id = ? and t.estado <> 'CANCELADA'", [$ruta->id]);

        return ['kg' => round((float) $f->kg, 2), 'm3' => round((float) $f->m3, 3)];
    }

    public function vehiculo(int $userId, string $fecha): ?object
    {
        return DB::table('vehiculo_asignacion')->join('vehiculo', 'vehiculo.id', '=', 'vehiculo_asignacion.vehiculo_id')
            ->where('vehiculo_asignacion.user_id', $userId)->where('vehiculo_asignacion.desde', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('vehiculo_asignacion.hasta')->orWhere('vehiculo_asignacion.hasta', '>=', $fecha))
            ->first(['vehiculo.id', 'vehiculo.placa', 'vehiculo.capacidad_kg', 'vehiculo.capacidad_m3']);
    }

    public function exigirEditable(Ruta $ruta): void
    {
        if ($ruta->publicada_en || $ruta->bloqueada) {
            throw ValidationException::withMessages(['ruta' => 'La ruta está '.($ruta->publicada_en ? 'publicada' : 'bloqueada').': no se puede cambiar.']);
        }
    }

    /** Paradas vigentes de una ruta, en su orden actual. */
    private function paradasDeRuta(Ruta $ruta): Collection
    {
        $fecha = $ruta->fecha->toDateString();
        $ids = Tarea::where('ruta_id', $ruta->id)->where('tipo', 'ENTREGA')->where('estado', '<>', 'CANCELADA')->orderBy('orden')->orderBy('id')->pluck('guia_id');
        if ($ids->isEmpty()) {
            return collect();
        }
        $filas = DB::select('
            select g.id, g.numero, g.zona_entrega_id, g.destinatario, g.estado,
                   substr(g.ventana_desde::text, 1, 19) as v_desde, substr(g.ventana_hasta::text, 1, 19) as v_hasta,
                   d.horario_recepcion,
                   ST_Y(coalesce(g.punto_entrega, d.punto)::geometry) as lat, ST_X(coalesce(g.punto_entrega, d.punto)::geometry) as lng,
                   (select coalesce(sum(p.peso_kg), 0) from pieza p where p.guia_id = g.id) as kg,
                   (select coalesce(sum(p.largo_cm * p.ancho_cm * p.alto_cm), 0) / 1000000.0 from pieza p where p.guia_id = g.id) as m3,
                   g.total_piezas
            from guia g left join direccion d on d.id = g.direccion_entrega_id
            where g.id in ('.implode(',', array_fill(0, $ids->count(), '?')).')', $ids->all());
        $porId = collect($filas)->keyBy('id');

        return $ids->map(fn ($id) => $this->parada($porId[$id], $fecha))->values();
    }

    private function guardar(Ruta $ruta, Collection $paradas, array $r): void
    {
        foreach ($r['orden'] as $i => $guiaId) {
            $p = $paradas[$guiaId];
            Tarea::updateOrCreate(['ruta_id' => $ruta->id, 'guia_id' => $guiaId, 'tipo' => 'ENTREGA', 'estado' => 'PENDIENTE'], [
                'user_id' => $ruta->user_id, 'orden' => $i + 1,
                'punto' => [$p['lng'], $p['lat']],
                'ventana_desde' => $p['desde']?->format('Y-m-d H:i:s'), 'ventana_hasta' => $p['hasta']?->format('Y-m-d H:i:s'),
                'eta' => $r['eta'][$guiaId]->format('Y-m-d H:i:s'),
                'observaciones' => in_array($guiaId, $r['fuera_ventana'], true) ? 'FUERA_VENTANA' : null,
            ]);
        }
        $ruta->update(['distancia_km' => $r['km'], 'duracion_min' => $r['minutos'], 'optimizada_en' => now()->format('Y-m-d H:i:s')]);
    }

    /** Punto de salida: la sucursal (si tiene ubicación) o la primera parada. */
    private function inicio(int $s, Collection $paradas): array
    {
        $b = DB::selectOne('select ST_Y(location::geometry) as lat, ST_X(location::geometry) as lng from branches where id = ?', [$s]);
        if ($b?->lat !== null) {
            return ['lat' => (float) $b->lat, 'lng' => (float) $b->lng];
        }
        $p = $paradas->first(fn ($p) => $p['lat'] !== null);

        return ['lat' => $p['lat'] ?? 0.0, 'lng' => $p['lng'] ?? 0.0];
    }

    /** Ventana de la parada en la fecha: la pedida para la guía, o el horario de recepción habitual de la dirección. */
    private function parada(object $f, string $fecha): array
    {
        [$desde, $hasta] = [null, null];
        if ($f->v_desde && substr($f->v_desde, 0, 10) === $fecha && $f->v_hasta) {
            [$desde, $hasta] = [Carbon::parse($f->v_desde, self::ZONA), Carbon::parse($f->v_hasta, self::ZONA)];
        } elseif ($f->horario_recepcion) {
            $dia = Carbon::parse($fecha, self::ZONA)->isoWeekday();
            foreach (json_decode($f->horario_recepcion, true) ?: [] as $h) {
                if (in_array($dia, $h['dias'] ?? [], true)) {
                    [$desde, $hasta] = [Carbon::parse("{$fecha} {$h['desde']}", self::ZONA), Carbon::parse("{$fecha} {$h['hasta']}", self::ZONA)];
                    break;
                }
            }
        }
        $dest = json_decode($f->destinatario ?? '{}', true) ?: [];

        return [
            'guia_id' => $f->id, 'numero' => $f->numero, 'zona_id' => $f->zona_entrega_id, 'estado' => $f->estado,
            'destinatario' => $dest['nombre'] ?? null, 'direccion' => $dest['direccion'] ?? null,
            'lat' => $f->lat !== null ? (float) $f->lat : null, 'lng' => $f->lng !== null ? (float) $f->lng : null,
            'kg' => (float) $f->kg, 'm3' => (float) $f->m3, 'piezas' => (int) $f->total_piezas,
            'desde' => $desde, 'hasta' => $hasta,
        ];
    }
}
