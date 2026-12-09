<?php

namespace App\Support\Pagos;

use App\Models\CobroQr;

/**
 * Con un proveedor real activo (`QR_DRIVER=sip`) pero sin las credenciales de la empresa: no se
 * puede emitir un QR (sería un QR que no cobra): `QrNoDisponible` 422 `QR_NO_CONFIGURADO`.
 */
class PasarelaQrNoConfigurada implements PasarelaQr
{
    public function nombre(): string
    {
        return 'NO_CONFIGURADA';
    }

    public function generar(CobroQr $cobro): array
    {
        throw new QrNoDisponible('La empresa todavía no tiene configurado el cobro con QR. Pagá en efectivo o en una sucursal.', 'QR_NO_CONFIGURADO', 422);
    }

    public function consultar(CobroQr $cobro): ?string
    {
        return null;
    }

    public function inhabilitar(CobroQr $cobro): void {}
}
