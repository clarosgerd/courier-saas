<?php

namespace App\Support\Excepciones;

use App\Mail\ExcepcionesDetectadas;
use App\Models\Excepcion;
use App\Models\ReglaExcepcion;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * StageADMIN · ADM-16 -- motor de reglas de excepción. Recorre las reglas activas, detecta lo que
 * cumple cada una y abre una `excepcion` (una sola abierta por pieza y tipo: si ya hay una y la
 * regla nueva es más severa, la escala). También cierra solas las que dejaron de cumplirse (la pieza
 * volvió a leerse, la guía se entregó, el cambio se aplicó) y avisa por correo al rol de la regla.
 *
 * Corre por empresa cada 15 minutos (`tenants:run excepciones:evaluar`), al cerrar una recepción
 * física (faltantes) y a pedido desde StageADMIN.
 *
 * Horas: la app escribe la hora "de reloj"; los límites se calculan con `now()` de la app y se
 * comparan contra columnas que escribió la app (ocurrido_en, leido_en, created_at), nunca contra el
 * `now()` de la base (ver docblock de `Reporte::fecha`).
 */
class MotorExcepciones
{
    /** Tipos que el motor sabe evaluar, con sus parámetros y valores por defecto. */
    public const EVALUABLES = [
        'SIN_LECTURA' => ['horas' => 24, 'estados' => ['ALO', 'ALD', 'HUB', 'ARR']],
        'FUERA_SECUENCIA' => ['horas' => 24],
        'FALTANTE_MANIFIESTO' => [],
        'SOBRANTE' => [],
        'RIESGO_SLA' => ['umbral_pct' => 80],
        'DANO' => [],
        'CAMBIO_NO_APLICADO' => ['horas' => 4],
        'SIN_SINCRONIZAR' => ['horas' => 2],
    ];

    private const SEVERIDAD = ['BAJA' => 1, 'MEDIA' => 2, 'ALTA' => 3];

    /** Estados de pieza en el destino (para elegir la sucursal responsable). */
    private const EN_DESTINO = ['ARR', 'ALD', 'RUT', 'NEN', 'CUS'];

    /** @var array<int, list<Excepcion>> nuevas o escaladas en esta corrida, por regla */
    private array $avisar = [];

    /**
     * @param  list<string>|null  $tipos  solo estos tipos (null = todos)
     * @return array{nuevas: int, escaladas: int, cerradas: int, por_tipo: array<string, array{nuevas: int, escaladas: int, cerradas: int}>}
     */
    public function evaluar(?array $tipos = null, bool $notificar = true): array
    {
        $this->avisar = [];
        $resumen = ['nuevas' => 0, 'escaladas' => 0, 'cerradas' => 0, 'por_tipo' => []];
        $suma = function (string $tipo, string $clave, int $n) use (&$resumen) {
            $resumen['por_tipo'][$tipo] ??= ['nuevas' => 0, 'escaladas' => 0, 'cerradas' => 0];
            $resumen['por_tipo'][$tipo][$clave] += $n;
            $resumen[$clave] += $n;
        };

        // Primero se cierran las que ya no aplican; después se detecta (las más severas primero, para
        // que una regla leve no ocupe el lugar de una grave de la misma pieza y tipo).
        foreach (array_keys(self::EVALUABLES) as $tipo) {
            if ($tipos === null || in_array($tipo, $tipos, true)) {
                $suma($tipo, 'cerradas', $this->cerrarResueltas($tipo));
            }
        }

        $reglas = ReglaExcepcion::where('activa', true)->whereIn('tipo', array_keys(self::EVALUABLES))
            ->when($tipos !== null, fn ($q) => $q->whereIn('tipo', $tipos))->get()
            ->sortByDesc(fn (ReglaExcepcion $r) => self::SEVERIDAD[$r->severidad] ?? 0);

        foreach ($reglas as $regla) {
            $p = [...self::EVALUABLES[$regla->tipo], ...($regla->parametros ?? [])];
            foreach ($this->detectar($regla->tipo, $p) as $hallazgo) {
                $r = $this->registrar($regla, $hallazgo);
                if ($r !== null) {
                    $suma($regla->tipo, $r, 1);
                }
            }
        }

        if ($notificar) {
            $this->notificar();
        }

        return $resumen;
    }

    // ---- Detección -------------------------------------------------------------------------

