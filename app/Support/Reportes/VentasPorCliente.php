<?php

namespace App\Support\Reportes;

use Illuminate\Support\Facades\DB;

class VentasPorCliente extends Reporte
{
    public function clave(): string
    {
        return 'ventas-por-cliente';
    }

    public function nombre(): string
    {
        return 'Ventas por cliente';
    }

    public function descripcion(): string
    {
        return 'Envíos e importe por cliente en el período, abierto por modalidad de pago.';
    }

    public function reglas(): array
    {
        return ['sucursal_id' => ['sometimes', 'integer'], 'servicio_id' => ['sometimes', 'integer']];
    }

    public function columnas(): array
    {
        return [
            'codigo' => 'Código', 'cliente' => 'Cliente', 'envios' => 'Envíos', 'contado' => 'Contado (Bs)', 'credito' => 'Crédito (Bs)',
            'contra_entrega' => 'Contra entrega (Bs)', 'por_cobrar' => 'Por cobrar (Bs)', 'total' => 'Total (Bs)', 'ticket_promedio' => 'Ticket promedio (Bs)',
        ];
    }

    public function filas(array $f): iterable
    {
        foreach ($this->consulta($f)->orderByDesc('total')->get() as $r) {
            yield [
                'codigo' => $r->codigo, 'cliente' => $r->cliente, 'envios' => (int) $r->envios,
                'contado' => round((float) $r->contado, 2), 'credito' => round((float) $r->credito, 2),
                'contra_entrega' => round((float) $r->contra_entrega, 2), 'por_cobrar' => round((float) $r->por_cobrar, 2),
                'total' => round((float) $r->total, 2), 'ticket_promedio' => $r->envios > 0 ? round($r->total / $r->envios, 2) : null,
            ];
        }
    }

    public function resumen(array $f): array
    {
        $filas = collect($this->filas($f));

        return ['clientes' => $filas->count(), 'envios' => $filas->sum('envios'), 'total' => round($filas->sum('total'), 2)];
    }

    private function consulta(array $f)
    {
        [$desde, $hasta] = $this->rango($f);
        $suma = fn (string $modalidad) => "coalesce(sum(guia.importe_total) filter (where guia.modalidad_pago = '{$modalidad}'), 0)";

        return DB::table('guia')
            ->join('cliente', 'cliente.id', '=', 'guia.cliente_id')
            ->where('guia.estado', '<>', 'ANU')
            ->where('guia.created_at', '>=', $desde)->where('guia.created_at', '<', $hasta)
            ->when($f['sucursal_id'] ?? null, fn ($q, $id) => $q->where('guia.sucursal_origen_id', $id))
            ->when($f['servicio_id'] ?? null, fn ($q, $id) => $q->where('guia.servicio_id', $id))
            ->groupBy('cliente.id', 'cliente.codigo', 'cliente.nombre')
            ->selectRaw("cliente.codigo, cliente.nombre as cliente, count(*) as envios,
                {$suma('PREPAGO')} as contado, {$suma('CREDITO')} as credito, {$suma('COD')} as contra_entrega, {$suma('COLLECT')} as por_cobrar,
                coalesce(sum(guia.importe_total), 0) as total");
    }
}
