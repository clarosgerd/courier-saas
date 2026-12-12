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
     * @param  ?array{nit_ci?: ?string, razon_social?: ?string, tipo_documento?: ?string, complemento?: ?string, correo?: ?string}  $datos
     * @param  ?int  $sucursalId  dónde se cobró (filtros y roles por sucursal; sucursal del SIN)
     * @param  ?string  $medio  medio de pago (EFECTIVO, QR, TARJETA, CUPON...): el método de pago del SIN
     * @param  ?array<string, float>  $lineas  importe por concepto (FLETE, ALMACENAJE...); por defecto, todo flete
     */
    public function facturar(Guia $guia, float $importe, ?array $datos, array $porDefecto, ?User $actor, ?int $sucursalId = null, ?string $medio = null, ?array $lineas = null): Factura
    {
        $propios = filled($datos['nit_ci'] ?? null);
        $factura = Factura::create([
            'cliente_id' => $porDefecto['cliente_id'] ?? null,
            'sucursal_id' => $sucursalId,
            'nit_ci' => ($datos['nit_ci'] ?? null) ?: ($porDefecto['nit_ci'] ?? null) ?: '0',
            'razon_social' => ($datos['razon_social'] ?? null) ?: ($porDefecto['razon_social'] ?? null) ?: 'S/N',
            // Si se indicó otro NIT/CI, su tipo es el indicado (o se deduce al emitir), no el del cliente.
            'tipo_documento' => $propios ? ($datos['tipo_documento'] ?? null) : null,
            'complemento' => $propios ? ($datos['complemento'] ?? null) : null,
            'correo' => ($datos['correo'] ?? null) ?: null,
            'medio_pago' => $medio,
            'tipo' => 'INDIVIDUAL',
            'importe_total' => $importe,
            'estado' => 'PENDIENTE',
            'created_by' => $actor?->id,
        ]);
        $factura->guias()->attach($guia->id, ['importe' => $importe]);
        foreach (array_filter($lineas ?? ['FLETE' => $importe], fn ($v) => $v > 0) as $concepto => $monto) {
            $factura->agregarLinea($concepto, (float) $monto, $guia);
        }

        // Después del commit: si la transacción del cobro se cae, no se manda nada a ERPbo.
        EnviarFacturaErp::dispatch($factura->id)->afterCommit();

        return $factura;
    }
}
