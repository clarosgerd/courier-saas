<?php

namespace App\Support\Reportes;

use Illuminate\Support\Facades\DB;

class EnviosPorPeriodo extends Reporte
{
    public function clave(): string
    {
        return 'envios-periodo';
    }

    public function nombre(): string
    {
        return 'Envíos por período';
    }

    public function descripcion(): string
    {
        return 'Guías creadas en el período con cliente, ruta, servicio, estado e importe.';
    }

    public function reglas(): array
    {
        return [
            'sucursal_id' => ['sometimes', 'integer'],
            'cliente_id' => ['sometimes', 'integer'],
            'servicio_id' => ['sometimes', 'integer'],
            'estado' => ['sometimes', 'string', 'max:3'],
        ];
    }

    public function columnas(): array
    {
        return [
            'numero' => 'Guía', 'fecha' => 'Fecha', 'cliente' => 'Cliente', 'servicio' => 'Servicio', 'origen' => 'Origen',
            'destino' => 'Destino', 'estado' => 'Estado', 'modalidad_pago' => 'Modalidad', 'piezas' => 'Piezas',
            'peso_kg' => 'Peso tarifable (kg)', 'total' => 'Total (Bs)',
        ];
    }

    public function filas(array $f): iterable
    {
        foreach ($this->consulta($f)->orderBy('guia.created_at')->cursor() as $r) {
            yield [
                'numero' => $r->numero, 'fecha' => $this->fecha($r->created_at), 'cliente' => $r->cliente, 'servicio' => $r->servicio,
                'origen' => $r->origen, 'destino' => $r->destino, 'estado' => $r->estado, 'modalidad_pago' => $r->modalidad_pago,
                'piezas' => (int) $r->total_piezas, 'peso_kg' => $r->peso_tarifable_kg !== null ? (float) $r->peso_tarifable_kg : null,
                'total' => (float) $r->importe_total,
            ];
        }
    }

    public function resumen(array $f): array
    {
        $t = $this->consulta($f)->select(DB::raw('count(*) as envios, coalesce(sum(guia.importe_total), 0) as total'))->first();

        return ['envios' => (int) $t->envios, 'total' => round((float) $t->total, 2)];
    }

    private function consulta(array $f)
    {
        [$desde, $hasta] = $this->rango($f);

        return DB::table('guia')
            ->leftJoin('cliente', 'cliente.id', '=', 'guia.cliente_id')
            ->leftJoin('servicio', 'servicio.id', '=', 'guia.servicio_id')
            ->leftJoin('ciudad as co', 'co.id', '=', 'guia.ciudad_origen_id')
            ->leftJoin('ciudad as cd', 'cd.id', '=', 'guia.ciudad_destino_id')
            ->where('guia.created_at', '>=', $desde)->where('guia.created_at', '<', $hasta)
            ->when($f['sucursal_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w->where('guia.sucursal_origen_id', $id)->orWhere('guia.sucursal_destino_id', $id)))
            ->when($f['cliente_id'] ?? null, fn ($q, $id) => $q->where('guia.cliente_id', $id))
            ->when($f['servicio_id'] ?? null, fn ($q, $id) => $q->where('guia.servicio_id', $id))
            ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('guia.estado', $e))
            ->select('guia.numero', 'guia.created_at', 'cliente.nombre as cliente', 'servicio.nombre as servicio', 'co.nombre as origen',
                'cd.nombre as destino', 'guia.estado', 'guia.modalidad_pago', 'guia.total_piezas', 'guia.peso_tarifable_kg', 'guia.importe_total');
    }
}
