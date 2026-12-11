<?php

namespace App\Support\Facturacion;

use App\Models\Factura;
use Illuminate\Support\Str;

/**
 * Facturador de desarrollo: "emite" al instante con número SIM-n y un CUF inventado, marcados como
 * simulados en la respuesta. NO vale ante el SIN -- en producción va `erpbo`.
 */
class FacturadorSimulado implements FacturadorElectronico
{
    public function emitir(Factura $factura): ResultadoFacturacion
    {
        $siguiente = (int) Factura::where('erp_numero', 'like', 'SIM-%')
            ->selectRaw('max(cast(substring(erp_numero from 5) as integer)) as n')->value('n') + 1;

        return ResultadoFacturacion::aceptada(
            ['simulado' => true, 'mensaje' => 'Factura simulada: no fue enviada a ERPbo ni al SIN.'],
            'SIM-'.$siguiente,
            'SIM'.Str::upper(Str::random(40)),
        );
    }

    public function anular(Factura $factura, string $motivo, int $codigoMotivo = 1): ResultadoFacturacion
    {
        return ResultadoFacturacion::aceptada(['simulado' => true, 'anulada' => $factura->erp_numero, 'motivo' => $motivo, 'codigo_motivo' => $codigoMotivo]);
    }

    public function revertirAnulacion(Factura $factura): ResultadoFacturacion
    {
        return ResultadoFacturacion::aceptada(['simulado' => true, 'revertida' => $factura->erp_numero]);
    }

    public function nombre(): string
    {
        return 'simulado';
    }
}
