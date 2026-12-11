<?php

namespace App\Support\Facturacion;

use App\Models\Factura;
use App\Support\Facturacion\Erpbo\ArmadorFacturaErpbo;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\ErpboError;
use Carbon\CarbonImmutable;

/**
 * ERPbo (API de facturación en línea, ver `ErpboCliente`).
 *
 * Emisión: se controla que estén los códigos SIN (`CodigosSin::faltantes`; si falta algo queda
 * PENDIENTE con lo que hay que configurar), se arma el body (`ArmadorFacturaErpbo`) y se manda a
 * `api_facturar`. Validada (908) → número, CUF, fecha de emisión y XML firmado; ERPbo no devuelve
 * PDF: la representación gráfica la arma la plataforma (`RepresentacionGrafica`). Un rechazo (HTTP
 * 400/403 con `TRANSACCION: false`) vuelve como rechazada con la descripción de ERPbo; sin respuesta
 * se lanza `FacturadorNoDisponible` y la cola reintenta con el mismo `idTransaccion`.
 */
class FacturadorErpbo implements FacturadorElectronico
{
    public function __construct(public readonly ErpboCliente $cliente) {}

    public function emitir(Factura $factura): ResultadoFacturacion
    {
        if (in_array($factura->tipo, ['NOTA_CREDITO', 'NOTA_DEBITO'], true)) {
            throw new ErpboError('Las notas de crédito y débito todavía no se emiten por ERPbo.');
        }
        // Sin los códigos SIN no viaja nada a ERPbo: queda PENDIENTE con lo que falta configurar.
        $codigos = app(CodigosSin::class);
        if ($faltan = $codigos->faltantes($factura)) {
            throw new ErpboError('No se puede facturar todavía: '.implode(' ', $faltan));
        }

        $body = app(ArmadorFacturaErpbo::class)->armar($factura, [...$this->cliente->credenciales(), 'usuario_factura' => $this->cliente->usuarioFactura()]);
        $r = $this->cliente->facturar($body, $factura->id);
        $cabecera = $r->datos['facturaElectronicaCompraVenta']['cabecera'] ?? null;
        if (! $r->ok || ! is_array($cabecera) || empty($cabecera['cuf'])) {
            return ResultadoFacturacion::rechazada($r->mensaje(), self::sinXml($r->datos), $r->codigo);
        }

        $this->fijarDetalle($factura, $body['factura']['detalle']);

        return ResultadoFacturacion::aceptada(
            self::sinXml($r->datos),
            (string) $cabecera['numeroFactura'],
            (string) $cabecera['cuf'],
            xml: isset($r->datos['factura_xml_base64']) ? base64_decode((string) $r->datos['factura_xml_base64'], true) ?: null : null,
            emitidaEn: self::fecha($cabecera['fechaEmision'] ?? null),
        );
    }

    public function anular(Factura $factura, string $motivo): ResultadoFacturacion
    {
        throw new \LogicException('La anulación con ERPbo todavía no está habilitada.');
    }

    public function nombre(): string
    {
        return 'erpbo';
    }

    /**
     * Las líneas quedan guardadas con los códigos SIN y la descripción con que se emitieron (las
     * facturas sin detalle propio lo arman desde sus guías): el PDF muestra exactamente lo emitido.
     *
     * @param  list<array<string, mixed>>  $enviado
     */
    private function fijarDetalle(Factura $factura, array $enviado): void
    {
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
