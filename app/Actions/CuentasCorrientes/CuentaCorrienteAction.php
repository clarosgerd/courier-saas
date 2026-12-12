<?php

namespace App\Actions\CuentasCorrientes;

use App\Jobs\EnviarFacturaErp;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\LiquidacionCod;
use App\Models\Pago;
use App\Models\User;
use App\Support\Calendario\Calendario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-12 Cuentas corrientes y cortes.
 *
 * `cuenta_corriente_mov`: importe positivo = deuda (CARGO), negativo = abono (ABONO), y AJUSTE en
 * cualquiera de los dos sentidos. Los cargos los genera el mostrador al admitir a CREDITO (uno por
 * guía, sin factura todavía).
 *
 * Corte mensual (documento guía: "un corte por cliente con todas sus guías del período"): agrupa
 * los cargos del mes sin factura en UNA factura AGRUPADA por cliente, la manda a ERPbo por la cola
 * de siempre (`EnviarFacturaErp`) y fija el vencimiento de esos cargos en fin de período + días
 * de crédito del cliente.
 */
class CuentaCorrienteAction
{
    /** @return array{saldo: float, vencido: float, dias_mora: int, ultimo_pago: ?string} */
    public function estado(Cliente $cliente): array
    {
        $movs = CuentaCorrienteMov::where('cliente_id', $cliente->id)->get(['tipo', 'importe', 'vence_en', 'fecha']);
        $saldo = round((float) $movs->sum('importe'), 2);
        $hoy = Calendario::dia();

        // Vencido: cargos con vencimiento pasado menos todo lo abonado (FIFO aproximado).
        $cargosVencidos = $movs->filter(fn ($m) => $m->importe > 0 && $m->vence_en && $m->vence_en->lt($hoy));
        $abonado = (float) -$movs->where('importe', '<', 0)->sum('importe');
        $vencido = round(max(0, (float) $cargosVencidos->sum('importe') - $abonado), 2);

        // Días de mora: desde el vencimiento del cargo vencido más viejo que el abonado no alcanzó a cubrir.
        $diasMora = 0;
        if ($vencido > 0) {
            $cubierto = $abonado;
            foreach ($cargosVencidos->sortBy('vence_en') as $cargo) {
                if ($cubierto >= (float) $cargo->importe) {
                    $cubierto -= (float) $cargo->importe;

                    continue;
                }
                $diasMora = (int) $cargo->vence_en->diffInDays($hoy);
                break;
            }
        }

        $ultimoPago = $movs->where('tipo', 'ABONO')->sortByDesc('fecha')->first()?->fecha;

        return ['saldo' => $saldo, 'vencido' => $vencido, 'dias_mora' => $diasMora, 'ultimo_pago' => $ultimoPago?->toIso8601String()];
    }

    /** Abono (pago del cliente a su cuenta): queda el pago y el movimiento negativo. */
    public function abonar(Cliente $cliente, array $d, User $actor): CuentaCorrienteMov
    {
        return DB::transaction(function () use ($cliente, $d, $actor) {
            $pago = Pago::create([
                'cliente_id' => $cliente->id, 'concepto' => 'ABONO_CC', 'medio' => $d['medio'], 'importe' => $d['importe'],
                'estado' => 'CONFIRMADO', 'referencia_externa' => $d['referencia'] ?? null,
                'cobrado_por' => $actor->id, 'sucursal_id' => $d['sucursal_id'] ?? null, 'pagado_en' => now(),
            ]);

            return CuentaCorrienteMov::create([
                'cliente_id' => $cliente->id, 'tipo' => 'ABONO', 'pago_id' => $pago->id, 'importe' => -abs((float) $d['importe']),
                'descripcion' => $d['descripcion'] ?? 'Pago '.strtolower($d['medio']).($pago->referencia_externa ? " {$pago->referencia_externa}" : ''),
                'fecha' => now(), 'created_by' => $actor->id,
            ]);
        });
    }

    public function ajustar(Cliente $cliente, float $importe, string $descripcion, User $actor): CuentaCorrienteMov
    {
        return CuentaCorrienteMov::create([
            'cliente_id' => $cliente->id, 'tipo' => 'AJUSTE', 'importe' => $importe, 'descripcion' => $descripcion,
            'fecha' => now(), 'created_by' => $actor->id,
        ]);
    }

