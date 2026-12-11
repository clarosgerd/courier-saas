<?php

namespace App\Support\Facturacion;

use App\Models\Factura;
use App\Support\Facturacion\Erpbo\ErpboCliente;

/**
 * ERPbo (API de facturación en línea, ver `ErpboCliente`). El cliente y las credenciales ya están;
 * la emisión se completa cuando estén los códigos SIN de la empresa (actividad, producto,
 * sucursal y punto de venta): hasta entonces falla con un error claro en vez de inventar
 * facturas, y las facturas quedan PENDIENTES con ese error a la vista.
 */
class FacturadorErpbo implements FacturadorElectronico
{
    public function __construct(public readonly ErpboCliente $cliente) {}

    public function emitir(Factura $factura): ResultadoFacturacion
    {
        throw new \LogicException('La emisión con ERPbo todavía no está habilitada (faltan los códigos SIN de la empresa). Usá FACTURACION_DRIVER=simulado mientras tanto.');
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
