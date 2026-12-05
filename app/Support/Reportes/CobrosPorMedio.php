<?php

namespace App\Support\Reportes;

use Illuminate\Support\Facades\DB;

class CobrosPorMedio extends Reporte
{
    public function clave(): string
    {
        return 'cobros-por-medio';
    }

    public function nombre(): string
    {
        return 'Cobros por medio';
    }

    public function descripcion(): string
    {
        return 'Pagos confirmados del período (fletes, contra entrega, abonos, almacenaje de custodia) con su medio de pago.';
    }

    public function reglas(): array
    {
        return [
            'sucursal_id' => ['sometimes', 'integer'],
            'medio' => ['sometimes', 'in:EFECTIVO,QR,TRANSFERENCIA,TARJETA,CUPON,SALDO_FAVOR'],
            'concepto' => ['sometimes', 'in:FLETE,COD,ABONO_CC,ALMACENAJE,VENTA_CUPON,DEVOLUCION,CAMBIO_ENTREGA'],
        ];
    }

    public function columnas(): array
    {
        return [
            'fecha' => 'Fecha', 'concepto' => 'Concepto', 'medio' => 'Medio', 'importe' => 'Importe (Bs)', 'referencia' => 'Referencia',
            'guia' => 'Guía', 'cliente' => 'Cliente', 'sucursal' => 'Sucursal', 'cobrado_por' => 'Cobrado por', 'conciliado' => 'QR conciliado',
        ];
    }

    public function filas(array $f): iterable
    {
        foreach ($this->consulta($f)->orderBy('pago.pagado_en')->cursor() as $r) {
            yield [
                'fecha' => $this->fecha($r->pagado_en), 'concepto' => $r->concepto, 'medio' => $r->medio, 'importe' => (float) $r->importe,
                'referencia' => $r->referencia_externa, 'guia' => $r->guia, 'cliente' => $r->cliente, 'sucursal' => $r->sucursal,
                'cobrado_por' => $r->cobrado_por, 'conciliado' => $r->medio === 'QR' ? ($r->conciliado_en ? 'Sí' : 'No') : null,
            ];
        }
    }

    public function resumen(array $f): array
    {
        return [
            'por_medio' => $this->consulta($f)->reorder()->groupBy('pago.medio')->select(DB::raw('pago.medio, count(*) as n, sum(pago.importe) as total'))
                ->orderBy('pago.medio')->get()->map(fn ($r) => ['medio' => $r->medio, 'cobros' => (int) $r->n, 'total' => round((float) $r->total, 2)])->all(),
        ];
    }

    private function consulta(array $f)
    {
        [$desde, $hasta] = $this->rango($f);

        return DB::table('pago')
            ->leftJoin('guia', 'guia.id', '=', 'pago.guia_id')
            ->leftJoin('cliente', 'cliente.id', '=', 'pago.cliente_id')
            ->leftJoin('branches', 'branches.id', '=', 'pago.sucursal_id')
            ->leftJoin('users', 'users.id', '=', 'pago.cobrado_por')
            ->where('pago.estado', 'CONFIRMADO')
            ->where('pago.pagado_en', '>=', $desde)->where('pago.pagado_en', '<', $hasta)
            ->when($f['sucursal_id'] ?? null, fn ($q, $id) => $q->where('pago.sucursal_id', $id))
            ->when($f['medio'] ?? null, fn ($q, $m) => $q->where('pago.medio', $m))
            ->when($f['concepto'] ?? null, fn ($q, $c) => $q->where('pago.concepto', $c))
            ->select('pago.pagado_en', 'pago.concepto', 'pago.medio', 'pago.importe', 'pago.referencia_externa', 'pago.conciliado_en',
                'guia.numero as guia', 'cliente.nombre as cliente', 'branches.name as sucursal', 'users.name as cobrado_por');
    }
}
