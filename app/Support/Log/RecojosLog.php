<?php

namespace App\Support\Log;

use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\RecojoHorarioEspecial;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\User;
use App\Support\ParametrosEmpresa;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageLOG · LOG-03 Recojos y asignación: la bolsa de recojos de una sucursal y quién los hace.
 *
 * - Asignar: crea la tarea RECOJO del mensajero (con el punto y la franja del recojo) y la
 *   solicitud pasa a ASIGNADA. Un mensajero no toma más de `operacion.limite_recojos_por_mensajero`
 *   recojos a la vez. Reasignar cancela la tarea anterior.
 * - Desasignar: vuelve a la bolsa (PUBLICADA, cuenta los minutos en bolsa desde ahí).
 * - Automática: cada recojo de la bolsa (por franja) al mensajero con jornada abierta y señal más
 *   cercano, dentro de `operacion.radio_bolsa_recojos_metros` y con lugar.
 * - Reprogramar: otra franja (el supervisor la autoriza aunque esté fuera de las ventanas del
 *   cliente); uno fallido se reprograma como un recojo nuevo con las mismas guías.
 * - Cancelar con motivo: sus guías vuelven a borrador.
 */
class RecojosLog
{
    public const ACTIVOS = ['PUBLICADA', 'ACEPTADA', 'ASIGNADA'];

    /** Estados de la tarea que ocupan al mensajero. */
    public const TAREA_ACTIVA = ['PENDIENTE', 'ASIGNADA', 'EN_CAMINO'];

    public function limite(): int
    {
        return (int) ParametrosEmpresa::valor('operacion', 'limite_recojos_por_mensajero');
    }

    public function radio(): int
    {
        return (int) ParametrosEmpresa::valor('operacion', 'radio_bolsa_recojos_metros');
    }

    /** @return array<int, int> recojos activos por mensajero */
    public function carga(array $userIds): array
    {
        return DB::table('tarea')->where('tipo', 'RECOJO')->whereIn('estado', self::TAREA_ACTIVA)->whereIn('user_id', $userIds)
            ->groupBy('user_id')->selectRaw('user_id, count(*) as n')->pluck('n', 'user_id')->map(fn ($n) => (int) $n)->all();
    }

    public function asignar(SolicitudRecojo $r, User $mensajero, User $por): Tarea
    {
        $this->exigirActivo($r);
        if ($mensajero->role !== 'mensajero' || ! $mensajero->is_active) {
            throw ValidationException::withMessages(['user_id' => 'Elegí un mensajero activo.']);
        }
        $sucursales = $mensajero->sucursales()->pluck('branches.id');
        if ($sucursales->isNotEmpty() && ! $sucursales->contains($r->sucursal_id)) {
            throw ValidationException::withMessages(['user_id' => "{$mensajero->name} no trabaja en la sucursal de este recojo."]);
        }
        $actual = $this->tareaActiva($r);
        if ($actual?->user_id === $mensajero->id) {
            return $actual;
        }
        if (($this->carga([$mensajero->id])[$mensajero->id] ?? 0) >= $this->limite()) {
            throw ValidationException::withMessages(['user_id' => "{$mensajero->name} ya tiene {$this->limite()} recojos: es el máximo por mensajero."]);
        }
        $punto = DB::table('direccion')->where('id', $r->direccion_id)->value('punto');
        if (! $punto) {
            throw ValidationException::withMessages(['recojo' => 'La dirección del recojo no tiene ubicación en el mapa: completala antes de asignarlo.']);
        }

        return DB::transaction(function () use ($r, $mensajero, $actual, $punto) {
            $actual?->update(['estado' => 'CANCELADA', 'cerrada_en' => now()->format('Y-m-d H:i:s'), 'observaciones' => 'Reasignado a otro mensajero']);
            $tarea = Tarea::create([
                'tipo' => 'RECOJO', 'solicitud_id' => $r->id, 'user_id' => $mensajero->id, 'punto' => $punto,
                'ventana_desde' => substr((string) $r->getRawOriginal('ventana_desde'), 0, 19), 'ventana_hasta' => substr((string) $r->getRawOriginal('ventana_hasta'), 0, 19),
                'estado' => 'ASIGNADA', 'asignada_en' => now()->format('Y-m-d H:i:s'),
            ]);
            $r->update(['estado' => 'ASIGNADA', 'aceptada_por' => $mensajero->id, 'aceptada_en' => now()->format('Y-m-d H:i:s')]);

            return $tarea;
        });
    }

