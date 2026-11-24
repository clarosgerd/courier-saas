<?php

namespace App\Support\Facturacion;

use App\Models\Factura;

/**
 * ERPbo -- PENDIENTE: el documento guía deja abierto cómo recibe ERPbo las ventas (API o archivo)
 * y cómo devuelve número y CUF ("pedir a ERPbo su documentación técnica en el sprint 0"). Hasta
 * tenerla, activarlo falla con un error claro en vez de inventar facturas: las facturas quedan
 * PENDIENTES con ese error a la vista y se reintentan cuando esté implementado.
 */
class FacturadorErpbo implements FacturadorElectronico
{
    public function emitir(Factura $factura): ResultadoFacturacion
    {
        throw new \LogicException('La integración con ERPbo todavía no está implementada (falta su documentación técnica). Usá FACTURACION_DRIVER=simulado mientras tanto.');
    }

    public function anular(Factura $factura, string $motivo): ResultadoFacturacion
    {
        throw new \LogicException('La integración con ERPbo todavía no está implementada (falta su documentación técnica).');
    }

    public function nombre(): string
    {
        return 'erpbo';
    }
}
