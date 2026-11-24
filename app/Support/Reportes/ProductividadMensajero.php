<?php

namespace App\Support\Reportes;

use Illuminate\Support\Facades\DB;

/**
 * Por mensajero en el período: jornadas, entregas y recojos completados, fallidos, % de éxito, km,
 * calificación promedio y diferencia de caja (suma de sus arqueos; negativo = faltante).
 * Tareas y km por la fecha de la ruta / jornada.
 */
class ProductividadMensajero extends Reporte
{
    public function clave(): string
    {
        return 'productividad-mensajero';
    }

    public function nombre(): string
    {
        return 'Productividad por mensajero';
    }

    public function descripcion(): string
    {
        return 'Jornadas, entregas, recojos, fallidos, km, calificación y diferencia de caja por mensajero.';
    }

    public function reglas(): array
    {
        return ['sucursal_id' => ['sometimes', 'integer']];
    }

    public function columnas(): array
    {
        return [
            'mensajero' => 'Mensajero', 'jornadas' => 'Jornadas', 'entregas' => 'Entregas', 'recojos' => 'Recojos', 'fallidas' => 'Fallidas',
            'exito_pct' => 'Éxito (%)', 'km' => 'Km', 'calificacion' => 'Calificación', 'diferencia_caja' => 'Diferencia de caja (Bs)',
        ];
    }

    public function filas(array $f): iterable
    {
        [$desde, $hasta] = $this->rango($f);
        [$d, $h] = [$desde->toDateString(), $hasta->copy()->subDay()->toDateString()];
        $suc = $f['sucursal_id'] ?? null;

        $jornadas = DB::table('jornada')->whereBetween('fecha', [$d, $h])->when($suc, fn ($q) => $q->where('sucursal_id', $suc))
            ->groupBy('user_id')->selectRaw('user_id, count(*) as jornadas, coalesce(sum(km_fin - km_inicio) filter (where km_fin is not null and km_inicio is not null), 0) as km')
            ->get()->keyBy('user_id');
        $tareas = DB::table('tarea')->join('ruta', 'ruta.id', '=', 'tarea.ruta_id')->whereBetween('ruta.fecha', [$d, $h])
            ->when($suc, fn ($q) => $q->whereIn('ruta.jornada_id', fn ($s) => $s->select('id')->from('jornada')->where('sucursal_id', $suc)))
            ->groupBy('tarea.user_id')
            ->selectRaw("tarea.user_id,
                count(*) filter (where tarea.tipo = 'ENTREGA' and tarea.estado = 'COMPLETADA') as entregas,
                count(*) filter (where tarea.tipo = 'RECOJO' and tarea.estado = 'COMPLETADA') as recojos,
                count(*) filter (where tarea.estado = 'FALLIDA') as fallidas")
            ->get()->keyBy('user_id');
        $calificacion = DB::table('calificacion')->where('created_at', '>=', $desde)->where('created_at', '<', $hasta)->whereNotNull('user_id')
            ->groupBy('user_id')->selectRaw('user_id, avg(estrellas) as promedio')->pluck('promedio', 'user_id');
        $caja = DB::table('arqueo')->join('jornada', 'jornada.id', '=', 'arqueo.jornada_id')->whereBetween('jornada.fecha', [$d, $h])
            ->when($suc, fn ($q) => $q->where('jornada.sucursal_id', $suc))
            ->groupBy('arqueo.responsable_id')->selectRaw('arqueo.responsable_id, sum(arqueo.diferencia) as diferencia')->pluck('diferencia', 'responsable_id');

        $ids = collect($jornadas->keys())->merge($tareas->keys())->unique()->filter();
        $nombres = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');

        foreach ($ids->sortBy(fn ($id) => $nombres[$id] ?? '') as $id) {
            $t = $tareas[$id] ?? null;
            $ok = (int) ($t->entregas ?? 0) + (int) ($t->recojos ?? 0);
            $fallidas = (int) ($t->fallidas ?? 0);
            yield [
                'mensajero' => $nombres[$id] ?? "#{$id}",
                'jornadas' => (int) ($jornadas[$id]->jornadas ?? 0),
                'entregas' => (int) ($t->entregas ?? 0),
                'recojos' => (int) ($t->recojos ?? 0),
                'fallidas' => $fallidas,
                'exito_pct' => ($ok + $fallidas) > 0 ? round($ok * 100 / ($ok + $fallidas), 1) : null,
                'km' => (int) ($jornadas[$id]->km ?? 0),
                'calificacion' => isset($calificacion[$id]) ? round((float) $calificacion[$id], 2) : null,
                'diferencia_caja' => isset($caja[$id]) ? round((float) $caja[$id], 2) : null,
            ];
        }
    }
}
