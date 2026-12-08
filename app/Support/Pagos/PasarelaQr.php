<?php

namespace App\Support\Pagos;

use App\Models\CobroQr;

/**
 * Proveedor de cobros por QR (`QR_DRIVER`): `simulado` en desarrollo y pruebas, `sip` (SIP de MC4)
 * con las credenciales de cada empresa (`ConfigPasarelaQr`).
 */
interface PasarelaQr
{
    /** Nombre del proveedor (se guarda en `cobro_qr.proveedor`). */
    public function nombre(): string;

    /**
     * Pide el QR al proveedor.
     *
     * @return array{qr: string, referencia: string|null} `qr`: el contenido a dibujar (o una imagen en data URI)
     *
     * @throws QrNoDisponible sin configuración o si el proveedor no responde
     */
    public function generar(CobroQr $cobro): array;

    /**
     * Consulta si ya se pagó. Devuelve la referencia del pago (transacción del banco) o null si
     * todavía no.
     */
    public function consultar(CobroQr $cobro): ?string;

    /** El QR ya no se puede pagar (venció o se reemplazó por otro). Un error del proveedor no corta nada. */
    public function inhabilitar(CobroQr $cobro): void;
}
