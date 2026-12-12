<?php

namespace App\Support\Facturacion\Erpbo;

use App\Models\Factura;
use App\Models\FacturaDetalle;
use App\Support\Facturacion\CodigosSin;

/**
 * Arma el body de `api_facturar` (`{cliente, factura: {cabecera, detalle[]}}`, ver la colección de
 * Postman de ERPbo y `tests/Fixtures/erpbo/facturar.json`) a partir de la factura, sus líneas y los
 * códigos SIN de la empresa. No llama a nada: misma factura, mismo body.
 *
 * - `idTransaccion` es el uuid de la factura: ERPbo devuelve la misma factura si se repite, así que
 *   reenviar después de un corte no duplica.
 * - Montos en bolivianos (moneda 1) con 2 decimales; el total es la suma de los subtotales.
 * - Consumidor final sin datos (NIT/CI vacío o 0): código especial 99002 "CONTROL TRIBUTARIO", como
 *   NIT y con código de excepción 1 (`CodigosSin::SIN_DATOS`).
 * - Correo: el del comprador o el de la empresa (ERPbo no acepta la factura sin correo).
 */
class ArmadorFacturaErpbo
{
    public function __construct(private CodigosSin $codigos) {}

    /**
     * @param  array{nit: string, usuario: string, password: string, imeimac: string, usuario_factura?: string}  $credenciales
     * @return array{cliente: array<string, mixed>, factura: array{cabecera: array<string, mixed>, detalle: list<array<string, mixed>>}}
     */
    public function armar(Factura $f, array $credenciales): array
    {
        $pv = $this->codigos->puntoDeVenta($f);
        $detalle = array_map(fn (FacturaDetalle $l) => $this->linea($l), $f->lineas());
        $total = round(array_sum(array_column($detalle, 'subTotal')), 2);
        $sinDatos = CodigosSin::sinDatos($f);
        $documento = $sinDatos ? CodigosSin::SIN_DATOS['documento'] : trim((string) $f->nit_ci);

        return [
            'cliente' => [
                'nit' => $credenciales['nit'],
                'usuario' => $credenciales['usuario'],
                'password' => $credenciales['password'],
                'codigo_documentos_sector_id' => (int) ($f->documento_sector ?: 1),
                'sucursal' => (int) $pv['sucursal'],
                'pos' => (int) $pv['punto_venta'],
                'actividadEconomica' => $detalle[0]['actividadEconomica'] ?? null,
                'imeimac' => $credenciales['imeimac'],
            ],
            'factura' => [
                'cabecera' => [
                    'idTransaccion' => (string) $f->id_transaccion,
                    'nombreRazonSocial' => $sinDatos ? CodigosSin::SIN_DATOS['nombre'] : mb_substr(trim((string) $f->razon_social), 0, 500),
                    'correoElectronico' => (string) CodigosSin::correo($f),
                    'codigoTipoDocumentoIdentidad' => $sinDatos ? CodigosSin::SIN_DATOS['tipo_documento'] : $this->codigos->tipoDocumento($f),
                    'numeroDocumento' => $documento,
                    'complemento' => $sinDatos ? null : ($f->complemento ?: null),
                    'codigoCliente' => (string) ($f->cliente?->codigo ?: $documento),
                    'codigoMetodoPago' => $this->codigos->metodoPago($f),
                    'numeroTarjeta' => null,
                    'montoTotal' => $total,
                    'montoTotalSujetoIva' => $total,
                    'codigoMoneda' => 1,
                    'tipoCambio' => 1,
                    'montoTotalMoneda' => $total,
                    'montoGiftCard' => 0,
                    'descuentoAdicional' => 0,
                    'codigoExcepcion' => $sinDatos ? CodigosSin::SIN_DATOS['codigo_excepcion'] : (int) $f->codigo_excepcion,
                    'cafc' => $f->cafc ?: null,
                    'usuario' => mb_substr(($credenciales['usuario_factura'] ?? null) ?: $credenciales['usuario'], 0, 100),
                    'codigoDocumentoSector' => (int) ($f->documento_sector ?: 1),
                    'tipoFacturaDocumento' => 1,
                    ...($f->cafc ? self::contingencia($f) : []),
                ],
                'detalle' => $detalle,
            ],
        ];
    }

