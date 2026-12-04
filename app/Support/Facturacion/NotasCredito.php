<?php

namespace App\Support\Facturacion;

use App\Jobs\EnviarFacturaErp;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Notas de crédito (factura tipo NOTA_CREDITO con su factura de origen): cuando se le devuelve
 * plata a un cliente por algo que ya se facturó.
 *
 * Devolución del saldo a favor: el saldo nació de lo que pagó de más por una guía (p. ej. al
 * dividirla, LOG-17); la nota va contra la factura de esa guía, de la más reciente a la más antigua,
 * sin pasar lo que cada factura todavía tiene sin acreditar. Sale a ERPbo en cola, como la factura.
 */
class NotasCredito
{
    /**
     * Notas por la devolución de `$importe` del saldo a favor del cliente. Devuelve las notas creadas
     * (vacío si no hay facturas de origen a las que referirlas).
     *
     * @return Collection<int, Factura>
     */
    public function porDevolucion(Cliente $c, float $importe, string $motivo, User $u, ?int $sucursalId): Collection
    {
        $resta = round($importe, 2);
        $notas = collect();
        foreach ($this->origenes($c->id) as $f) {
            if ($resta <= 0) {
                break;
            }
            $monto = min($resta, $this->disponible($f));
            if ($monto <= 0) {
                continue;
            }
            $nota = Factura::create(['cliente_id' => $c->id, 'sucursal_id' => $sucursalId, 'nit_ci' => $f->nit_ci, 'razon_social' => $f->razon_social,
                'tipo' => 'NOTA_CREDITO', 'factura_origen_id' => $f->id, 'importe_total' => $monto, 'estado' => 'PENDIENTE', 'created_by' => $u->id]);
            if ($guia = DB::table('factura_guia')->where('factura_id', $f->id)->value('guia_id')) {
                DB::table('factura_guia')->insert(['factura_id' => $nota->id, 'guia_id' => $guia, 'importe' => $monto]);
            }
            activity()->performedOn($nota)->causedBy($u)->withProperties(['motivo' => $motivo, 'factura_origen' => $f->id])->log('Nota de crédito por devolución del saldo a favor');
            EnviarFacturaErp::dispatch($nota->id)->afterCommit();
            $notas->push($nota);
            $resta = round($resta - $monto, 2);
        }

        return $notas;
    }

    /** Lo que una factura todavía puede acreditar (su importe menos sus notas de crédito no anuladas). */
    public function disponible(Factura $f): float
    {
        $acreditado = (float) Factura::where('factura_origen_id', $f->id)->where('tipo', 'NOTA_CREDITO')->where('estado', '<>', 'ANULADA')->sum('importe_total');

        return max(0.0, round((float) $f->importe_total - $acreditado, 2));
    }

    public static function json(Factura $n): array
    {
        return ['id' => $n->id, 'tipo' => $n->tipo, 'importe' => (float) $n->importe_total, 'estado' => $n->estado, 'numero' => $n->erp_numero,
            'factura_origen' => $n->factura_origen_id ? ['id' => $n->factura_origen_id, 'numero' => Factura::whereKey($n->factura_origen_id)->value('erp_numero')] : null];
    }

    /**
     * Facturas de las guías que generaron el saldo a favor del cliente (los ajustes negativos de su
     * cuenta corriente), de la más reciente a la más antigua.
     *
     * @return Collection<int, Factura>
     */
    private function origenes(int $clienteId): Collection
    {
        $guias = DB::table('cuenta_corriente_mov')->where('cliente_id', $clienteId)->where('importe', '<', 0)->whereNotNull('guia_id')
            ->orderByDesc('fecha')->orderByDesc('id')->pluck('guia_id')->unique()->values();

        return $guias->flatMap(fn ($g) => Factura::whereIn('id', DB::table('factura_guia')->where('guia_id', $g)->select('factura_id'))
            ->whereIn('tipo', ['INDIVIDUAL', 'AGRUPADA'])->where('estado', '<>', 'ANULADA')->orderByDesc('id')->get())->unique('id')->values();
    }
}
