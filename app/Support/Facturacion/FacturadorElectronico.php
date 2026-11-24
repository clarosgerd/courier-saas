<?php

namespace App\Support\Facturacion;

use App\Models\Factura;

/**
 * Emisión de facturas electrónicas. STAGE-CARGO no emite ante el SIN: lo hace ERPbo (el sistema
 * que el piloto ya usa) y devuelve número y CUF -- documento guía del proyecto, "Facturación
 * electrónica". Cómo recibe ERPbo las ventas (API o archivo) está POR CONFIRMAR, así que el envío
 * va detrás de esta interfaz (`services.facturacion.driver`):
 *
 * - `simulado` (default): para desarrollo y demos; números "SIM-…" que no valen ante el SIN.
 * - `erpbo`: pendiente de la documentación técnica de ERPbo.
 *
 * Contrato: una respuesta de ERPbo (emitida o rechazada) vuelve como `ResultadoFacturacion`; si
 * ERPbo no responde, se lanza `FacturadorNoDisponible` y el job reintenta.
 */
interface FacturadorElectronico
{
    /** @throws FacturadorNoDisponible */
    public function emitir(Factura $factura): ResultadoFacturacion;

    /** @throws FacturadorNoDisponible */
    public function anular(Factura $factura, string $motivo): ResultadoFacturacion;

    public function nombre(): string;
}
