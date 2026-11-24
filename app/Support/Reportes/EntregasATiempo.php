<?php

namespace App\Support\Reportes;

use Illuminate\Support\Facades\DB;

class EntregasATiempo extends Reporte
{
    public function clave(): string
    {
        return 'entregas-a-tiempo';
    }

    public function nombre(): string
    {
        return 'Entregas a tiempo';
    }

    public function descripcion(): string
    {
        return 'Guías entregadas en el período contra las horas comprometidas de su servicio.';
    }

    public function reglas(): array
    {
        return ['sucursal_id' => ['sometimes', 'integer'], 'cliente_id' => ['sometimes', 'integer'], 'servicio_id' => ['sometimes', 'integer']];
    }

    public function columnas(): array
    {
        return [
            'numero' => 'Guía', 'cliente' => 'Cliente', 'servicio' => 'Servicio', 'sucursal' => 'Sucursal destino',
            'creada' => 'Creada', 'entregada' => 'Entregada', 'horas_compromiso' => 'Horas comprometidas',
            'horas_reales' => 'Horas reales', 'a_tiempo' => 'A tiempo', 'intentos' => 'Intentos fallidos',
        ];
    }

    public function filas(array $f): iterable
    {
        foreach ($this->consulta($f)->orderBy('guia.entregada_en')->cursor() as $r) {
            $horas = round((float) $r->horas_reales, 1);
            yield [
                'numero' => $r->numero, 'cliente' => $r->cliente, 'servicio' => $r->servicio, 'sucursal' => $r->sucursal,
                'creada' => $this->fecha($r->created_at), 'entregada' => $this->fecha($r->entregada_en),
                'horas_compromiso' => $r->horas_compromiso !== null ? (int) $r->horas_compromiso : null, 'horas_reales' => $horas,
                'a_tiempo' => $r->horas_compromiso === null ? 'Sin plazo' : ($horas <= (int) $r->horas_compromiso ? 'Sí' : 'No'),
                'intentos' => (int) $r->intentos_entrega,
            ];
        }
    }

    public function resumen(array $f): array
    {
        $t = $this->consulta($f)->select(DB::raw('count(*) filter (where servicio.horas_compromiso is not null) as medibles,
            count(*) filter (where guia.entregada_en <= guia.created_at + make_interval(hours => servicio.horas_compromiso)) as a_tiempo'))->first();

        return [
            'entregas_medibles' => (int) $t->medibles,
            'a_tiempo' => (int) $t->a_tiempo,
            'a_tiempo_pct' => $t->medibles > 0 ? round($t->a_tiempo * 100 / $t->medibles, 1) : null,
        ];
    }

    private function consulta(array $f)
    {
        [$desde, $hasta] = $this->rango($f);

        return DB::table('guia')
            ->leftJoin('servicio', 'servicio.id', '=', 'guia.servicio_id')
            ->leftJoin('cliente', 'cliente.id', '=', 'guia.cliente_id')
            ->leftJoin('branches', 'branches.id', '=', 'guia.sucursal_destino_id')
            ->where('guia.estado', 'ENT')->where('guia.entregada_en', '>=', $desde)->where('guia.entregada_en', '<', $hasta)
            ->when($f['sucursal_id'] ?? null, fn ($q, $id) => $q->where('guia.sucursal_destino_id', $id))
            ->when($f['cliente_id'] ?? null, fn ($q, $id) => $q->where('guia.cliente_id', $id))
            ->when($f['servicio_id'] ?? null, fn ($q, $id) => $q->where('guia.servicio_id', $id))
            ->selectRaw('guia.numero, cliente.nombre as cliente, servicio.nombre as servicio, coalesce(branches.abreviatura, branches.name) as sucursal,
                guia.created_at, guia.entregada_en, servicio.horas_compromiso, guia.intentos_entrega,
                extract(epoch from (guia.entregada_en - guia.created_at)) / 3600 as horas_reales');
    }
}
