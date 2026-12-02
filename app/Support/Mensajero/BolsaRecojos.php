<?php

namespace App\Support\Mensajero;

use App\Models\SolicitudRecojo;
use App\Models\User;
use App\Support\Log\PosicionesMensajero;
use App\Support\Log\RecojosLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * StageMESSENGER · MSG-04 Bolsa de recojos: los recojos publicados de sus sucursales dentro del radio
 * de la empresa (`operacion.radio_bolsa_recojos_metros`) desde su última posición, del más cercano
 * al más lejano. Aceptar es a prueba de carreras: si otro mensajero lo tomó antes, 409
 * `YA_TOMADO`. Tope de recojos simultáneos: `operacion.limite_recojos_por_mensajero`.
 */
class BolsaRecojos
{
    public function __construct(private RecojosLog $recojos) {}

    /** @return list<int> sucursales donde trabaja (las asignadas y la de su jornada abierta) */
    public function sucursales(User $u): array
    {
        return $u->sucursales()->pluck('branches.id')
            ->merge(DB::table('jornada')->where('user_id', $u->id)->where('estado', 'ABIERTA')->pluck('sucursal_id'))
            ->unique()->values()->all();
    }

    public function listar(User $u): array
    {
        $pos = DB::selectOne('select ST_Y(ultima_posicion::geometry) as lat, ST_X(ultima_posicion::geometry) as lng from users where id = ?', [$u->id]);
        $conPosicion = $pos?->lat !== null;
        $radio = $this->recojos->radio();
        $hoy = now()->setTimezone('America/La_Paz')->toDateString();
        $filas = SolicitudRecojo::with(['cliente:id,nombre', 'guias:id,total_piezas'])
            ->whereIn('sucursal_id', $this->sucursales($u))->where('estado', 'PUBLICADA')
            ->whereRaw("(ventana_desde AT TIME ZONE 'America/La_Paz')::date <= ?", [$hoy])
            ->orderBy('ventana_desde')->limit(200)->get();
        $puntos = DB::table('direccion')->whereIn('id', $filas->pluck('direccion_id'))
            ->selectRaw('id, calle, numero, zona_barrio, ST_Y(punto::geometry) as lat, ST_X(punto::geometry) as lng')->get()->keyBy('id');

        $lista = $filas->map(function (SolicitudRecojo $r) use ($puntos, $pos, $conPosicion) {
            $d = $puntos[$r->direccion_id] ?? null;
            $m = $conPosicion && $d ? (int) round(PosicionesMensajero::metros((float) $pos->lat, (float) $pos->lng, (float) $d->lat, (float) $d->lng)) : null;

            return [
                'id' => $r->id, 'cliente' => $r->cliente?->nombre,
                'direccion' => $d ? trim($d->calle.' '.$d->numero) : null, 'zona' => $d?->zona_barrio,
                'lat' => $d ? (float) $d->lat : null, 'lng' => $d ? (float) $d->lng : null,
                /** Metros desde su última posición ("1,2 km"). */
                'distancia_m' => $m,
                'franja' => substr((string) $r->getRawOriginal('ventana_desde'), 11, 5).'–'.substr((string) $r->getRawOriginal('ventana_hasta'), 11, 5),
                'fecha' => substr((string) $r->getRawOriginal('ventana_desde'), 0, 10),
                'bultos' => $r->guias->isNotEmpty() ? (int) $r->guias->sum('total_piezas') : $r->piezas_estimadas,
                /** Chip "Guía asistida" (MSG-13). */
                'guia_asistida' => (bool) $r->guia_asistida,
                /** "hace 3 min" */
                'publicado_hace_min' => RecojosLog::minutosEnBolsa($r),
            ];
        })->filter(fn ($x) => ! $conPosicion || $x['distancia_m'] === null || $x['distancia_m'] <= $radio)
            ->sortBy(fn ($x) => [$x['distancia_m'] ?? PHP_INT_MAX, $x['fecha'].$x['franja']])->values();

        return [
            'posicion' => $conPosicion ? ['lat' => (float) $pos->lat, 'lng' => (float) $pos->lng] : null,
            'radio_metros' => $radio,
            'recojos' => $lista->all(),
            /** "Tienes 3 de 5 recojos simultáneos". */
            'contador' => $this->contador($u),
        ];
    }

    public function contador(User $u): array
    {
        $activos = $this->recojos->carga([$u->id])[$u->id] ?? 0;
        $limite = $this->recojos->limite();

        return ['activos' => $activos, 'limite' => $limite, 'texto' => "Tienes {$activos} de {$limite} recojos simultáneos"];
    }

    /** Aceptar un recojo de la bolsa: se suma a sus Recojos (tarea RECOJO, solicitud ACEPTADA). */
    public function aceptar(int $id, User $u): SolicitudRecojo
    {
        return DB::transaction(function () use ($id, $u) {
            $r = SolicitudRecojo::lockForUpdate()->findOrFail($id);
            if ($r->estado !== 'PUBLICADA') {
                abort(response()->json(['message' => 'Otro mensajero ya aceptó este recojo.', 'codigo' => 'YA_TOMADO'], 409));
            }
            if (! in_array($r->sucursal_id, $this->sucursales($u), true)) {
                abort(response()->json(['message' => 'Este recojo es de otra sucursal.', 'codigo' => 'OTRA_SUCURSAL'], 403));
            }
            $this->recojos->asignar($r, $u, $u);
            $r->update(['estado' => 'ACEPTADA', 'aceptada_en' => now()->format('Y-m-d H:i:s')]);

            return $r->fresh();
        });
    }

    /** Fecha del recojo para mostrar (La Paz). */
    public static function cuando(SolicitudRecojo $r): Carbon
    {
        return Carbon::parse(substr((string) $r->getRawOriginal('ventana_desde'), 0, 19), 'America/La_Paz');
    }
}
