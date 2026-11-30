<?php

namespace App\Support\Air;

use App\Models\Guia;
use App\Models\Vuelo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * StageAIR: capacidad y ocupación de un vuelo (lo reservado y lo confirmado o embarcado).
 *
 * Horarios: la API recibe fecha y hora local de Bolivia ("2026-12-01 20:00") o ISO 8601 con zona,
 * se guardan como hora UTC (la convención de la app para comparar con `now()`) y salen en ISO UTC
 * ("2026-12-02T00:00:00Z").
 */
class VuelosAereos
{
    public const OCUPAN = ['RESERVADA', 'CONFIRMADA', 'EMBARCADA'];

    public const ZONA = 'America/La_Paz';

    /** Hora recibida (local de Bolivia si no trae zona) → hora UTC para guardar. */
    public static function aUtc(?string $valor): ?string
    {
        return $valor === null || $valor === '' ? null : Carbon::parse($valor, self::ZONA)->utc()->format('Y-m-d H:i:s');
    }

    /** Fecha local (Bolivia) de una hora recibida. */
    public static function fechaLocal(string $valor): string
    {
        return Carbon::parse($valor, self::ZONA)->setTimezone(self::ZONA)->toDateString();
    }

    /** Columna horaria del vuelo en ISO UTC. */
    public static function iso(Vuelo $v, string $columna): ?string
    {
        $raw = $v->getRawOriginal($columna) ?? $v->getAttributes()[$columna] ?? null;

        return $raw ? str_replace(' ', 'T', substr((string) $raw, 0, 19)).'Z' : null;
    }

    public static function resumen(Vuelo $v): array
    {
        $ocupacion = DB::table('vuelo_reserva')->where('vuelo_id', $v->id)->whereIn('estado', self::OCUPAN)
            ->selectRaw("coalesce(sum(peso_kg) filter (where estado = 'RESERVADA'), 0) as reservado_kg,
                coalesce(sum(peso_kg) filter (where estado in ('CONFIRMADA', 'EMBARCADA')), 0) as confirmado_kg,
                coalesce(sum(volumen_m3), 0) as m3, count(*) as awb")->first();
        $usado = round((float) $ocupacion->reservado_kg + (float) $ocupacion->confirmado_kg, 2);
        $cap = (float) $v->capacidad_kg;
        $capM3 = $v->capacidad_m3 !== null ? (float) $v->capacidad_m3 : null;
        $m3 = round((float) $ocupacion->m3, 3);
        $cierre = $v->getRawOriginal('cierre_carga');

        return [
            'id' => $v->id, 'numero_vuelo' => $v->numero_vuelo, 'fecha' => substr((string) $v->getRawOriginal('fecha'), 0, 10), 'estado' => $v->estado,
            'origen_id' => $v->origen_id, 'destino_id' => $v->destino_id,
            'ruta' => DB::table('branches')->where('id', $v->origen_id)->value('abreviatura').' → '.DB::table('branches')->where('id', $v->destino_id)->value('abreviatura'),
            'salida_prog' => self::iso($v, 'salida_prog'), 'llegada_prog' => self::iso($v, 'llegada_prog'),
            'salida_real' => self::iso($v, 'salida_real'), 'llegada_real' => self::iso($v, 'llegada_real'), 'matricula' => $v->matricula,
            'capacidad_kg' => $cap, 'capacidad_m3' => $capM3,
            'reservado_kg' => round((float) $ocupacion->reservado_kg, 2), 'confirmado_kg' => round((float) $ocupacion->confirmado_kg, 2),
            'ocupado_m3' => $m3, 'awb' => (int) $ocupacion->awb,
            'disponible_kg' => round(max(0, $cap - $usado), 2), 'ocupacion_pct' => $cap > 0 ? (int) round(100 * $usado / $cap) : 0,
            'ocupacion_m3_pct' => $capM3 ? (int) round(100 * $m3 / $capM3) : null,
            /** Kilos por encima de la capacidad (0 si entra todo): alerta roja. */
            'exceso_kg' => round(max(0, $usado - $cap), 2),
            'cierre_carga' => self::iso($v, 'cierre_carga'),
            /** Para la cuenta regresiva (negativo = ya cerró). */
            'minutos_para_cierre' => $cierre ? (int) floor((strtotime(substr((string) $cierre, 0, 19)) - strtotime(now()->format('Y-m-d H:i:s'))) / 60) : null,
        ];
    }

    public static function volumen(Guia $g): ?float
    {
        $m3 = (float) DB::table('pieza')->where('guia_id', $g->id)->selectRaw('coalesce(sum(largo_cm * ancho_cm * alto_cm), 0) / 1000000.0 as m3')->value('m3');

        return $m3 > 0 ? round($m3, 3) : null;
    }
}