    public function desasignar(SolicitudRecojo $r): void
    {
        $this->exigirActivo($r);
        if ($r->estado === 'PUBLICADA') {
            throw ValidationException::withMessages(['recojo' => 'Este recojo ya está en la bolsa.']);
        }
        DB::transaction(function () use ($r) {
            $this->tareaActiva($r)?->update(['estado' => 'CANCELADA', 'cerrada_en' => now()->format('Y-m-d H:i:s'), 'observaciones' => 'Devuelto a la bolsa']);
            $r->update(['estado' => 'PUBLICADA', 'aceptada_por' => null, 'aceptada_en' => null, 'publicada_en' => self::ahoraLocal()]);
        });
    }

    /**
     * Asignación automática por cercanía.
     *
     * @param  Collection<int, SolicitudRecojo>  $recojos  de la bolsa, en el orden en que se reparten
     * @param  Collection<int, object>  $mensajeros  filas con id, name, lat, lng y la posición (`PosicionesMensajero::COLUMNAS`)
     * @return array{asignados: list<array>, sin_asignar: list<array>}
     */
    public function automatica(Collection $recojos, Collection $mensajeros, User $por): array
    {
        $radio = $this->radio();
        $limite = $this->limite();
        $carga = $this->carga($mensajeros->pluck('id')->all());
        $disponibles = $mensajeros->filter(fn ($m) => PosicionesMensajero::estado($m)['estado'] !== 'SIN_SENAL' && $m->lat !== null)->values();
        $puntos = DB::table('direccion')->whereIn('id', $recojos->pluck('direccion_id'))
            ->selectRaw('id, ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng')->get()->keyBy('id');
        $asignados = $sinAsignar = [];

        foreach ($recojos as $r) {
            $p = $puntos[$r->direccion_id] ?? null;
            if (! $p || $p->lat === null) {
                $sinAsignar[] = ['recojo_id' => $r->id, 'motivo' => 'SIN_UBICACION'];

                continue;
            }
            $mejor = $disponibles->filter(fn ($m) => ($carga[$m->id] ?? 0) < $limite)
                ->map(fn ($m) => ['m' => $m, 'd' => PosicionesMensajero::metros((float) $p->lat, (float) $p->lng, (float) $m->lat, (float) $m->lng)])
                ->filter(fn ($x) => $x['d'] <= $radio)->sortBy('d')->first();
            if (! $mejor) {
                $sinAsignar[] = ['recojo_id' => $r->id, 'motivo' => 'SIN_MENSAJERO_CERCA'];

                continue;
            }
            $this->asignar($r, User::findOrFail($mejor['m']->id), $por);
            $carga[$mejor['m']->id] = ($carga[$mejor['m']->id] ?? 0) + 1;
            $asignados[] = ['recojo_id' => $r->id, 'mensajero' => ['id' => $mejor['m']->id, 'nombre' => $mejor['m']->name], 'distancia_m' => (int) round($mejor['d'])];
        }

        return ['asignados' => $asignados, 'sin_asignar' => $sinAsignar];
    }

