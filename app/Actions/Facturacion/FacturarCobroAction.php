<?php

namespace App\Actions\Facturacion;

use App\Jobs\EnviarFacturaErp;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\User;

/**
 * Factura individual de un flete cobrado (mostrador al admitir, ventanilla al entregar un "por
 * cobrar"). Documento guía: "facturar cada envío prepagado o cobrado". El monto contra entrega NO
 * se factura: es el valor de la mercadería que el courier cobra por cuenta del remitente.
 *
 * Datos de factura: los que indique quien cobra, o si no, los del pagador (NIT/razón social si es
 * corporativo, CI/nombre si es persona); sin datos, "S/N" con NIT 0 (consumidor final).
 */
class FacturarCobroAction
{
    /**
     * @param  ?array{nit_ci?: ?string, razon_social?: ?string}  $datos
     * @param  ?int  $sucursalId  dónde se cobró (filtros y roles por sucursal)
     */
    public function facturar(Guia $guia, float $importe, ?array $datos, array $porDefecto, ?User $actor, ?int $sucursalId = null): Factura
    {
        $factura = Factura::create([
            'cliente_id' => $porDefecto['cliente_id'] ?? null,
            'sucursal_id' => $sucursalId,
            'nit_ci' => ($datos['nit_ci'] ?? null) ?: ($porDefecto['nit_ci'] ?? null) ?: '0',
            'razon_social' => ($datos['razon_social'] ?? null) ?: ($porDefecto['razon_social'] ?? null) ?: 'S/N',
            'tipo' => 'INDIVIDUAL',
            'importe_total' => $importe,
            'estado' => 'PENDIENTE',
            'created_by' => $actor?->id,
        ]);
        $factura->guias()->attach($guia->id, ['importe' => $importe]);

        // Después del commit: si la transacción del cobro se cae, no se manda nada a ERPbo.
        EnviarFacturaErp::dispatch($factura->id)->afterCommit();

        return $factura;
    }
}
