<?php

namespace App\Support\Pagos;

use App\Models\CobroQr;

/**
 * Proveedor de cobros por QR (banco o pasarela). Todavía no está elegido: mientras tanto corre el
 * driver `simulado` (`QR_DRIVER`), igual que la facturación con ERPbo.
 */
interface PasarelaQr
{
    /** Nombre del proveedor (se guarda en `cobro_qr.proveedor`). */
    public function nombre(): string;

    /**
     * Pide el QR al proveedor.
     *
     * @return array{qr: string, referencia: string|null} `qr`: el contenido a dibujar (o una imagen en data URI)
     */
    public function generar(CobroQr $cobro): array;

    /**
     * Consulta si ya se pagó. Devuelve la referencia del pago (transacción del banco) o null si
     * todavía no.
     */
    public function consultar(CobroQr $cobro): ?string;
}
