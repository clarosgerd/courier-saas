<?php

namespace App\Jobs;

use App\Models\Factura;
use App\Support\Facturacion\Erpbo\ErpboError;
use App\Support\Facturacion\EstadoSin;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorErpbo;
use App\Support\Facturacion\FacturadorNoDisponible;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envía una factura PENDIENTE al facturador (ERPbo). Documento guía: "todas las integraciones pasan
 * por la cola, con reintentos, para que una caída externa nunca bloquee la operación".
 *
 * - Aceptada → EMITIDA con número, CUF, fecha de emisión y XML firmado.
 * - Rechazada (datos inválidos, NIT, etc.) → RECHAZADA (`error_tipo` RECHAZO): se corrige y se
 *   reintenta a mano desde StageADMIN.
 * - ERPbo no responde → vuelve a PENDIENTE (`error_tipo` CONEXION) y la cola reintenta (5 veces,
 *   espaciado); después la retoma el barrido (`facturas:barrer`) cada hora.
 * - Falta configurar algo → PENDIENTE (`error_tipo` CONFIGURACION), sin reintentos automáticos: se
 *   reencola sola al guardar la configuración.
 * - El SIN está fuera de línea (`EstadoSin`) → ni se manda: queda PENDIENTE (CONEXION) y el barrido
 *   la envía cuando vuelve.
 *
 * Cada intento manda el mismo `id_transaccion`: si ERPbo ya la había emitido, devuelve la misma.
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
        // Con el SIN fuera de línea no se gasta un intento: queda en cola y el barrido la manda
        // cuando vuelva.
        if ($facturador instanceof FacturadorErpbo && ($sin = app(EstadoSin::class))->fueraDeLinea()) {
            $factura->update(['error_tipo' => 'CONEXION', 'ultimo_error' => 'No se puede facturar en línea ahora: '.$sin->ultimo()['mensaje'].' La factura queda en cola y se envía sola cuando vuelva.']);

            return;
        }

        $factura->update(['estado' => 'ENVIADA', 'intentos' => $factura->intentos + 1, 'ultimo_intento_en' => now()]);

        try {
            $resultado = $facturador->emitir($factura);
        } catch (FacturadorNoDisponible $e) {
            $factura->update(['estado' => 'PENDIENTE', 'error_tipo' => 'CONEXION', 'ultimo_error' => 'ERPbo no responde: '.$e->getMessage()]);

            throw $e; // la cola reintenta
        } catch (ErpboError $e) {
            // Falta configurar algo de la empresa (credenciales, códigos SIN): queda a la vista y se
            // reencola al corregirlo, sin ensuciar el log de errores.
            $factura->update(['estado' => 'PENDIENTE', 'error_tipo' => 'CONFIGURACION', 'ultimo_error' => $e->getMessage()]);
            $this->fail($e);

            return;
        } catch (\Throwable $e) {
            $factura->update(['estado' => 'PENDIENTE', 'error_tipo' => 'INTERNO', 'ultimo_error' => $e->getMessage()]);
            report($e);
            $this->fail($e);

            return;
        }

        $factura->update($resultado->aceptada ? [
            'estado' => 'EMITIDA', 'erp_numero' => $resultado->numero, 'erp_cuf' => $resultado->cuf,
            'erp_url_pdf' => $resultado->urlPdf, 'erp_respuesta' => $resultado->respuesta, 'erp_xml' => $resultado->xml,
            'emitida_en' => $resultado->emitidaEn ?? now(), 'ultimo_error' => null, 'error_tipo' => null,
        ] : [
            'estado' => 'RECHAZADA', 'erp_respuesta' => $resultado->respuesta, 'ultimo_error' => $resultado->motivoRechazo, 'error_tipo' => 'RECHAZO',
        ]);

        // Las notas de crédito que esperaban a esta factura ya pueden salir.
        if ($resultado->aceptada) {
            Factura::where('factura_origen_id', $factura->id)->where('tipo', 'NOTA_CREDITO')->where('estado', 'PENDIENTE')
                ->pluck('id')->each(fn (int $id) => self::dispatch($id));
        }
    }

    /** Se agotaron los reintentos sin respuesta de ERPbo: queda a la vista y la retoma el barrido. */
    public function failed(?\Throwable $e): void
    {
        // (con la cola `sync` falla al primer intento: ahí no se agotó nada)
        if (! $e instanceof FacturadorNoDisponible || $this->attempts() < $this->tries) {
            return;
        }
        Factura::whereKey($this->facturaId)->where('estado', 'PENDIENTE')->update([
            'ultimo_error' => 'ERPbo no responde después de '.$this->tries.' intentos; se vuelve a intentar cada hora. Último error: '.mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