    /** @return iterable<array{pieza_id: ?string, guia_id: ?string, manifiesto_id?: ?int, sucursal_id: ?int, detalle: string}> */
    private function detectar(string $tipo, array $p): iterable
    {
        $ahora = now()->format('Y-m-d H:i:s');

        return match ($tipo) {
            'SIN_LECTURA' => $this->sinLectura($ahora, (int) $p['horas'], (array) $p['estados']),
            'FUERA_SECUENCIA' => $this->fueraDeSecuencia(now()->subHours((int) $p['horas'])->format('Y-m-d H:i:s')),
            'FALTANTE_MANIFIESTO' => $this->itemsManifiesto('FALTANTE', 'No llegó en el manifiesto %s (recepción física cerrada).'),
            'SOBRANTE' => $this->itemsManifiesto('SOBRANTE', 'Llegó en el manifiesto %s sin estar declarada.'),
            'DANO' => $this->itemsManifiesto('DANADO', 'Recibida con daño en el manifiesto %s.'),
            'RIESGO_SLA' => $this->riesgoSla($ahora, (int) $p['umbral_pct']),
            'CAMBIO_NO_APLICADO' => $this->cambiosNoAplicados(now()->subHours((int) $p['horas'])->format('Y-m-d H:i:s'), (int) $p['horas']),
            'SIN_SINCRONIZAR' => $this->sinSincronizar($ahora, (int) $p['horas']),
        };
    }