    /** Compensa una liquidación COD APROBADA del mismo cliente contra su deuda (puede dejar saldo a favor). */
    public function compensar(Cliente $cliente, LiquidacionCod $liquidacion, User $actor): CuentaCorrienteMov
    {
        if ($liquidacion->cliente_id !== $cliente->id) {
            throw ValidationException::withMessages(['liquidacion_id' => 'La liquidación es de otro cliente.']);
        }
        if ($liquidacion->estado !== 'APROBADA') {
            throw ValidationException::withMessages(['liquidacion_id' => 'Solo se compensa una liquidación aprobada (sin pagar).']);
        }

        return DB::transaction(function () use ($cliente, $liquidacion, $actor) {
            $mov = CuentaCorrienteMov::create([
                'cliente_id' => $cliente->id, 'tipo' => 'ABONO', 'importe' => -abs((float) $liquidacion->neto),
                'descripcion' => "Compensación liquidación COD #{$liquidacion->id}", 'fecha' => now(), 'created_by' => $actor->id,
            ]);
            $liquidacion->update([
                'estado' => 'PAGADA', 'pagada_en' => now(), 'pagada_por' => $actor->id,
                'medio_pago' => 'COMPENSACION', 'comprobante' => "CC-MOV-{$mov->id}",
            ]);

            return $mov;
        });
    }

    // ---- Corte mensual ---------------------------------------------------------------------

    /** @return array{0: Carbon, 1: Carbon} primer y último día del período "YYYY-MM" */
    public function periodo(string $periodo): array
    {
        $desde = Carbon::createFromFormat('Y-m-d', "{$periodo}-01")->startOfDay();

        return [$desde, $desde->copy()->endOfMonth()->startOfDay()];
    }

    /** Cargos del período sin factura, agrupados por cliente. */
    public function previsualizar(string $periodo): Collection
    {
        [$desde, $hasta] = $this->periodo($periodo);

        return CuentaCorrienteMov::with(['cliente:id,codigo,nombre,razon_social,nit,nro_documento,tipo_persona,dias_credito', 'guia:id,numero'])
            ->where('tipo', 'CARGO')->whereNull('factura_id')->whereNotNull('guia_id')
            ->where('fecha', '>=', $desde)->where('fecha', '<', $hasta->copy()->addDay())
            ->orderBy('fecha')->get()
            ->groupBy('cliente_id');
    }

    /** @return Collection<int, Factura> una factura agrupada por cliente */
    public function generarCortes(string $periodo, User $actor): Collection
    {
        [, $hasta] = $this->periodo($periodo);

        return DB::transaction(function () use ($periodo, $hasta, $actor) {
            $porCliente = $this->previsualizar($periodo);
            if ($porCliente->isEmpty()) {
                throw ValidationException::withMessages(['periodo' => 'No hay cargos sin facturar en ese período.']);
            }

            return $porCliente->map(function (Collection $cargos) use ($periodo, $hasta, $actor) {
                $cliente = $cargos->first()->cliente;
                $total = round((float) $cargos->sum('importe'), 2);

                $factura = Factura::create([
                    'cliente_id' => $cliente->id,
                    'nit_ci' => ($cliente->tipo_persona === 'CORPORATIVO' ? $cliente->nit : $cliente->nro_documento) ?: '0',
                    'razon_social' => $cliente->razon_social ?: $cliente->nombre,
                    'tipo' => 'AGRUPADA', 'periodo' => "{$periodo}-01", 'importe_total' => $total,
                    'estado' => 'PENDIENTE', 'created_by' => $actor->id, 'medio_pago' => 'CREDITO',
                ]);
                $factura->guias()->attach($cargos->mapWithKeys(fn ($c) => [$c->guia_id => ['importe' => $c->importe]])->all());

                CuentaCorrienteMov::whereIn('id', $cargos->pluck('id'))->update([
                    'factura_id' => $factura->id,
                    'vence_en' => $hasta->copy()->addDays((int) $cliente->dias_credito)->toDateString(),
                ]);

                EnviarFacturaErp::dispatch($factura->id)->afterCommit();

                return $factura;
            })->values();
        });
    }
}
