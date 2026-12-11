<?php

namespace App\Jobs;

use App\Models\Factura;
use App\Support\Facturacion\Erpbo\ErpboError;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorNoDisponible;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envía una factura PENDIENTE al facturador (ERPbo). Documento guía: "todas las integraciones pasan
 * por la cola, con reintentos, para que una caída externa nunca bloquee la operación".
 *
 * - Aceptada → EMITIDA con número, CUF y PDF.
 * - Rechazada (datos inválidos, NIT, etc.) → RECHAZADA con la respuesta: se corrige y se reintenta
 *   a mano desde StageADMIN.
 * - ERPbo no responde → vuelve a PENDIENTE con el error y la cola reintenta (5 veces, espaciado).
 * - Error de configuración → PENDIENTE con el error, sin reintentos automáticos.
 */
class EnviarFacturaErp implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(public int $facturaId) {}

    public function handle(FacturadorElectronico $facturador): void
    {
        $factura = Factura::find($this->facturaId);
        if (! $factura || $factura->estado !== 'PENDIENTE') {
            return; // ya se emitió/anuló por otro lado
        }

        $factura->update(['estado' => 'ENVIADA', 'intentos' => $factura->intentos + 1, 'ultimo_intento_en' => now()]);

        try {
            $resultado = $facturador->emitir($factura);
        } catch (FacturadorNoDisponible $e) {
            $factura->update(['estado' => 'PENDIENTE', 'ultimo_error' => 'ERPbo no responde: '.$e->getMessage()]);

            throw $e; // la cola reintenta
        } catch (ErpboError $e) {
            // Falta configurar algo de la empresa (credenciales, códigos SIN): queda a la vista y se
            // reintenta desde StageADMIN una vez corregido, sin ensuciar el log de errores.
            $factura->update(['estado' => 'PENDIENTE', 'ultimo_error' => $e->getMessage()]);
            $this->fail($e);

            return;
        } catch (\Throwable $e) {
            $factura->update(['estado' => 'PENDIENTE', 'ultimo_error' => $e->getMessage()]);
            report($e);
            $this->fail($e);

            return;
        }

        $factura->update($resultado->aceptada ? [
            'estado' => 'EMITIDA', 'erp_numero' => $resultado->numero, 'erp_cuf' => $resultado->cuf,
            'erp_url_pdf' => $resultado->urlPdf, 'erp_respuesta' => $resultado->respuesta, 'emitida_en' => now(), 'ultimo_error' => null,
        ] : [
            'estado' => 'RECHAZADA', 'erp_respuesta' => $resultado->respuesta, 'ultimo_error' => $resultado->motivoRechazo,
        ]);
    }
}
