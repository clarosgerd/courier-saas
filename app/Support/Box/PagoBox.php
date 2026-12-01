<?php

namespace App\Support\Box;

use App\Models\BoxPaquete;
use App\Models\ClienteUsuario;
use App\Models\CobroQr;
use App\Models\Guia;
use App\Support\Pagos\CobrosQr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StageBOX · pago del paquete del casillero.
 *
 * El importe es en USD; se paga en Bs con el tipo de cambio de venta del día en que se paga. Se
 * puede pagar con QR desde StageCLI ("Pagar" en el paquete) o con un QR que muestra el operador; al
 * confirmarse queda el pago FLETE y la factura (`CobrosQr`). Un paquete que va al interior tiene
 * que estar pagado antes (la courier del interior no cobra lo del casillero).
 */
class PagoBox
{
    public function __construct(private CobrosQr $cobros) {}

    public static function pagado(BoxPaquete $p): bool
    {
        return $p->guia_id && DB::table('pago')->where('guia_id', $p->guia_id)->where('concepto', 'FLETE')->where('estado', 'CONFIRMADO')->exists();
    }

    /** Importe en Bs con la venta de hoy (null si no hay tipo de cambio). */
    public static function importeBsHoy(BoxPaquete $p): ?float
    {
        $tc = CotizadorBox::tipoCambio();

        return $tc ? round((float) $p->importe_usd * $tc, 2) : null;
    }

    /** Deja en la guía el importe en Bs de hoy (lo que cobra la ventanilla, el mensajero o el QR); si ya está pagado, no lo toca. */
    public static function actualizarImporte(BoxPaquete $p): Guia
    {
        $g = Guia::findOrFail($p->guia_id);
        if (! self::pagado($p)) {
            $bs = round((float) $p->importe_usd * CotizadorBox::exigirTipoCambio(), 2);
            $g->update(['importe_flete' => $bs, 'importe_total' => $bs]);
        }

        return $g->refresh();
    }

    /** Un QR para pagar el paquete (vence a los 10 minutos). */
    public function emitirQr(BoxPaquete $p, ?ClienteUsuario $autor = null): CobroQr
    {
        if (! $p->guia_id || in_array($p->estado, ['ENTREGADO', 'DEVUELTO', 'SIN_IDENTIFICAR'], true)) {
            throw ValidationException::withMessages(['paquete' => "El paquete {$p->codigo} no tiene nada para pagar ({$p->estado})."]);
        }
        if (self::pagado($p)) {
            throw ValidationException::withMessages(['paquete' => "El paquete {$p->codigo} ya está pagado."]);
        }
        $g = self::actualizarImporte($p);

        return $this->cobros->emitir($g->cliente, $g, 'GUIA', (float) $g->importe_total, $autor);
    }

    /** El último QR del paquete, con el estado al día ("Esperando pago…" → "Pago recibido"). */
    public function qr(BoxPaquete $p): ?CobroQr
    {
        $qr = CobroQr::where('guia_id', $p->guia_id)->where('concepto', 'GUIA')->latest('id')->first();

        return $qr ? $this->cobros->actualizar($qr) : null;
    }
}
