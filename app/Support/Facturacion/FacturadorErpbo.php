<?php

namespace App\Support\Facturacion;

use App\Models\Factura;
use App\Support\Facturacion\Erpbo\ArmadorFacturaErpbo;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\ErpboError;
use App\Support\Facturacion\Erpbo\RespuestaErpbo;
use Carbon\CarbonImmutable;

/**
 * ERPbo (API de facturación en línea, ver `ErpboCliente`).
 *
 * Emisión: se controla que estén los códigos SIN (`CodigosSin::faltantes`; si falta algo queda
 * PENDIENTE con lo que hay que configurar), se arma el body (`ArmadorFacturaErpbo`) y se manda:
 *
 * - Factura (y nota de débito por re-peso, que fiscalmente es una factura más) → `api_facturar`.
 * - Nota de crédito → `api_facturar_credito_debito`, contra el CUF de la factura de origen; espera a
 *   que esa factura esté emitida.
 * - Factura manual de contingencia (con talonario CAFC) → `api_facturar_cafc`, que la regulariza.
 *   Si ERPbo no tiene el servicio (404) queda PENDIENTE por configuración, no rechazada.
 *
 * Validada → número, CUF, fecha de emisión y XML firmado; ERPbo no devuelve PDF: la representación
 * gráfica la arma la plataforma (`RepresentacionGrafica`). Un rechazo (HTTP 400/403 con
 * `TRANSACCION: false`) vuelve como rechazada con la descripción de ERPbo; sin respuesta se lanza
 * `FacturadorNoDisponible` y la cola reintenta con el mismo `idTransaccion`.
 *
 * Anulación (`api_anular` / `api_anular_credito_debito`) con el código de motivo del SIN: confirmada
 * (905) o ya anulada (721) cuentan como anuladas. Reversión: `api_reversion` (907).
 */
class FacturadorErpbo implements FacturadorElectronico
{
    public function __construct(public readonly ErpboCliente $cliente) {}

    public function emitir(Factura $factura): ResultadoFacturacion
    {
        $esNota = $factura->tipo === 'NOTA_CREDITO';
        $origen = $esNota ? Factura::find($factura->factura_origen_id) : null;
        if ($esNota && (! $origen || ! $origen->erp_cuf || $origen->estado !== 'EMITIDA')) {
            throw new ErpboError('La nota de crédito espera a que se emita su factura de origen'.($origen ? " (#{$origen->id}, {$origen->estado})." : '.'));
        }
        // Sin los códigos SIN no viaja nada a ERPbo: queda PENDIENTE con lo que falta configurar.
        $codigos = app(CodigosSin::class);
        if ($faltan = $codigos->faltantes($factura)) {
            throw new ErpboError('No se puede facturar todavía: '.implode(' ', $faltan));
        }

        $armador = app(ArmadorFacturaErpbo::class);
        $credenciales = [...$this->cliente->credenciales(), 'usuario_factura' => $this->cliente->usuarioFactura()];
        $body = $esNota ? $armador->armarNotaCredito($factura, $origen, $credenciales) : $armador->armar($factura, $credenciales);
        $esCafc = ! $esNota && filled($factura->cafc);
        $r = match (true) {
            $esNota => $this->cliente->facturarCreditoDebito($body, $factura->id),
            $esCafc => $this->cliente->facturarCafc($body, $factura->id),
            default => $this->cliente->facturar($body, $factura->id),
        };
        if ($esCafc && $r->http === 404) {
            throw new ErpboError('ERPbo todavía no tiene habilitada la regularización de facturas de contingencia (CAFC): pedí que la habiliten para la empresa y reintentá.');
        }
        $cabecera = self::cabecera($r->datos);
        if (! $r->ok || ! $cabecera || empty($cabecera['cuf'])) {
            return ResultadoFacturacion::rechazada($r->mensaje(), self::sinXml($r->datos), $r->codigo);
        }

        $this->fijarDetalle($factura, $body['factura']['detalle'], $esNota);

        return ResultadoFacturacion::aceptada(
            self::sinXml($r->datos),
            (string) ($cabecera['numeroNotaCreditoDebito'] ?? $cabecera['numeroFactura'] ?? $factura->numero_cafc ?? ''),
            (string) $cabecera['cuf'],
            xml: isset($r->datos['factura_xml_base64']) ? base64_decode((string) $r->datos['factura_xml_base64'], true) ?: null : null,
            emitidaEn: self::fecha($cabecera['fechaEmision'] ?? null),
        );
    }

