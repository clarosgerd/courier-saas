<?php

namespace App\Support\Facturacion\Erpbo;

use App\Models\Factura;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\ResultadoFacturacion;

/**
 * La plataforma factura con ERPbo pero la empresa todavía no cargó sus credenciales: no se emite
 * nada (ni simulado). Las facturas quedan PENDIENTES con el aviso y se reintentan desde StageADMIN
 * cuando la empresa complete Integraciones → Facturación.
 */
class FacturadorNoConfigurado implements FacturadorElectronico
{
    public const MENSAJE = 'Falta configurar ERPbo: cargá las credenciales de la empresa en Integraciones → Facturación electrónica.';

    public function emitir(Factura $factura): ResultadoFacturacion
    {
        throw new ErpboError(self::MENSAJE);
    }

    public function anular(Factura $factura, string $motivo, int $codigoMotivo = 1): ResultadoFacturacion
    {
        throw new ErpboError(self::MENSAJE);
    }

    public function revertirAnulacion(Factura $factura): ResultadoFacturacion
    {
        throw new ErpboError(self::MENSAJE);
    }

    public function nombre(): string
    {
        return 'erpbo';
    }
}
