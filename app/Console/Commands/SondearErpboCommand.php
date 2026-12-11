<?php

namespace App\Console\Commands;

use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\RespuestaErpbo;
use App\Support\Facturacion\FacturadorNoDisponible;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Recorre la API de ERPbo del entorno de pruebas y guarda lo que responde en `tests/Fixtures/erpbo`
 * (sin token ni firma del XML): esas respuestas reales son las que usan los tests con `Http::fake`.
 * Volver a correrlo cuando ERPbo cambie su API.
 *
 * Usa las credenciales de prueba de `ERPBO_PRUEBA_*` (nunca las de una empresa). Sin `--escritura`
 * solo consulta (token, catálogos, NIT); con `--escritura` además emite una factura de prueba, la
 * repite (idempotencia), provoca un rechazo, la anula y revierte la anulación, e intenta una nota
 * de crédito.
 */
class SondearErpboCommand extends Command
{
    protected $signature = 'erpbo:sondear {--escritura : También emitir, anular y revertir facturas de prueba}
                            {--dir= : Carpeta destino (por defecto tests/Fixtures/erpbo)}';

    protected $description = 'Consulta el entorno de pruebas de ERPbo y guarda sus respuestas como fixtures';

    private string $dir;

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Solo para desarrollo.');

            return self::FAILURE;
        }
        $c = config('services.erpbo.prueba');
        if (collect($c)->contains(fn ($v) => blank($v))) {
            $this->error('Faltan ERPBO_PRUEBA_NIT, ERPBO_PRUEBA_USUARIO, ERPBO_PRUEBA_PASSWORD o ERPBO_PRUEBA_IMEIMAC en el .env.');

            return self::FAILURE;
        }
        $this->dir = $this->option('dir') ?: base_path('tests/Fixtures/erpbo');
        if (! is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }
        $this->line('ERPbo: '.config('services.erpbo.url'));

        $erp = new ErpboCliente($c, 'sondeo');
        $erp->token(renovar: true);
        $this->guardar('token', RespuestaErpbo::de(200, ['TRANSACCION' => true, 'TOKEN' => 'TOKEN-DE-PRUEBA']));
        $this->guardar('ping', $erp->ping());

        $archivos = [
            'actividades' => 'actividades', 'productos_sin' => 'productos_sin', 'sucursales' => 'sucursales', 'sectores' => 'sectores',
            'unidades_medida' => 'unidad_medida', 'metodos_pago' => 'metodo_pago', 'documentos_identidad' => 'documento_identidad',
            'monedas' => 'tipo_moneda', 'motivos' => 'motivos',
        ];
        foreach (ErpboCliente::CATALOGOS as $nombre => [$metodo, $endpoint]) {
            $this->guardar($archivos[$nombre], $erp->llamar($metodo, $endpoint, $metodo === 'POST' ? ['cliente' => ['nit' => $erp->nit()]] : null, "catalogo.{$nombre}"));
        }
        $this->guardar('estado_servicios', $erp->estadoServicios());
        $this->guardar('nit_valido', $erp->consultarNit($erp->nit()));
        $this->guardar('nit_invalido', $erp->consultarNit('123'));

        if ($this->option('escritura')) {
            $this->escritura($erp);
        }
        $this->info("Listo: {$this->dir}");

        return self::SUCCESS;
    }

    private function escritura(ErpboCliente $erp): void
    {
        $id = 'STAGE-SONDEO-'.now()->format('YmdHis');
        $cliente = [...$erp->credenciales(), 'nit' => (int) $erp->nit(), 'codigo_documentos_sector_id' => 1, 'sucursal' => 0, 'pos' => 0];
        $actividad = $erp->catalogo('actividades')[0]['codigo'] ?? null;
        $producto = collect($erp->catalogo('productos_sin'))->firstWhere('actividad', $actividad);
        $cliente['actividadEconomica'] = $actividad;
        $cabecera = [
            'idTransaccion' => $id, 'nombreRazonSocial' => 'PRUEBA STAGE CARGO', 'correoElectronico' => 'pruebas@example.com',
            'codigoTipoDocumentoIdentidad' => 1, 'numeroDocumento' => '4844775', 'complemento' => null, 'codigoCliente' => 'C-1',
            'codigoMetodoPago' => 1, 'numeroTarjeta' => null, 'montoTotal' => 35, 'montoTotalSujetoIva' => 35, 'codigoMoneda' => 1,
            'tipoCambio' => 1, 'montoTotalMoneda' => 35, 'montoGiftCard' => 0, 'descuentoAdicional' => 0, 'codigoExcepcion' => 0,
            'cafc' => null, 'usuario' => 'sondeo', 'codigoDocumentoSector' => 1, 'tipoFacturaDocumento' => 1,
        ];
        $detalle = [[
            'actividadEconomica' => $actividad, 'codigoProductoSin' => (int) ($producto['codigo'] ?? 0), 'codigoProducto' => 'FLETE',
            'descripcion' => 'FLETE GUIA DE PRUEBA', 'cantidad' => 1, 'unidadMedida' => 58, 'precioUnitario' => 35, 'montoDescuento' => 0,
            'subTotal' => 35, 'numeroSerie' => null, 'numeroImei' => null,
        ]];
        $facturar = fn (array $cab) => $erp->facturar(['cliente' => $cliente, 'factura' => ['cabecera' => $cab, 'detalle' => $detalle]]);

        $f = $this->guardar('facturar', $facturar($cabecera));
        $this->guardar('facturar_repetida', $facturar($cabecera));
        $this->guardar('facturar_rechazo', $facturar([...$cabecera, 'idTransaccion' => "{$id}-X", 'montoTotal' => 99]));
        $sinNit = [...$cabecera, 'idTransaccion' => "{$id}-N", 'codigoTipoDocumentoIdentidad' => 5, 'numeroDocumento' => '123'];
        $this->guardar('facturar_nit_invalido', $facturar($sinNit));
        $e = $this->guardar('facturar_excepcion', $facturar([...$sinNit, 'idTransaccion' => "{$id}-E", 'codigoExcepcion' => 1]));

        $cuf = $f->datos['facturaElectronicaCompraVenta']['cabecera']['cuf'] ?? null;
        $cufE = $e->datos['facturaElectronicaCompraVenta']['cabecera']['cuf'] ?? null;
        if (! $cuf || ! $cufE) {
            $this->warn('ERPbo no emitió la factura de prueba: se corta acá.');

            return;
        }
        $this->guardar('verifica', $erp->verificar($cuf));
        $this->guardar('verifica_inexistente', $erp->verificar(Str::upper(Str::random(57))));
        $this->guardar('anular', $erp->anular($cufE, 1));
        $this->guardar('anular_repetida', $erp->anular($cufE, 1));
        $this->guardar('verifica_anulada', $erp->verificar($cufE));
        $this->guardar('reversion', $erp->revertirAnulacion($cufE));
        $this->guardar('reprocesar', $erp->llamar('POST', 'api_reprocesar_factura', ['cliente' => ['nit' => $erp->nit(), 'cuf' => $cuf]], 'reprocesar'));

        try {
            $nota = $erp->facturarCreditoDebito(['cliente' => [...$erp->credenciales(), 'nit' => (int) $erp->nit(), 'sucursal' => 0, 'pos' => 0], 'factura' => [
                'cabecera' => [
                    'idTransaccion' => "{$id}-NC", 'correoElectronico' => 'pruebas@example.com', 'numeroAutorizacionCuf' => $cuf,
                    'descuentoAdicional' => 0, 'montoTotalDevuelto' => 35, 'montoDescuentoCreditoDebito' => 0, 'montoEfectivoCreditoDebito' => 4.55,
                    'codigoExcepcion' => 0, 'usuario' => 'sondeo', 'codigoDocumentoSector' => 24, 'tipoFacturaDocumento' => 3,
                ],
                'detalle' => [[...collect($detalle[0])->except(['numeroSerie', 'numeroImei'])->all(), 'nroItem' => 1]],
            ]]);
        } catch (FacturadorNoDisponible $ex) {
            // En pruebas, ERPbo responde 500 si la cuenta no tiene habilitadas las notas.
            $nota = RespuestaErpbo::de(500, ['TRANSACCION' => false, 'DESCRIPCION' => $ex->getMessage(), 'CODIGO' => 500]);
        }
        $this->guardar($nota->ok ? 'nota_credito' : 'nota_credito_no_habilitada', $nota);
    }

    private function guardar(string $nombre, RespuestaErpbo $r): RespuestaErpbo
    {
        $datos = ErpboCliente::sinSecretos($r->datos);
        if (isset($datos['factura_xml_base64'])) {
            // Sin la firma: trae el certificado (y el nombre) de quien firma por el emisor.
            $xml = preg_replace('#<Signature .*?</Signature>\s*#s', '', (string) base64_decode($datos['factura_xml_base64']));
            $datos['factura_xml_base64'] = base64_encode($xml);
        }
        unset($datos['facturaElectronicaCompraVenta']['Signature']);
        file_put_contents("{$this->dir}/{$nombre}.json", json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        $this->line(sprintf('  %-26s HTTP %d %s %s', $nombre, $r->http, $r->ok ? 'ok ' : 'NO ', mb_substr((string) $r->descripcion, 0, 90)));

        return $r;
    }
}