    public function anular(Factura $factura, string $motivo, int $codigoMotivo = 1): ResultadoFacturacion
    {
        $r = $this->cliente->anular((string) $factura->erp_cuf, $codigoMotivo, $factura->id, $factura->tipo === 'NOTA_CREDITO');

        return $r->ok || $r->codigo === RespuestaErpbo::YA_ANULADA
            ? ResultadoFacturacion::aceptada($r->datos)
            : ResultadoFacturacion::rechazada($r->mensaje(), $r->datos, $r->codigo);
    }

    public function revertirAnulacion(Factura $factura): ResultadoFacturacion
    {
        $r = $this->cliente->revertirAnulacion((string) $factura->erp_cuf, $factura->id, $factura->tipo === 'NOTA_CREDITO');

        return $r->ok
            ? ResultadoFacturacion::aceptada($r->datos)
            : ResultadoFacturacion::rechazada($r->mensaje(), $r->datos, $r->codigo);
    }

    public function nombre(): string
    {
        return 'erpbo';
    }

    /**
     * La cabecera de lo emitido: `facturaElectronicaCompraVenta.cabecera` en las facturas; en la nota
     * de crédito-débito la clave cambia, así que se busca la primera con `cabecera` y CUF.
     *
     * @return array<string, mixed>|null
     */
    private static function cabecera(array $datos): ?array
    {
        foreach ($datos as $valor) {
            if (is_array($valor) && is_array($valor['cabecera'] ?? null) && ! empty($valor['cabecera']['cuf'])) {
                return $valor['cabecera'];
            }
        }

        return null;
    }

    /**
     * Las líneas quedan guardadas con los códigos SIN y la descripción con que se emitieron (las
     * facturas sin detalle propio lo arman desde sus guías; la nota de crédito, desde lo devuelto):
     * el PDF muestra exactamente lo emitido.
     *
     * @param  list<array<string, mixed>>  $enviado
     */
    private function fijarDetalle(Factura $factura, array $enviado, bool $esNota): void
    {
        if ($esNota) {
            $factura->detalle()->delete();
            foreach ($enviado as $i => $e) {
                $factura->detalle()->create([
                    'nro' => $i + 1, 'concepto' => 'DEVOLUCION', 'referencia' => 'ÍTEM '.$e['nroItem'], 'descripcion' => $e['descripcion'],
                    'cantidad' => $e['cantidad'], 'precio_unitario' => $e['precioUnitario'], 'descuento' => $e['montoDescuento'], 'subtotal' => $e['subTotal'],
                    'actividad' => $e['actividadEconomica'], 'codigo_producto_sin' => $e['codigoProductoSin'], 'codigo_producto' => $e['codigoProducto'], 'unidad_medida' => $e['unidadMedida'],
                ]);
            }

            return;
        }
        foreach ($factura->lineas() as $i => $l) {
            $e = $enviado[$i];
            $l->fill([
                'factura_id' => $factura->id, 'descripcion' => $e['descripcion'], 'actividad' => $e['actividadEconomica'],
                'codigo_producto_sin' => $e['codigoProductoSin'], 'codigo_producto' => $e['codigoProducto'], 'unidad_medida' => $e['unidadMedida'],
            ])->save();
        }
    }

    /** ERPbo manda la fecha de emisión en hora de La Paz, sin zona. */
    private static function fecha(mixed $valor): ?CarbonImmutable
    {
        return is_string($valor) && $valor !== '' ? CarbonImmutable::parse($valor, 'America/La_Paz')->utc() : null;
    }

    /** La respuesta sin el XML (queda aparte, en `erp_xml`). */
    private static function sinXml(array $datos): array
    {
        unset($datos['factura_xml_base64']);

        return $datos;
    }
}