    /**
     * Otra franja (hora de La Paz). Activo: se mueve y vuelve a la bolsa. Fallido: uno nuevo con
     * las mismas guías. El supervisor lo autoriza aunque quede fuera de las ventanas del cliente.
     */
    public function reprogramar(SolicitudRecojo $r, string $desde, string $hasta, User $por): SolicitudRecojo
    {
        if ($r->estado === 'FALLIDA') {
            return $this->sql(fn () => DB::transaction(function () use ($r, $desde, $hasta, $por) {
                $nuevo = SolicitudRecojo::create([
                    'cliente_id' => $r->cliente_id, 'direccion_id' => $r->direccion_id, 'sucursal_id' => $r->sucursal_id,
                    'ventana_desde' => $desde, 'ventana_hasta' => $hasta, 'fuera_ventana_autorizado_por' => $por->id,
                    'piezas_estimadas' => $r->piezas_estimadas, 'observaciones' => $r->observaciones, 'origen' => 'CALLCENTER', 'created_by' => $por->id,
                ]);
                $guias = DB::table('solicitud_recojo_guia')->where('solicitud_id', $r->id)->pluck('guia_id');
                DB::table('solicitud_recojo_guia')->insert($guias->map(fn ($g) => ['solicitud_id' => $nuevo->id, 'guia_id' => $g])->all());

                return $nuevo;
            }));
        }
        $this->exigirActivo($r);

        return $this->sql(fn () => DB::transaction(function () use ($r, $desde, $hasta, $por) {
            $this->tareaActiva($r)?->update(['estado' => 'CANCELADA', 'cerrada_en' => now()->format('Y-m-d H:i:s'), 'observaciones' => 'Recojo reprogramado']);
            $r->update([
                'ventana_desde' => $desde, 'ventana_hasta' => $hasta, 'fuera_ventana_autorizado_por' => $por->id,
                'estado' => 'PUBLICADA', 'aceptada_por' => null, 'aceptada_en' => null, 'publicada_en' => self::ahoraLocal(),
            ]);
            RecojoHorarioEspecial::where('solicitud_id', $r->id)->where('estado', 'PENDIENTE')->update(['estado' => 'CANCELADO']);

            return $r;
        }));
    }

    /** Cancela el recojo: la tarea del mensajero se cancela y sus guías vuelven a borrador. */
    public function cancelar(SolicitudRecojo $r, User $por, string $motivo, string $evento): void
    {
        $this->exigirActivo($r);
        DB::transaction(function () use ($r, $por, $motivo, $evento) {
            foreach ($r->guias()->get() as $g) {
                if ($g->estado === 'RAS') {
                    foreach ($g->piezas()->pluck('id') as $piezaId) {
                        $g->eventos()->create(['pieza_id' => $piezaId, 'estado' => 'PRE', 'ocurrido_en' => now(), 'user_id' => $por->id, 'descripcion' => $evento]);
                    }
                    $g->update(['estado' => 'PRE']);
                }
            }
            DB::table('solicitud_recojo_guia')->where('solicitud_id', $r->id)->delete();
            $this->tareaActiva($r)?->update(['estado' => 'CANCELADA', 'cerrada_en' => now()->format('Y-m-d H:i:s'), 'observaciones' => $motivo]);
            $r->update(['estado' => 'CANCELADA', 'cancelada_motivo' => $motivo, 'cancelada_por' => $por->id, 'cancelada_en' => now()->format('Y-m-d H:i:s')]);
            RecojoHorarioEspecial::where('solicitud_id', $r->id)->where('estado', 'PENDIENTE')->update(['estado' => 'CANCELADO']);
        });
    }

