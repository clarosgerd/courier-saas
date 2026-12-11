<?php

namespace App\Support\Pagos;

use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\User;
use App\Support\Calendario\Calendario;
use App\Support\Facturacion\NotasCredito;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saldo a favor del cliente: lo que su cuenta corriente le debe (saldo negativo), p. ej. lo que pagó
 * de más por una guía que después se dividió (LOG-17).
 *
 * - Usarlo para pagar el flete de un envío (mostrador o StageCLI): pago medio SALDO_FAVOR (no se
 *   factura de nuevo: ya se facturó cuando pagó de más) y un CARGO en la cuenta que lo consume.
 * - Devolverlo en efectivo desde la caja del mostrador: pago DEVOLUCION (negativo: sale de la caja)
 *   y un CARGO en la cuenta.
 *
 * En un cliente a crédito con deuda no hay saldo a favor: el ajuste ya le bajó la deuda.
 */
class SaldoFavor
{
    public static function disponible(int $clienteId): float
    {
        return max(0.0, round(-(float) CuentaCorrienteMov::where('cliente_id', $clienteId)->sum('importe'), 2));
    }

    /** Movimientos que generaron o usaron saldo a favor (los últimos). */
    public static function resumen(int $clienteId): array
    {
        return [
            'saldo_a_favor' => self::disponible($clienteId),
            'movimientos' => CuentaCorrienteMov::with('guia:id,numero')->where('cliente_id', $clienteId)->orderByDesc('fecha')->orderByDesc('id')->limit(20)->get()
                ->map(fn (CuentaCorrienteMov $m) => ['fecha' => Calendario::local($m->getRawOriginal('fecha')), 'tipo' => $m->tipo,
                    'importe' => (float) $m->importe, 'descripcion' => $m->descripcion, 'guia' => $m->guia?->numero])->values()->all(),
        ];
    }

    /**
     * Paga con el saldo a favor el flete pendiente de una guía (hasta lo que tenga). Null si no tiene
     * saldo o la guía no tiene nada pendiente.
     */
    public function aplicar(Guia $g, ?User $u, ?int $sucursalId = null): ?Pago
    {
        return DB::transaction(function () use ($g, $u, $sucursalId) {
            // Bloquea al cliente: dos cobros simultáneos no usan el mismo saldo.
            DB::table('cliente')->where('id', $g->cliente_id)->lockForUpdate()->first();
            $pagado = (float) Pago::where('guia_id', $g->id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->sum('importe');
            $monto = min(self::disponible((int) $g->cliente_id), round((float) $g->importe_total - $pagado, 2));
            if ($monto <= 0) {
                return null;
            }
            $pago = Pago::create(['cliente_id' => $g->cliente_id, 'guia_id' => $g->id, 'concepto' => 'FLETE', 'medio' => 'SALDO_FAVOR', 'importe' => $monto,
                'estado' => 'CONFIRMADO', 'facturable' => false, 'cobrado_por' => $u?->id, 'sucursal_id' => $sucursalId ?? $g->sucursal_origen_id, 'pagado_en' => now()]);
            CuentaCorrienteMov::create(['cliente_id' => $g->cliente_id, 'tipo' => 'CARGO', 'guia_id' => $g->id, 'pago_id' => $pago->id, 'importe' => $monto,
                'descripcion' => "Saldo a favor usado en la guía {$g->numero}", 'fecha' => now(), 'created_by' => $u?->id]);

            return $pago;
        });
    }

    /**
     * Devolver en efectivo (todo o parte) desde la caja del mostrador. Lleva su nota de crédito contra
     * la factura de la guía que generó el saldo (si la hay).
     *
     * @return array{pago: Pago, notas: Collection<int, Factura>}
     */
    public function devolver(Cliente $c, float $importe, string $motivo, User $u, int $sucursalId): array
    {
        return DB::transaction(function () use ($c, $importe, $motivo, $u, $sucursalId) {
            DB::table('cliente')->where('id', $c->id)->lockForUpdate()->first();
            $disponible = self::disponible($c->id);
            $importe = round($importe, 2);
            if ($importe <= 0 || $importe > $disponible) {
                throw ValidationException::withMessages(['importe' => 'El cliente tiene Bs '.number_format($disponible, 2, ',', '.').' a favor: no se puede devolver más.']);
            }
            $pago = Pago::create(['cliente_id' => $c->id, 'concepto' => 'DEVOLUCION', 'medio' => 'EFECTIVO', 'importe' => -$importe, 'estado' => 'CONFIRMADO',
                'facturable' => false, 'cobrado_por' => $u->id, 'sucursal_id' => $sucursalId, 'pagado_en' => now()]);
            $notas = app(NotasCredito::class)->porDevolucion($c, $importe, $motivo, $u, $sucursalId);
            CuentaCorrienteMov::create(['cliente_id' => $c->id, 'tipo' => 'CARGO', 'pago_id' => $pago->id, 'factura_id' => $notas->first()?->id, 'importe' => $importe,
                'descripcion' => mb_substr("Devolución en efectivo del saldo a favor: {$motivo}", 0, 200), 'fecha' => now(), 'created_by' => $u->id]);

            return ['pago' => $pago, 'notas' => $notas];
        });
    }
}
