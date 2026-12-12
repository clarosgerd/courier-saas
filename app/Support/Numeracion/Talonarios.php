<?php

namespace App\Support\Numeracion;

use App\Models\RangoNumeracion;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-26 Talonarios y agencias.
 *
 * Talonario: un rango de guías prenumeradas impreso en media carta (número y código ya impresos) que
 * se entrega a una sucursal o agencia, con su responsable. El sistema propone el siguiente rango
 * libre y avisa si se superpone (con otro talonario, con la banda de un celular o con números ya
 * entregados). La numeración automática lo saltea; solo esa sucursal usa sus números, y no si está
 * anulado. Agencias: comisión (porcentaje y/o monto por guía, con vigencia) y el reporte mensual,
 * que paga solo las guías registradas en el sistema antes de despachar.
 */
class Talonarios
{
    public const CANALES = ['MOSTRADOR', 'MOSTRADOR_MOVIL', 'TALONARIO', 'IMPORTACION', 'WEB', 'APP', 'API', 'CALLCENTER', 'REGULARIZACION'];

    /** El siguiente rango libre de `cantidad` guías. */
    public function propuesta(int $cantidad): array
    {
        $desde = 1 + max(
            (int) RangoNumeracion::where('tipo', 'GUIA')->where('talonario', true)->max('hasta'),
            (int) DB::table('guia')->where('tipo', 'COURRIER')->max('numero'),
            (int) RangoNumeracion::where('tipo', 'GUIA')->where('talonario', false)->whereNull('dispositivo_id')->where('activo', true)->max(DB::raw('siguiente - 1')),
        );
        // Que no caiga sobre la banda de un celular ni sobre otro talonario.
        while ($choca = $this->choque($desde, $desde + $cantidad - 1)) {
            $desde = $choca->hasta + 1;
        }

        return ['desde' => $desde, 'hasta' => $desde + $cantidad - 1, 'cantidad' => $cantidad];
    }

    public function crear(array $d, User $u): RangoNumeracion
    {
        return DB::transaction(function () use ($d, $u) {
            DB::statement('LOCK TABLE rango_numeracion IN SHARE ROW EXCLUSIVE MODE');
            $desde = (int) ($d['desde'] ?? $this->propuesta((int) $d['cantidad'])['desde']);
            $hasta = $desde + (int) $d['cantidad'] - 1;
            if ($choca = $this->choque($desde, $hasta)) {
                throw ValidationException::withMessages(['desde' => 'Se superpone con '.($choca->talonario ? 'el talonario' : 'la banda del celular')." {$choca->desde} a {$choca->hasta}."]);
            }
            if ($usado = DB::table('guia')->where('tipo', 'COURRIER')->whereBetween('numero', [$desde, $hasta])->min('numero')) {
                throw ValidationException::withMessages(['desde' => "La guía {$usado} ya existe: el talonario no puede incluir números entregados."]);
            }
            if ($banda = RangoNumeracion::where('tipo', 'GUIA')->where('talonario', false)->whereNull('dispositivo_id')
                ->where('desde', '<=', $hasta)->where('hasta', '>=', $desde)->where('siguiente', '>', $desde)->first()) {
                throw ValidationException::withMessages(['desde' => 'La numeración automática ya entregó hasta el '.($banda->siguiente - 1).': el talonario tiene que empezar después.']);
            }

            return RangoNumeracion::create(['tipo' => 'GUIA', 'talonario' => true, 'sucursal_id' => $d['sucursal_id'], 'desde' => $desde, 'hasta' => $hasta,
                'siguiente' => $desde, 'activo' => true, 'entregado_a' => $d['entregado_a'], 'entregado_en' => now(), 'created_by' => $u->id]);
        });
    }

    public function anular(RangoNumeracion $t, string $motivo): RangoNumeracion
    {
        $t->activo ?: throw ValidationException::withMessages(['talonario' => 'El talonario ya está anulado.']);
        $t->update(['activo' => false, 'motivo_anulacion' => $motivo]);

        return $t->fresh();
    }

