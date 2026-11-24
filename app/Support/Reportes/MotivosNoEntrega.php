<?php

namespace App\Support\Reportes;

use Illuminate\Support\Facades\DB;

class MotivosNoEntrega extends Reporte
{
    public function clave(): string
    {
        return 'motivos-no-entrega';
    }

    public function nombre(): string
    {
        return 'Motivos de no entrega';
    }

    public function descripcion(): string
    {
        return 'Intentos de entrega fallidos del período con su motivo.';
    }

    public function reglas(): array
    {
        return ['sucursal_id' => ['sometimes', 'integer'], 'cliente_id' => ['sometimes', 'integer']];
    }

    public function columnas(): array
    {
        return [
            'fecha' => 'Fecha', 'numero' => 'Guía', 'cliente' => 'Cliente', 'motivo' => 'Motivo', 'modo' => 'Modo',
            'mensajero' => 'Mensajero', 'reprogramada_para' => 'Reprogramada para', 'observaciones' => 'Observaciones',
        ];
    }

    public function filas(array $f): iterable
    {
        foreach ($this->consulta($f)->orderBy('intento_entrega.ocurrido_en')->cursor() as $r) {
            yield [
                'fecha' => $this->fecha($r->ocurrido_en), 'numero' => $r->numero, 'cliente' => $r->cliente, 'motivo' => $r->motivo ?? 'Sin motivo',
                'modo' => $r->modo, 'mensajero' => $r->mensajero, 'reprogramada_para' => $r->reprogramada_para, 'observaciones' => $r->observaciones,
            ];
        }
    }

    public function resumen(array $f): array
    {
        return [
            'por_motivo' => $this->consulta($f)->reorder()->groupBy('motivo_no_entrega.descripcion')
                ->select(DB::raw("coalesce(motivo_no_entrega.descripcion, 'Sin motivo') as motivo, count(*) as n"))->orderByDesc('n')->get()
                ->map(fn ($r) => ['motivo' => $r->motivo, 'intentos' => (int) $r->n])->all(),
        ];
    }

    private function consulta(array $f)
    {
        [$desde, $hasta] = $this->rango($f);

        return DB::table('intento_entrega')
            ->join('guia', 'guia.id', '=', 'intento_entrega.guia_id')
            ->leftJoin('cliente', 'cliente.id', '=', 'guia.cliente_id')
            ->leftJoin('motivo_no_entrega', 'motivo_no_entrega.id', '=', 'intento_entrega.motivo_id')
            ->leftJoin('tarea', 'tarea.id', '=', 'intento_entrega.tarea_id')
            ->leftJoin('users', 'users.id', '=', 'tarea.user_id')
            ->where('intento_entrega.resultado', 'FALLIDO')
            ->where('intento_entrega.ocurrido_en', '>=', $desde)->where('intento_entrega.ocurrido_en', '<', $hasta)
            ->when($f['sucursal_id'] ?? null, fn ($q, $id) => $q->where('guia.sucursal_destino_id', $id))
            ->when($f['cliente_id'] ?? null, fn ($q, $id) => $q->where('guia.cliente_id', $id))
            ->select('intento_entrega.ocurrido_en', 'guia.numero', 'cliente.nombre as cliente', 'motivo_no_entrega.descripcion as motivo',
                'intento_entrega.modo', 'users.name as mensajero', 'intento_entrega.reprogramada_para', 'intento_entrega.observaciones');
    }
}
