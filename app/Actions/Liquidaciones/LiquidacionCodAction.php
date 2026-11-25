<?php

namespace App\Actions\Liquidaciones;

use App\Models\Cliente;
use App\Models\Guia;
use App\Models\LiquidacionCod;
use App\Models\Pago;
use App\Models\User;
use App\Support\ParametrosEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageADMIN · ADM-14 -- liquidaciones COD: rendirle a cada remitente lo que la empresa cobró
 * contra entrega por cuenta suya, menos la comisión (parámetros `cod.comision_pct` y
 * `cod.comision_minima`, ADM-02).
 *
 * Liquidable: guía del cliente, modalidad COD, entregada (ENT), con su pago COD CONFIRMADO
 * (mensajero o ventanilla) y que todavía no esté en otra liquidación (la base lo garantiza:
 * `liquidacion_cod_guia.guia_id` es único). El período se toma por la fecha del cobro.
 *
 * Ciclo: BORRADOR (se puede descartar: las guías vuelven a quedar libres) → APROBADA → PAGADA
 * (con medio y comprobante).
 */
class LiquidacionCodAction
{
    /** Guías liquidables (opcionalmente de un cliente y con cobro dentro del período). */
    public function liquidables(?int $clienteId = null, ?Carbon $desde = null, ?Carbon $hasta = null): Builder
    {
        return Guia::query()
            ->where('modalidad_pago', 'COD')->where('estado', 'ENT')->where('monto_cod', '>', 0)
            ->when($clienteId, fn ($q) => $q->where('cliente_id', $clienteId))
            ->whereNotIn('id', fn ($q) => $q->select('guia_id')->from('liquidacion_cod_guia'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('pago')
                ->whereColumn('pago.guia_id', 'guia.id')->where('pago.concepto', 'COD')->where('pago.estado', 'CONFIRMADO')
                ->when($desde, fn ($w) => $w->where('pago.pagado_en', '>=', $desde->copy()->startOfDay()))
                ->when($hasta, fn ($w) => $w->where('pago.pagado_en', '<', $hasta->copy()->addDay()->startOfDay())));
    }

    /** Resumen por cliente de lo pendiente de liquidar. */
    public function pendientes(?Carbon $hasta = null): Collection
    {
        $guias = $this->liquidables(hasta: $hasta)->get(['id', 'cliente_id', 'monto_cod']);

        return $guias->groupBy('cliente_id')->map(fn ($g, $clienteId) => [
            'cliente_id' => (int) $clienteId,
            'guias' => $g->count(),
            'total_cobrado' => round((float) $g->sum('monto_cod'), 2),
        ])->values();
    }

    public function generar(Cliente $cliente, Carbon $desde, Carbon $hasta, ?User $actor): LiquidacionCod
    {
        if ($hasta->lt($desde)) {
            throw ValidationException::withMessages(['hasta' => 'El período termina antes de empezar.']);
        }

        return DB::transaction(function () use ($cliente, $desde, $hasta, $actor) {
            $guias = $this->liquidables($cliente->id, $desde, $hasta)->lockForUpdate()->get(['id', 'numero']);
            if ($guias->isEmpty()) {
                throw ValidationException::withMessages(['cliente_id' => "{$cliente->nombre} no tiene cobros contra entrega pendientes de liquidar en ese período."]);
            }

            $cobros = Pago::whereIn('guia_id', $guias->pluck('id'))->where('concepto', 'COD')->where('estado', 'CONFIRMADO')
                ->groupBy('guia_id')->selectRaw('guia_id, sum(importe) as total')->pluck('total', 'guia_id');
            $pct = (float) ParametrosEmpresa::valor('cod', 'comision_pct');
            $minima = (float) ParametrosEmpresa::valor('cod', 'comision_minima');

            $detalle = $guias->mapWithKeys(function ($g) use ($cobros, $pct, $minima) {
                $importe = round((float) ($cobros[$g->id] ?? 0), 2);
                // La comisión nunca supera lo cobrado.
                $comision = min($importe, round(max($importe * $pct / 100, $minima), 2));

                return [$g->id => ['importe_cod' => $importe, 'comision' => $comision]];
            });

            $liquidacion = LiquidacionCod::create([
                'cliente_id' => $cliente->id,
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
                'total_cobrado' => round($detalle->sum('importe_cod'), 2),
                'comision' => round($detalle->sum('comision'), 2),
                'estado' => 'BORRADOR',
                'created_by' => $actor?->id,
            ]);
            $liquidacion->guias()->attach($detalle->all());

            return $liquidacion->refresh(); // `neto` es columna generada
        });
    }

    /** @return Collection<int, LiquidacionCod> una por cliente con pendientes en el período */
    /** @param  list<int>|null  $sucursales  solo clientes de esas sucursales (roles por sucursal); null = todos */
    public function generarLote(Carbon $desde, Carbon $hasta, ?User $actor, ?array $sucursales = null): Collection
    {
        $clientes = $this->liquidables(desde: $desde, hasta: $hasta)->distinct()->pluck('cliente_id');

        return Cliente::whereIn('id', $clientes)->when($sucursales !== null, fn ($q) => $q->whereIn('sucursal_id', $sucursales))
            ->orderBy('nombre')->get()
            ->map(fn (Cliente $c) => $this->generar($c, $desde, $hasta, $actor));
    }

    public function descartar(LiquidacionCod $liquidacion): void
    {
        $this->exigirEstado($liquidacion, 'BORRADOR', 'Solo se descarta un borrador.');
        $liquidacion->delete(); // cascade: las guías vuelven a quedar liquidables
    }

    public function aprobar(LiquidacionCod $liquidacion, User $actor): LiquidacionCod
    {
        $this->exigirEstado($liquidacion, 'BORRADOR', 'Solo se aprueba un borrador.');
        $liquidacion->update(['estado' => 'APROBADA', 'aprobada_por' => $actor->id, 'aprobada_en' => now()]);

        return $liquidacion->refresh();
    }

    public function pagar(LiquidacionCod $liquidacion, array $datos, User $actor): LiquidacionCod
    {
        $this->exigirEstado($liquidacion, 'APROBADA', 'Solo se paga una liquidación aprobada.');
        $liquidacion->update([
            'estado' => 'PAGADA', 'pagada_en' => now(), 'pagada_por' => $actor->id,
            'medio_pago' => $datos['medio'], 'comprobante' => $datos['comprobante'],
            'comprobante_url' => $datos['comprobante_url'] ?? null,
            'observaciones' => $datos['observaciones'] ?? $liquidacion->observaciones,
        ]);

        return $liquidacion->refresh();
    }

    private function exigirEstado(LiquidacionCod $liquidacion, string $estado, string $mensaje): void
    {
        if ($liquidacion->estado !== $estado) {
            throw ValidationException::withMessages(['estado' => $mensaje]);
        }
    }
}