    /**
     * Factura manual de contingencia (`api_facturar_cafc`): el número del talonario y cuándo se
     * entregó, en hora de La Paz como la manda ERPbo ("2025-06-16 21:09:20.100").
     *
     * @return array{fechaCafc: ?string, numeroFacturaCafc: int}
     */
    private static function contingencia(Factura $f): array
    {
        return [
            'fechaCafc' => $f->fecha_cafc?->copy()->setTimezone('America/La_Paz')->format('Y-m-d H:i:s.v'),
            'numeroFacturaCafc' => (int) $f->numero_cafc,
        ];
    }

    /**
     * Body de `api_facturar_credito_debito` (documento sector 24, tipo 3) para una nota de crédito: lo
     * devuelto se reparte sobre las líneas de la factura de origen, en orden, cada una con su número
     * de ítem en esa factura (`nroItem`). El comprador lo toma ERPbo de la factura de origen (por
     * su CUF). El crédito fiscal es el 13 % de lo devuelto.
     *
     * @param  array{nit: string, usuario: string, password: string, imeimac: string, usuario_factura?: string}  $credenciales
     * @return array{cliente: array<string, mixed>, factura: array{cabecera: array<string, mixed>, detalle: list<array<string, mixed>>}}
     */
    public function armarNotaCredito(Factura $nota, Factura $origen, array $credenciales): array
    {
        $pv = $this->codigos->puntoDeVenta($nota);
        $resta = round((float) $nota->importe_total, 2);
        $detalle = [];
        foreach ($origen->lineas() as $i => $l) {
            if ($resta <= 0) {
                break;
            }
            $linea = $this->linea($l);
            $monto = round(min($resta, $linea['subTotal']), 2);
            $detalle[] = [
                'nroItem' => (int) ($l->nro ?: $i + 1),
                ...array_intersect_key($linea, array_flip(['actividadEconomica', 'codigoProductoSin', 'codigoProducto', 'descripcion'])),
                'cantidad' => 1.0, 'unidadMedida' => $linea['unidadMedida'], 'precioUnitario' => $monto, 'montoDescuento' => 0.0, 'subTotal' => $monto,
            ];
            $resta = round($resta - $monto, 2);
        }
        $total = round(array_sum(array_column($detalle, 'subTotal')), 2);

        return [
            'cliente' => [
                'nit' => $credenciales['nit'], 'usuario' => $credenciales['usuario'], 'password' => $credenciales['password'],
                'sucursal' => (int) $pv['sucursal'], 'pos' => (int) $pv['punto_venta'], 'imeimac' => $credenciales['imeimac'],
            ],
            'factura' => [
                'cabecera' => [
                    'idTransaccion' => (string) $nota->id_transaccion,
                    'correoElectronico' => (string) (CodigosSin::correo($nota) ?? CodigosSin::correo($origen)),
                    'numeroAutorizacionCuf' => (string) $origen->erp_cuf,
                    'descuentoAdicional' => 0,
                    'montoTotalDevuelto' => $total,
                    'montoDescuentoCreditoDebito' => 0,
                    'montoEfectivoCreditoDebito' => round($total * 0.13, 2),
                    'codigoExcepcion' => 0,
                    'usuario' => mb_substr(($credenciales['usuario_factura'] ?? null) ?: $credenciales['usuario'], 0, 100),
                    'codigoDocumentoSector' => 24,
                    'tipoFacturaDocumento' => 3,
                ],
                'detalle' => $detalle,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function linea(FacturaDetalle $l): array
    {
        $c = $this->codigos->linea($l->concepto, $l->servicio_id);
        $cantidad = round((float) $l->cantidad, 2) ?: 1.0;
        $descuento = round((float) $l->descuento, 2);

        return [
            'actividadEconomica' => $l->actividad ?: $c['actividad'],
            'codigoProductoSin' => (int) ($l->codigo_producto_sin ?: $c['codigo_producto_sin']),
            'codigoProducto' => (string) ($l->codigo_producto ?: $c['codigo_producto']),
            'descripcion' => $this->codigos->descripcion($l),
            'cantidad' => $cantidad,
            'unidadMedida' => (int) ($l->unidad_medida ?: $c['unidad_medida']),
            'precioUnitario' => round((float) $l->precio_unitario, 2),
            'montoDescuento' => $descuento,
            'subTotal' => round($cantidad * (float) $l->precio_unitario - $descuento, 2),
            'numeroSerie' => '',
            'numeroImei' => '',
        ];
    }
}