    public function json(RangoNumeracion $t): array
    {
        $usados = DB::table('guia')->where('tipo', 'COURRIER')->whereBetween('numero', [$t->desde, $t->hasta])->count();
        $total = $t->hasta - $t->desde + 1;
        $sucursal = $t->sucursal_id ? DB::table('branches')->where('id', $t->sucursal_id)->first(['id', 'abreviatura', 'name', 'tipo']) : null;

        return [
            'id' => $t->id, 'sucursal' => $sucursal ? ['id' => $sucursal->id, 'abreviatura' => $sucursal->abreviatura, 'nombre' => $sucursal->name, 'tipo' => $sucursal->tipo] : null,
            'desde' => $t->desde, 'hasta' => $t->hasta, 'cantidad' => $total, 'entregado_a' => $t->entregado_a,
            'entregado_en' => $t->entregado_en ? substr((string) $t->getRawOriginal('entregado_en'), 0, 10) : null,
            'usados' => $usados, 'avance' => round($usados / max(1, $total), 3), 'impreso' => (bool) $t->impreso_en,
            'anulado' => ! $t->activo, 'motivo_anulacion' => $t->motivo_anulacion,
        ];
    }

    // ---- Agencias ----------------------------------------------------------------------------

    /** Nueva comisión desde una fecha: cierra la vigente el día anterior. */
    public function nuevaComision(int $sucursalId, array $d, User $u): object
    {
        DB::table('branches')->where('id', $sucursalId)->value('tipo') === 'AGENCIA'
            ?: throw ValidationException::withMessages(['sucursal' => 'La comisión es para sucursales de tipo agencia.']);

        return DB::transaction(function () use ($sucursalId, $d, $u) {
            $desde = $d['vigente_desde'];
            if (DB::table('comision_agencia')->where('sucursal_id', $sucursalId)->where('vigente_desde', '>=', $desde)->exists()) {
                throw ValidationException::withMessages(['vigente_desde' => 'Ya hay una comisión que empieza en esa fecha o después.']);
            }
            DB::table('comision_agencia')->where('sucursal_id', $sucursalId)->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $desde))
                ->update(['vigente_hasta' => date('Y-m-d', strtotime("{$desde} -1 day"))]);
            $id = DB::table('comision_agencia')->insertGetId(['sucursal_id' => $sucursalId, 'porcentaje' => $d['porcentaje'] ?? 0, 'monto_por_guia' => $d['monto_por_guia'] ?? 0,
                'vigente_desde' => $desde, 'vigente_hasta' => $d['vigente_hasta'] ?? null, 'created_by' => $u->id, 'created_at' => now()->format('Y-m-d H:i:s')]);

            return DB::table('comision_agencia')->find($id);
        });
    }

    /** Las agencias con su comisión vigente y el historial. */
    public function agencias(): Collection
    {
        $hoy = Calendario::hoy();

        return DB::table('branches')->where('tipo', 'AGENCIA')->orderBy('name')->get(['id', 'abreviatura', 'name', 'activa'])->map(function ($s) use ($hoy) {
            $comisiones = DB::table('comision_agencia')->where('sucursal_id', $s->id)->orderByDesc('vigente_desde')->get();
            $vigente = $comisiones->first(fn ($c) => $c->vigente_desde <= $hoy && ($c->vigente_hasta === null || $c->vigente_hasta >= $hoy));

            return ['id' => $s->id, 'abreviatura' => $s->abreviatura, 'nombre' => $s->name, 'activa' => (bool) $s->activa,
                'comision_vigente' => $vigente ? $this->comisionJson($vigente) : null, 'historial' => $comisiones->map(fn ($c) => $this->comisionJson($c))->values()];
        });
    }

    /**
     * Reporte mensual por agencia: guías registradas en origen, ventas y comisión (con la comisión
     * vigente el día de cada guía). Las anuladas no cuentan.
     */
    public function reporte(string $mes): array
    {
        [$desde, $hasta] = $this->mes($mes);
        $filas = DB::table('guia as g')->join('branches as s', 's.id', '=', 'g.sucursal_origen_id')->where('s.tipo', 'AGENCIA')
            ->leftJoin('comision_agencia as c', fn ($j) => $j->on('c.sucursal_id', '=', 'g.sucursal_origen_id')
                ->whereRaw(Calendario::diaSql('g.created_at').' >= c.vigente_desde')->whereRaw(Calendario::diaSql('g.created_at')." <= coalesce(c.vigente_hasta, 'infinity'::date)"))
            ->where('g.created_at', '>=', $desde)->where('g.created_at', '<', $hasta)->where('g.estado', '<>', 'ANU')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('bulto_sin_guia as b')->whereColumn('b.guia_id', 'g.id'))
            ->groupBy('s.id', 's.abreviatura', 's.name')->orderBy('s.name')
            ->selectRaw('s.id, s.abreviatura, s.name, count(*) as guias, coalesce(sum(g.importe_total), 0) as ventas,
                round(coalesce(sum(g.importe_total * coalesce(c.porcentaje, 0) / 100 + coalesce(c.monto_por_guia, 0)), 0), 2) as comision')->get();

        return ['mes' => $mes, 'nota' => 'La comisión se paga solo por guías registradas en el sistema antes de despachar.',
            'agencias' => $filas->map(fn ($f) => ['sucursal_id' => $f->id, 'abreviatura' => $f->abreviatura, 'nombre' => $f->name, 'guias' => (int) $f->guias,
                'ventas' => round((float) $f->ventas, 2), 'comision' => (float) $f->comision])->values(),
            'total_comision' => round((float) $filas->sum('comision'), 2)];
    }

    /**
     * Indicador del mes por sucursal: guías por canal y registro en origen. Los bultos que llegan sin
     * guía (LOG-21) restan del registro en origen.
     */
    public function indicador(string $mes): array
    {
        [$desde, $hasta] = $this->mes($mes);
        $porCanal = DB::table('guia')->where('tipo', 'COURRIER')->where('created_at', '>=', $desde)->where('created_at', '<', $hasta)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('bulto_sin_guia as b')->whereColumn('b.guia_id', 'guia.id'))
            ->selectRaw('sucursal_origen_id, canal, count(*) n')->groupBy('sucursal_origen_id', 'canal')->get()->groupBy('sucursal_origen_id');
        $sinGuia = DB::table('bulto_sin_guia')->where('detectado_en', '>=', $desde)->where('detectado_en', '<', $hasta)
            ->selectRaw('sucursal_origen_id, count(*) n')->groupBy('sucursal_origen_id')->pluck('n', 'sucursal_origen_id');

        $sucursales = DB::table('branches')->whereNotIn('tipo', ['WAREHOUSE'])->orderBy('name')->get(['id', 'abreviatura', 'name', 'tipo'])
            ->map(function ($s) use ($porCanal, $sinGuia) {
                $canales = collect($porCanal[$s->id] ?? [])->pluck('n', 'canal')->map(fn ($n) => (int) $n);
                $guias = (int) $canales->sum();
                $sg = (int) ($sinGuia[$s->id] ?? 0);

                return ['sucursal_id' => $s->id, 'abreviatura' => $s->abreviatura, 'nombre' => $s->name, 'tipo' => $s->tipo, 'guias' => $guias,
                    'por_canal' => ['mostrador_movil' => $canales['MOSTRADOR_MOVIL'] ?? 0, 'talonario' => $canales['TALONARIO'] ?? 0,
                        'importacion' => $canales['IMPORTACION'] ?? 0, 'otros' => $guias - ($canales['MOSTRADOR_MOVIL'] ?? 0) - ($canales['TALONARIO'] ?? 0) - ($canales['IMPORTACION'] ?? 0)],
                    'bultos_sin_guia' => $sg, 'registro_en_origen_pct' => $guias + $sg > 0 ? round(100 * $guias / ($guias + $sg), 1) : null];
            })->filter(fn ($s) => $s['guias'] + $s['bultos_sin_guia'] > 0)->values();

        return ['mes' => $mes, 'sucursales' => $sucursales];
    }

    private function comisionJson(object $c): array
    {
        return ['id' => $c->id, 'porcentaje' => (float) $c->porcentaje, 'monto_por_guia' => (float) $c->monto_por_guia,
            'vigente_desde' => substr((string) $c->vigente_desde, 0, 10), 'vigente_hasta' => $c->vigente_hasta ? substr((string) $c->vigente_hasta, 0, 10) : null];
    }

    /** Otro talonario o la banda de un celular que se cruce con el rango. */
    private function choque(int $desde, int $hasta): ?RangoNumeracion
    {
        return RangoNumeracion::where('tipo', 'GUIA')->where(fn ($q) => $q->where('talonario', true)->orWhereNotNull('dispositivo_id'))
            ->where('desde', '<=', $hasta)->where('hasta', '>=', $desde)->orderBy('desde')->first();
    }

    /** @return array{string, string} los bordes del mes de Bolivia como instantes UTC */
    private function mes(string $mes): array
    {
        return [Calendario::inicioDelDia("{$mes}-01")->format('Y-m-d H:i:s'), Calendario::inicioDelDia(date('Y-m-d', strtotime("{$mes}-01 +1 month")))->format('Y-m-d H:i:s')];
    }
}
