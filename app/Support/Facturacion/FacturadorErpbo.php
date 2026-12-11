<?php

namespace App\Support\Facturacion;

use App\Models\Factura;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\ErpboError;

/**
 * ERPbo (API de facturación en línea, ver `ErpboCliente`). Antes de emitir se controla que estén
 * los códigos SIN (`CodigosSin::faltantes`): si falta algo, la factura queda PENDIENTE con lo que
 * hay que configurar. La emisión en sí todavía falla con un error claro en vez de inventar facturas.
 */
class FacturadorErpbo implements FacturadorElectronico
{
    public function __construct(public readonly ErpboCliente $cliente) {}

    public function emitir(Factura $factura): ResultadoFacturacion
    {
        // Sin los códigos SIN no viaja nada a ERPbo: queda PENDIENTE con lo que falta configurar.
        if ($faltan = app(CodigosSin::class)->faltantes($factura)) {
            throw new ErpboError('No se puede facturar todavía: '.implode(' ', $faltan));
        }
        throw new \LogicException('La emisión con ERPbo todavía no está habilitada. Usá FACTURACION_DRIVER=simulado mientras tanto.');
    }

    public function anular(Factura $factura, string $motivo): ResultadoFacturacion
    {
        throw new \LogicException('La anulación con ERPbo todavía no está habilitada.');
    }

    public function nombre(): string
    {
        return 'erpbo';
    }
}