    private function sinLectura(string $ahora, int $horas, array $estados): iterable
    {
        if (! $estados) {
            return [];
        }
        $filas = DB::select('
            select p.id as pieza_id, p.guia_id, p.codigo, p.estado, g.sucursal_origen_id, g.sucursal_destino_id,
                   floor(extract(epoch from (?::timestamptz - u.ultima)) / 3600)::int as horas
            from pieza p
            join guia g on g.id = p.guia_id
            cross join lateral (select greatest(
                (select max(e.ocurrido_en) from evento_tracking e where e.pieza_id = p.id),
                (select max(l.leido_en) from lectura l where l.pieza_id = p.id)) as ultima) u
            where p.estado in ('.implode(',', array_fill(0, count($estados), '?')).")
              and g.estado not in ('ENT', 'ANU')
              and u.ultima < ?::timestamptz - make_interval(hours => ?)
            order by u.ultima", [$ahora, ...$estados, $ahora, $horas]);

        foreach ($filas as $f) {
            yield [
                'pieza_id' => $f->pieza_id, 'guia_id' => $f->guia_id,
                'sucursal_id' => in_array($f->estado, self::EN_DESTINO, true) ? $f->sucursal_destino_id : $f->sucursal_origen_id,
                'detalle' => "Pieza {$f->codigo} sin lectura hace {$f->horas} h (estado {$f->estado}; la regla pide una cada {$horas} h).",
            ];
        }
    }

    /**
     * Dos casos concretos (la secuencia normal admite idas y vueltas entre hubs, así que no se marca
     * cualquier retroceso): la pieza se leyó o se movió después de entregada/anulada, o volvió a un
     * estado previo a la admisión (PRE/RAS/REC) después de haber entrado al almacén.
     */
    private function fueraDeSecuencia(string $desde): iterable
    {
        $filas = DB::select("
            select distinct on (p.id) p.id as pieza_id, p.guia_id, p.codigo, g.sucursal_destino_id as sucursal_id, x.motivo
            from (
                select l.pieza_id, 'Se leyó (' || l.tipo || ') después de ' || case when g.estado = 'ENT' then 'entregada' else 'anulada' end || '.' as motivo, l.leido_en as cuando
                from lectura l join pieza p on p.id = l.pieza_id join guia g on g.id = p.guia_id
                where l.resultado = 'OK' and l.leido_en >= ?::timestamptz and g.estado in ('ENT', 'ANU')
                  and (g.entregada_en is null or l.leido_en > g.entregada_en)
                union all
                select e.pieza_id, 'Volvió a ' || e.estado || ' después de haber entrado al almacén.', e.ocurrido_en
                from evento_tracking e
                join estado_tracking et on et.codigo = e.estado
                where e.ocurrido_en >= ?::timestamptz and e.estado in ('PRE', 'RAS', 'REC') and e.anula_evento_id is null
                  and exists (select 1 from evento_tracking a join estado_tracking ea on ea.codigo = a.estado
                              where a.pieza_id = e.pieza_id and a.ocurrido_en < e.ocurrido_en and ea.orden >= 40 and a.anula_evento_id is null)
            ) x
            join pieza p on p.id = x.pieza_id
            join guia g on g.id = p.guia_id
            order by p.id, x.cuando desc", [$desde, $desde]);

        foreach ($filas as $f) {
            yield ['pieza_id' => $f->pieza_id, 'guia_id' => $f->guia_id, 'sucursal_id' => $f->sucursal_id, 'detalle' => "Pieza {$f->codigo}: {$f->motivo}"];
        }
    }

    private function itemsManifiesto(string $estado, string $texto): iterable
    {
        $filas = DB::select('
            select mi.pieza_id, p.guia_id, p.codigo, m.id as manifiesto_id, m.numero, m.sucursal_destino_id
            from manifiesto_item mi
            join manifiesto m on m.id = mi.manifiesto_id
            join pieza p on p.id = mi.pieza_id
            where mi.estado = ?', [$estado]);

        foreach ($filas as $f) {
            yield [
                'pieza_id' => $f->pieza_id, 'guia_id' => $f->guia_id, 'manifiesto_id' => $f->manifiesto_id,
                'sucursal_id' => $f->sucursal_destino_id, 'detalle' => "Pieza {$f->codigo}: ".sprintf($texto, $f->numero),
            ];
        }
    }

    private function riesgoSla(string $ahora, int $umbral): iterable
    {
        $filas = DB::select("
            select g.id as guia_id, g.numero, s.nombre as servicio, s.horas_compromiso, g.sucursal_destino_id,
                   (select p.id from pieza p where p.guia_id = g.id order by p.nro_pieza limit 1) as pieza_id,
                   floor(extract(epoch from (?::timestamptz - g.created_at)) / 3600)::int as horas
            from guia g join servicio s on s.id = g.servicio_id
            where g.estado not in ('ENT', 'ANU', 'DEV') and s.horas_compromiso > 0
              and g.created_at <= ?::timestamptz - make_interval(secs => s.horas_compromiso * 36 * ?)", [$ahora, $ahora, $umbral]);

        foreach ($filas as $f) {
            $pct = (int) round($f->horas * 100 / $f->horas_compromiso);
            yield [
                'pieza_id' => $f->pieza_id, 'guia_id' => $f->guia_id, 'sucursal_id' => $f->sucursal_destino_id,
                'detalle' => "Guía {$f->numero} ({$f->servicio}): lleva {$f->horas} h de {$f->horas_compromiso} h comprometidas ({$pct} %)"
                    .($pct >= 100 ? ' — plazo vencido.' : '.'),
            ];
        }
    }

    private function cambiosNoAplicados(string $limite, int $horas): iterable
    {
        $filas = DB::select("
            select distinct on (s.guia_id) s.guia_id, s.tipo, s.estado, g.numero, g.sucursal_destino_id,
                   (select p.id from pieza p where p.guia_id = s.guia_id order by p.nro_pieza limit 1) as pieza_id
            from solicitud_cambio_entrega s join guia g on g.id = s.guia_id
            where s.estado in ('PENDIENTE_APROBACION', 'PENDIENTE_PAGO') and s.solicitado_en <= ?::timestamptz
              and g.estado not in ('ENT', 'ANU', 'DEV')
            order by s.guia_id, s.solicitado_en", [$limite]);

        foreach ($filas as $f) {
            yield [
                'pieza_id' => $f->pieza_id, 'guia_id' => $f->guia_id, 'sucursal_id' => $f->sucursal_destino_id,
                'detalle' => "Guía {$f->numero}: el destinatario pidió un cambio de {$f->tipo} hace más de {$horas} h y sigue ".($f->estado === 'PENDIENTE_PAGO' ? 'pendiente de pago' : 'sin aprobar').'.',
            ];
        }
    }

    /**
     * Celular ACTIVO de un mensajero con la jornada de hoy abierta que no sincroniza hace N horas
     * (fuera de jornada no cuenta: de noche el celular está apagado y está bien).
     */
    private function sinSincronizar(string $ahora, int $horas): iterable
    {
        $filas = DB::select("
            select d.id as dispositivo_id, d.modelo, u.name as usuario, j.sucursal_id,
                   floor(extract(epoch from (?::timestamptz - coalesce(d.ultima_sincronizacion_en, d.aprobado_en, d.registrado_en))) / 3600)::int as horas
            from dispositivo d
            join users u on u.id = d.user_id
            join jornada j on j.user_id = d.user_id and j.fecha = ?::date and j.estado = 'ABIERTA'
            where d.estado = 'ACTIVO'
              and coalesce(d.ultima_sincronizacion_en, d.aprobado_en, d.registrado_en) < ?::timestamptz - make_interval(hours => ?)",
            [$ahora, Calendario::hoy(), $ahora, $horas]);

        foreach ($filas as $f) {
            yield [
                'pieza_id' => null, 'guia_id' => null, 'dispositivo_id' => $f->dispositivo_id, 'sucursal_id' => $f->sucursal_id,
                'detalle' => "El celular de {$f->usuario}".($f->modelo ? " ({$f->modelo})" : '')." no sincroniza hace {$f->horas} h con la jornada abierta.",
            ];
        }
    }

    // ---- Alta, escalado y cierre -----------------------------------------------------------

    /** @return 'nuevas'|'escaladas'|null */
    private function registrar(ReglaExcepcion $regla, array $h): ?string
    {
        $abierta = Excepcion::where('tipo', $regla->tipo)->where('estado', '<>', 'CERRADA')
            ->when(
                $h['pieza_id'] ?? null,
                fn ($q, $id) => $q->where('pieza_id', $id),
                fn ($q) => ! empty($h['dispositivo_id']) ? $q->where('dispositivo_id', $h['dispositivo_id']) : $q->where('guia_id', $h['guia_id']),
            )
            ->first();

        if ($abierta) {
            if ((self::SEVERIDAD[$regla->severidad] ?? 0) <= (self::SEVERIDAD[$abierta->severidad] ?? 0)) {
                return null;
            }
            $abierta->update(['regla_id' => $regla->id, 'severidad' => $regla->severidad, 'detalle' => $h['detalle']]);
            $this->avisar[$regla->id][] = $abierta;

            return 'escaladas';
        }

        $excepcion = Excepcion::create([
            'regla_id' => $regla->id, 'tipo' => $regla->tipo, 'severidad' => $regla->severidad,
            'guia_id' => $h['guia_id'], 'pieza_id' => $h['pieza_id'], 'manifiesto_id' => $h['manifiesto_id'] ?? null,
            'dispositivo_id' => $h['dispositivo_id'] ?? null,
            'sucursal_id' => $h['sucursal_id'], 'detalle' => $h['detalle'],
            'responsable_id' => $regla->responsable_id, 'estado' => $regla->responsable_id ? 'EN_GESTION' : 'ABIERTA',
            'detectada_en' => now(),
        ]);
        $this->avisar[$regla->id][] = $excepcion;

        return 'nuevas';
    }

    /** Cierra las abiertas del tipo que ya no se cumplen. @return int cuántas */
    private function cerrarResueltas(string $tipo): int
    {
        // Volvió a tener actividad (lectura o evento) después de detectada → apareció.
        $conActividad = 'exists (select 1 from evento_tracking e where e.pieza_id = excepcion.pieza_id and e.ocurrido_en > excepcion.detectada_en)
            or exists (select 1 from lectura l where l.pieza_id = excepcion.pieza_id and l.resultado = \'OK\' and l.leido_en > excepcion.detectada_en)';
        $guiaFinal = "exists (select 1 from guia g where g.id = excepcion.guia_id and g.estado in ('ENT', 'ANU', 'DEV'))";

        [$condicion, $resolucion, $nota] = match ($tipo) {
            'SIN_LECTURA', 'FALTANTE_MANIFIESTO' => ["({$conActividad})", 'ENCONTRADA', 'la pieza volvió a leerse'],
            'RIESGO_SLA' => [$guiaFinal, null, 'la guía se cerró'],
            'SIN_SINCRONIZAR' => ["exists (select 1 from dispositivo d where d.id = excepcion.dispositivo_id and (d.estado <> 'ACTIVO'
                or d.ultima_sincronizacion_en > excepcion.detectada_en
                or not exists (select 1 from jornada j where j.user_id = d.user_id and j.estado = 'ABIERTA' and j.fecha = ?::date)))",
                'ENCONTRADA', 'el celular volvió a sincronizar o terminó la jornada'],
            'CAMBIO_NO_APLICADO' => ["not exists (select 1 from solicitud_cambio_entrega s where s.guia_id = excepcion.guia_id
                and s.estado in ('PENDIENTE_APROBACION', 'PENDIENTE_PAGO')) or {$guiaFinal}", null, 'el cambio se resolvió'],
            default => [null, null, null], // FUERA_SECUENCIA, SOBRANTE, DANO: las cierra una persona.
        };
        if (! $condicion) {
            return 0;
        }

        $extra = $tipo === 'SIN_SINCRONIZAR' ? [Calendario::hoy()] : [];

        return DB::update("update excepcion set estado = 'CERRADA', resolucion = ?, cerrada_en = ?,
                detalle = coalesce(detalle || ' ', '') || ?
            where tipo = ? and estado <> 'CERRADA' and ({$condicion})", [$resolucion, now(), "[Cerrada sola: {$nota}.]", $tipo, ...$extra]);
    }

    // ---- Aviso -----------------------------------------------------------------------------

    private function notificar(): void
    {
        if (! $this->avisar) {
            return;
        }
        $reglas = ReglaExcepcion::whereKey(array_keys($this->avisar))->whereNotNull('rol_notificar')->get();
        /** @var array<int, Collection> $porUsuario */
        $porUsuario = [];
        foreach ($reglas as $regla) {
            foreach (User::conRol($regla->rol_notificar)->where('is_active', true)->whereNotNull('email')->get() as $user) {
                $porUsuario[$user->id] ??= collect();
                $porUsuario[$user->id] = $porUsuario[$user->id]->merge($this->avisar[$regla->id]);
            }
        }
        foreach ($porUsuario as $userId => $excepciones) {
            $user = User::find($userId);
            Mail::to($user->email)->queue(new ExcepcionesDetectadas((string) (tenant('name') ?? config('app.name')), $excepciones->unique('id')->values()->all()));
        }
    }
}
