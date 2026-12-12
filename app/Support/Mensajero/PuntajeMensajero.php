<?php

namespace App\Support\Mensajero;

use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * StageMESSENGER · MSG-17 Puntaje del mes.
 *
 * Puntos: entrega +10 (y +5 más si llegó dentro de su ventana), recojo +8, calificación de 5 estrellas
 * +5, de 4 +2, de 1 o 2 −5. Posición en el ranking de los mensajeros de su sucursal, entregas a tiempo
 * (las que tenían ventana), calificación promedio y las últimas con comentario. Mes de La Paz.
 */
class PuntajeMensajero
{
    public const PUNTOS = ['entrega' => 10, 'a_tiempo' => 5, 'recojo' => 8, 'estrella_5' => 5, 'estrella_4' => 2, 'estrella_baja' => -5];

    /** @return array{0: string, 1: string} rango del mes en hora de pared UTC (como escribe la app) */
    public static function rango(string $mes): array
    {
        $inicio = Carbon::parse("{$mes}-01", 'America/La_Paz')->startOfMonth();

        return [$inicio->copy()->utc()->format('Y-m-d H:i:s'), $inicio->copy()->addMonth()->utc()->format('Y-m-d H:i:s')];
    }

    /** @return array<int, array{entregas: int, a_tiempo: int, con_ventana: int, recojos: int, puntos: int, estrellas: float|null, calificaciones: int}> */
    public function porMensajero(array $userIds, string $mes): array
    {
        [$desde, $hasta] = self::rango($mes);
        // `atendida_en` es hora de pared UTC; la ventana, hora real: se pasa la primera a hora real para comparar.
        $tareas = DB::table('tarea')->whereIn('user_id', $userIds)->where('estado', 'COMPLETADA')->whereBetween('atendida_en', [$desde, $hasta])
            ->groupBy('user_id')
            ->selectRaw("user_id,
                count(*) filter (where tipo = 'ENTREGA') as entregas,
                count(*) filter (where tipo = 'RECOJO') as recojos,
                count(*) filter (where tipo = 'ENTREGA' and ventana_hasta is not null) as con_ventana,
                count(*) filter (where tipo = 'ENTREGA' and ventana_hasta is not null
                    and ((atendida_en AT TIME ZONE 'America/La_Paz') AT TIME ZONE 'UTC') <= ventana_hasta) as a_tiempo")
            ->get()->keyBy('user_id');
        $cal = DB::table('calificacion')->whereIn('user_id', $userIds)->whereBetween('created_at', [$desde, $hasta])->groupBy('user_id')
            ->selectRaw('user_id, avg(estrellas) as prom, count(*) as n, count(*) filter (where estrellas = 5) as e5, count(*) filter (where estrellas = 4) as e4,
                count(*) filter (where estrellas <= 2) as baja')
            ->get()->keyBy('user_id');

        $r = [];
        foreach ($userIds as $id) {
            $t = $tareas[$id] ?? null;
            $c = $cal[$id] ?? null;
            $p = self::PUNTOS;
            $puntos = (int) ($t?->entregas ?? 0) * $p['entrega'] + (int) ($t?->a_tiempo ?? 0) * $p['a_tiempo'] + (int) ($t?->recojos ?? 0) * $p['recojo']
                + (int) ($c?->e5 ?? 0) * $p['estrella_5'] + (int) ($c?->e4 ?? 0) * $p['estrella_4'] + (int) ($c?->baja ?? 0) * $p['estrella_baja'];
            $r[$id] = [
                'entregas' => (int) ($t?->entregas ?? 0), 'a_tiempo' => (int) ($t?->a_tiempo ?? 0), 'con_ventana' => (int) ($t?->con_ventana ?? 0),
                'recojos' => (int) ($t?->recojos ?? 0), 'puntos' => $puntos,
                'estrellas' => $c ? round((float) $c->prom, 2) : null, 'calificaciones' => (int) ($c?->n ?? 0),
            ];
        }

        return $r;
    }

    public function delMensajero(User $u, string $mes): array
    {
        // Compañeros: los mensajeros activos de sus sucursales.
        $sucursales = $u->sucursales()->pluck('branches.id')->merge(DB::table('jornada')->where('user_id', $u->id)->latest('id')->limit(1)->pluck('sucursal_id'))->unique();
        $pares = User::where('role', 'mensajero')->where('is_active', true)
            ->where(fn ($q) => $q->whereHas('sucursales', fn ($b) => $b->whereIn('branches.id', $sucursales))->orWhere('id', $u->id))->pluck('id')->all();
        $todos = $this->porMensajero($pares, $mes);
        $ranking = collect($todos)->sortByDesc('puntos')->keys()->values();
        $mio = $todos[$u->id];
        [$desde, $hasta] = self::rango($mes);

        return [
            'mes' => $mes,
            'puntos' => $mio['puntos'],
            /** Posición en el ranking de la sucursal (1 = el primero) y de cuántos. */
            'ranking' => ['posicion' => $ranking->search($u->id) + 1, 'de' => $ranking->count()],
            'entregas' => $mio['entregas'], 'recojos' => $mio['recojos'],
            'a_tiempo_pct' => $mio['con_ventana'] ? (int) round(100 * $mio['a_tiempo'] / $mio['con_ventana']) : null,
            'calificacion' => ['promedio' => $mio['estrellas'], 'cantidad' => $mio['calificaciones']],
            'ultimas_calificaciones' => DB::table('calificacion')->join('guia', 'guia.id', '=', 'calificacion.guia_id')->where('calificacion.user_id', $u->id)
                ->whereBetween('calificacion.created_at', [$desde, $hasta])->orderByDesc('calificacion.created_at')->limit(5)
                ->get(['calificacion.estrellas', 'calificacion.comentario', 'calificacion.origen', 'calificacion.created_at', 'guia.numero as guia'])
                ->map(fn ($c) => ['estrellas' => (int) $c->estrellas, 'comentario' => $c->comentario, 'origen' => $c->origen, 'guia' => $c->guia,
                    'fecha' => Calendario::local($c->created_at, 'Y-m-d')])->all(),
            'reglas' => self::PUNTOS,
        ];
    }
}
