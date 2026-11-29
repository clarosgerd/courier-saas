<?php

namespace App\Support\Air;

use App\Models\Guia;
use App\Models\Vuelo;
use Illuminate\Support\Facades\DB;

/** StageAIR: capacidad y ocupación de un vuelo (lo reservado y lo confirmado o embarcado). */
class VuelosAereos
{
    public const OCUPAN = ['RESERVADA', 'CONFIRMADA', 'EMBARCADA'];

    public static function resumen(Vuelo $v): array
    {
        $ocupacion = DB::table('vuelo_reserva')->where('vuelo_id', $v->id)->whereIn('estado', self::OCUPAN)
            ->selectRaw("coalesce(sum(peso_kg) filter (where estado = 'RESERVADA'), 0) as reservado_kg,
                coalesce(sum(peso_kg) filter (where estado in ('CONFIRMADA', 'EMBARCADA')), 0) as confirmado_kg,
                coalesce(sum(volumen_m3), 0) as m3, count(*) as awb")->first();
        $usado = round((float) $ocupacion->reservado_kg + (float) $ocupacion->confirmado_kg, 2);
        $cap = (float) $v->capacidad_kg;
        $hora = fn ($c) => $v->getRawOriginal($c) ? substr((string) $v->getRawOriginal($c), 0, 16) : null;
        $cierre = $v->getRawOriginal('cierre_carga');

        return [
            'id' => $v->id, 'numero_vuelo' => $v->numero_vuelo, 'fecha' => substr((string) $v->getRawOriginal('fecha'), 0, 10), 'estado' => $v->estado,
            'origen_id' => $v->origen_id, 'destino_id' => $v->destino_id,
            'ruta' => DB::table('branches')->where('id', $v->origen_id)->value('abreviatura').' → '.DB::table('branches')->where('id', $v->destino_id)->value('abreviatura'),
            'salida_prog' => $hora('salida_prog'), 'llegada_prog' => $hora('llegada_prog'), 'matricula' => $v->matricula,
            'capacidad_kg' => $cap, 'capacidad_m3' => $v->capacidad_m3 !== null ? (float) $v->capacidad_m3 : null,
            'reservado_kg' => round((float) $ocupacion->reservado_kg, 2), 'confirmado_kg' => round((float) $ocupacion->confirmado_kg, 2),
            'ocupado_m3' => round((float) $ocupacion->m3, 3), 'awb' => (int) $ocupacion->awb,
            'disponible_kg' => round(max(0, $cap - $usado), 2), 'ocupacion_pct' => $cap > 0 ? (int) round(100 * $usado / $cap) : 0,
            'cierre_carga' => $cierre ? substr((string) $cierre, 0, 16) : null,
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
