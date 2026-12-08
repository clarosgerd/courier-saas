<?php

namespace App\Support\Pagos;

use App\Models\CobroQr;

/**
 * Driver `simulado`: arma un QR de mentira y nunca cobra nada. El pago se simula en desarrollo con
 * `POST /cli/pagos-qr/{codigo}/simular-pago`, que lo confirma como lo haría el aviso del banco.
 */
class PasarelaQrSimulada implements PasarelaQr
{
    public function nombre(): string
    {
        return 'SIMULADO';
    }

    public function generar(CobroQr $cobro): array
    {
        return ['qr' => "SIMULADO|{$cobro->codigo}|".number_format((float) $cobro->monto, 2, '.', ''), 'referencia' => null];
    }

    public function consultar(CobroQr $cobro): ?string
    {
        return null;
    }

    public function inhabilitar(CobroQr $cobro): void {}
}