    /** Genera los recojos fijos (ventanas FIJO de los clientes) de una fecha que falten. */
    /**
     * Recojo pedido por WhatsApp o por teléfono (call center): el remitente por carnet (o alta con
     * nombre y celular), la dirección donde se recoge y la franja (hora de La Paz). Con `guia_asistida`
     * el mensajero ve el chip "Guía asistida" y llena la guía en el momento (MSG-13).
     */
    public function crearPorTelefono(array $d, User $por): SolicitudRecojo
    {
        return $this->sql(fn () => DB::transaction(function () use ($d, $por) {
            $doc = mb_strtoupper(trim($d['remitente']['documento']));
            $cliente = Cliente::where(fn ($q) => $q->where('nro_documento', $doc)->orWhere('nit', $doc))->orderBy('id')->first();
            if (! $cliente) {
                if (empty($d['remitente']['nombre']) || empty($d['remitente']['celular'])) {
                    throw ValidationException::withMessages(['remitente.nombre' => 'No hay un cliente con ese carnet: completá nombre y celular.']);
                }
                $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => $d['remitente']['nombre'], 'celular' => $d['remitente']['celular'],
                    'tipo_documento_codigo' => 'CI', 'nro_documento' => $doc, 'canal_alta' => 'CALLCENTER', 'aprobado_por' => $por->id, 'sucursal_id' => $d['sucursal_id']]);
                $cliente->update(['codigo' => $cliente->codigo ?? 'CLI-'.str_pad((string) $cliente->id, 6, '0', STR_PAD_LEFT)]);
            }
            $dir = $d['direccion'];
            $direccion = Direccion::create(['cliente_id' => $cliente->id, 'alias' => 'Recojo', 'ciudad_id' => $dir['ciudad_id'], 'calle' => $dir['calle'],
                'referencia' => $dir['referencia'] ?? null, 'zona_barrio' => $dir['zona'] ?? null, 'sirve_recojo' => true,
                'celular' => $d['remitente']['celular'] ?? $cliente->celular,
                'punto' => isset($dir['lat'], $dir['lng']) ? sprintf('SRID=4326;POINT(%F %F)', (float) $dir['lng'], (float) $dir['lat']) : null]);

            return SolicitudRecojo::create([
                'cliente_id' => $cliente->id, 'direccion_id' => $direccion->id, 'sucursal_id' => $d['sucursal_id'],
                'ventana_desde' => "{$d['fecha']} {$d['desde']}:00", 'ventana_hasta' => "{$d['fecha']} {$d['hasta']}:00",
                'fuera_ventana_autorizado_por' => $por->id, 'piezas_estimadas' => $d['piezas_estimadas'] ?? null,
                'observaciones' => $d['observaciones'] ?? null, 'origen' => 'CALLCENTER', 'created_by' => $por->id,
                'guia_asistida' => (bool) ($d['guia_asistida'] ?? true), 'publicada_en' => self::ahoraLocal(),
            ]);
        }));
    }

    public function generarProgramados(string $fecha): int
    {
        return (int) DB::selectOne('select fn_generar_recojos_programados(?::date) as n', [$fecha])->n;
    }

    public function tareaActiva(SolicitudRecojo $r): ?Tarea
    {
        return Tarea::where('solicitud_id', $r->id)->where('tipo', 'RECOJO')->whereIn('estado', self::TAREA_ACTIVA)->latest('id')->first();
    }

    /** Minutos que lleva en la bolsa (desde que se publicó o volvió a ella). */
    public static function minutosEnBolsa(SolicitudRecojo $r): ?int
    {
        $raw = $r->getRawOriginal('publicada_en');

        return $r->estado === 'PUBLICADA' && $raw ? max(0, (int) floor((now()->getTimestamp() - Carbon::parse($raw)->getTimestamp()) / 60)) : null;
    }

    /** Ahora en hora de La Paz (las columnas con zona de la solicitud se leen en esa hora). */
    public static function ahoraLocal(): string
    {
        return now()->setTimezone('America/La_Paz')->format('Y-m-d H:i:s');
    }

    private function exigirActivo(SolicitudRecojo $r): void
    {
        if (! in_array($r->estado, self::ACTIVOS, true)) {
            throw ValidationException::withMessages(['recojo' => 'Este recojo ya no se puede cambiar (está '.mb_strtolower(str_replace('_', ' ', $r->estado)).').']);
        }
    }

    /** Reglas que vive la base (trigger de ventanas y direcciones): 422 con su mensaje. */
    private function sql(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'P0001') && preg_match('/ERROR:\s+(.+?)(\n|CONTEXT|\(SQL)/s', $e->getMessage(), $m)) {
                throw ValidationException::withMessages(['desde' => trim($m[1])]);
            }
            throw $e;
        }
    }
}
