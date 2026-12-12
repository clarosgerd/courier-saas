<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\EnviarFacturaErp;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Factura;
use App\Models\Parametro;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorNoDisponible;
use App\Support\Facturacion\RepresentacionGrafica;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * ERPbo (bloque 4): notas, anulación y NIT.
 *
 * - Nota de crédito: `api_facturar_credito_debito` contra el CUF de la factura de origen (espera a
 *   que esté emitida). La respuesta exitosa todavía no se pudo ver (ERPbo no tiene habilitadas las
 *   notas en su entorno de pruebas): acá se supone la misma forma que la de `api_facturar`.
 * - Nota de débito (re-peso): sale como factura común.
 * - Anulación con el motivo del SIN y reversión; consulta de NIT y reenvío con excepción.
 */
class FacturacionNotasTest extends StageAdminTestCase
{
    private const URL = 'https://erpbo.test';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.erpbo.url' => self::URL, 'services.facturacion.driver' => 'erpbo']);
    }

    private static function fixture(string $nombre): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/erpbo/{$nombre}.json")), true);
    }

    /** Supuesta respuesta de una nota validada (ver el comentario de la clase). */
    private static function notaValidada(): array
    {
        return ['TRANSACCION' => true, 'DESCRIPCION' => 'VALIDADA', 'CODIGO' => 908, 'url_qr' => 'https://siat.test/QR?nc=1',
            'notaFiscalElectronicaCreditoDebito' => ['cabecera' => ['numeroNotaCreditoDebito' => '12', 'cuf' => 'CUF-NOTA-1', 'fechaEmision' => '2026-12-11T10:00:00.000']]];
    }

    private function empresaLista(string $id): int
    {
        $this->empresa($id);
        $this->usuario("admin@{$id}.test");

        return $this->tenant->run(function () {
            tenant()->update(['sin_credentials' => json_encode(['nit' => '403519029', 'usuario' => 'user.demo', 'password' => 'secreta', 'imeimac' => 'AA:BB'])]);
            Parametro::create(['clave' => 'facturacion.actividad', 'valor' => '620100']);
            Parametro::create(['clave' => 'facturacion.codigo_producto_sin', 'valor' => 99100]);
            Parametro::create(['clave' => 'datos.email', 'valor' => 'facturas@empresa.test']);
            $vvi = Ciudad::where('codigo', 'VVI')->first();

            return Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x',
                'sin_codigo_sucursal' => 0, 'sin_punto_venta' => 0])->id;
        });
    }

    private function factura(int $sucursal, array $extra = []): Factura
    {
        $f = Factura::create(['nit_ci' => '4844775', 'razon_social' => 'PRUEBA STAGE CARGO', 'tipo' => 'INDIVIDUAL', 'importe_total' => 35,
            'sucursal_id' => $sucursal, 'tipo_documento' => 'CI', 'medio_pago' => 'EFECTIVO', ...$extra]);
        $f->agregarLinea('FLETE', 35, referencia: 'G-1');

        return $f;
    }

    private function enviar(int $id): void
    {
        try {
            (new EnviarFacturaErp($id))->handle(app(FacturadorElectronico::class));
        } catch (FacturadorNoDisponible) {
            // la cola lo reintentaría
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private static function enviados(string $endpoint)
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), "/{$endpoint}?"))->map(fn ($p) => $p[0]->data())->values();
    }

    public function test_notas_de_credito_y_debito(): void
    {
        $sucursal = $this->empresaLista('test-sa-fac-notas');

        $this->tenant->run(function () use ($sucursal) {
            Http::fake([
                self::URL.'/token' => Http::response(self::fixture('token')),
                self::URL.'/api_facturar_credito_debito*' => Http::sequence()->push(self::fixture('nota_credito_no_habilitada'), 500)->push(self::notaValidada()),
                self::URL.'/api_facturar?*' => Http::sequence()->push(self::fixture('facturar'))->push(self::fixture('facturar_excepcion')),
            ]);

            // La nota espera a que su factura de origen esté emitida.
            $origen = $this->factura($sucursal);
            $nota = Factura::create(['nit_ci' => '4844775', 'razon_social' => 'PRUEBA STAGE CARGO', 'tipo' => 'NOTA_CREDITO', 'factura_origen_id' => $origen->id,
                'importe_total' => 20, 'sucursal_id' => $sucursal]);
            $this->assertSame([24, 'EFECTIVO', 'CI'], [$nota->documento_sector, $nota->medio_pago, $nota->tipo_documento]);
            $this->enviar($nota->id);
            $this->assertSame(['PENDIENTE', 'CONFIGURACION'], [$nota->fresh()->estado, $nota->fresh()->error_tipo]);
            $this->assertStringStartsWith('La nota de crédito espera a que se emita su factura de origen', $nota->fresh()->ultimo_error);
            $this->assertCount(0, self::enviados('api_facturar_credito_debito'));

            // Al emitirse el origen, la nota sale sola. Primero ERPbo no la tiene habilitada (500): queda por conexión.
            $this->enviar($origen->id);
            $this->assertSame('EMITIDA', $origen->fresh()->estado);
            $this->assertSame(['PENDIENTE', 'CONEXION'], [$nota->fresh()->estado, $nota->fresh()->error_tipo]);

            // Reintento: validada.
            $this->enviar($nota->id);
            $nota->refresh();
            $this->assertSame(['EMITIDA', '12', 'CUF-NOTA-1'], [$nota->estado, $nota->erp_numero, $nota->erp_cuf]);
            $body = self::enviados('api_facturar_credito_debito')->last();
            $this->assertSame(['nit' => '403519029', 'usuario' => 'user.demo', 'password' => 'secreta', 'sucursal' => 0, 'pos' => 0, 'imeimac' => 'AA:BB'], $body['cliente']);
            $cab = $body['factura']['cabecera'];
            $this->assertSame([$origen->fresh()->erp_cuf, 20.0, 2.6, 24, 3, $nota->id_transaccion, 'facturas@empresa.test'],
                [$cab['numeroAutorizacionCuf'], $cab['montoTotalDevuelto'], $cab['montoEfectivoCreditoDebito'], $cab['codigoDocumentoSector'], $cab['tipoFacturaDocumento'],
                    $cab['idTransaccion'], $cab['correoElectronico']]);
            $this->assertSame(['nroItem' => 1, 'actividadEconomica' => '620100', 'codigoProductoSin' => 99100, 'codigoProducto' => 'FLETE', 'descripcion' => 'SERVICIO DE ENVIO GUIA G-1',
                'cantidad' => 1.0, 'unidadMedida' => 58, 'precioUnitario' => 20.0, 'montoDescuento' => 0.0, 'subTotal' => 20.0], $body['factura']['detalle'][0]);
            // Lo devuelto queda como detalle de la nota, y el PDF es el de una nota de crédito-débito.
            $this->assertSame(['DEVOLUCION', 20.0], [$nota->detalle[0]->concepto, (float) $nota->detalle[0]->subtotal]);
            $d = app(RepresentacionGrafica::class)->datos($nota);
            $this->assertTrue($d['nota_credito']);
            $this->assertSame(['33520', 2.6], [$d['origen']['numero'], $d['credito_fiscal']]);
            $this->assertSame(200, app(RepresentacionGrafica::class)->pdf($nota)->getStatusCode());

            // Nota de débito por re-peso: una factura común (sector 1) con la línea de ajuste.
            $debito = Factura::create(['nit_ci' => '4844775', 'razon_social' => 'PRUEBA STAGE CARGO', 'tipo' => 'NOTA_DEBITO', 'factura_origen_id' => $origen->id,
                'importe_total' => 5, 'sucursal_id' => $sucursal]);
            $debito->agregarLinea('AJUSTE', 5, referencia: 'G-1');
            $this->assertSame(1, $debito->fresh()->documento_sector);
            $this->enviar($debito->id);
            $this->assertSame('EMITIDA', $debito->fresh()->estado);
            $cab = self::enviados('api_facturar')->last()['factura']['cabecera'];
            $this->assertSame([1, 1, 5.0], [$cab['codigoDocumentoSector'], $cab['tipoFacturaDocumento'], $cab['montoTotal']]);
            $this->assertSame('AJUSTE POR RE-PESO GUIA G-1', self::enviados('api_facturar')->last()['factura']['detalle'][0]['descripcion']);
        });
    }

    public function test_anulacion_con_motivo_reversion_nit_y_reenvio_con_excepcion(): void
    {
        $sucursal = $this->empresaLista('test-sa-fac-anular');
        $admin = $this->token('admin@test-sa-fac-anular.test');
        $f = "{$this->base}/facturas";

        [$emitida, $nota, $rechazada] = $this->tenant->run(function () use ($sucursal) {
            $e = $this->factura($sucursal, ['estado' => 'EMITIDA', 'erp_numero' => '1', 'erp_cuf' => 'CUF-1', 'emitida_en' => now()]);
            $n = Factura::create(['nit_ci' => '4844775', 'razon_social' => 'X', 'tipo' => 'NOTA_CREDITO', 'factura_origen_id' => $e->id, 'importe_total' => 5,
                'estado' => 'EMITIDA', 'erp_numero' => '2', 'erp_cuf' => 'CUF-NOTA', 'sucursal_id' => $sucursal]);
            $r = $this->factura($sucursal, ['nit_ci' => '1020304050', 'tipo_documento' => 'NIT', 'estado' => 'RECHAZADA', 'error_tipo' => 'RECHAZO',
                'erp_respuesta' => self::fixture('facturar_nit_invalido'), 'ultimo_error' => 'EL NIT ENVIADO NO ES VALIDO']);

            return [$e->id, $n->id, $r->id];
        });
        tenancy()->end();

        Http::fake([
            self::URL.'/token' => Http::response(self::fixture('token')),
            self::URL.'/api_consulta_motivos*' => Http::response(self::fixture('motivos')),
            self::URL.'/api_anular_credito_debito*' => Http::response(self::fixture('anular')),
            self::URL.'/api_anular?*' => Http::sequence()->push(self::fixture('facturar_rechazo'), 403)->push(self::fixture('anular'))->push(self::fixture('anular_repetida'), 403),
            self::URL.'/api_reversion*' => Http::response(self::fixture('reversion')),
            self::URL.'/api_consultar_nit*' => Http::sequence()->push(self::fixture('nit_valido'))->push(self::fixture('nit_invalido'), 403),
            self::URL.'/api_facturar?*' => Http::response(self::fixture('facturar_excepcion')),
        ]);

        // Motivos del SIN (del catálogo de ERPbo).
        $this->como($admin)->getJson("{$f}/motivos-anulacion")->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.2', ['codigo' => 3, 'descripcion' => 'DATOS DE EMISION INCORRECTOS']);

        // Anular: el motivo tiene que ser del SIN; si ERPbo la rechaza no se anula; con 905, ANULADA con el código.
        $this->como($admin)->postJson("{$f}/{$emitida}/anular", ['motivo' => 'x', 'codigo_motivo' => 9])->assertUnprocessable()->assertJsonValidationErrors('codigo_motivo');
        $this->como($admin)->postJson("{$f}/{$emitida}/anular", ['motivo' => 'Monto mal cargado', 'codigo_motivo' => 3])->assertUnprocessable()
            ->assertJsonValidationErrors('factura');
        $this->como($admin)->postJson("{$f}/{$emitida}/anular", ['motivo' => 'Monto mal cargado', 'codigo_motivo' => 3])->assertOk()
            ->assertJsonPath('data.estado', 'ANULADA')->assertJsonPath('data.codigo_motivo_anulacion', 3);
        $this->assertSame(['nit' => '403519029', 'cuf' => 'CUF-1', 'codigoMotivo' => 3], self::enviados('api_anular')->last()['cliente']);

        // Revertir: vuelve a EMITIDA. Si ya estaba anulada en ERPbo (721), cuenta como anulada.
        $this->como($admin)->postJson("{$f}/{$emitida}/revertir-anulacion")->assertOk()->assertJsonPath('data.estado', 'EMITIDA')
            ->assertJsonPath('data.motivo_anulacion', null);
        $this->como($admin)->postJson("{$f}/{$emitida}/revertir-anulacion")->assertUnprocessable();
        $this->como($admin)->postJson("{$f}/{$emitida}/anular", ['motivo' => 'Otra vez'])->assertOk()->assertJsonPath('data.codigo_motivo_anulacion', 1);

        // La nota de crédito se anula por su propio endpoint.
        $this->como($admin)->postJson("{$f}/{$nota}/anular", ['motivo' => 'Nota mal emitida', 'codigo_motivo' => 2])->assertOk()->assertJsonPath('data.estado', 'ANULADA');
        $this->assertSame('CUF-NOTA', self::enviados('api_anular_credito_debito')->last()['cliente']['cuf']);

        // NIT: válido, inválido (con el mensaje para el comprador), mal escrito sin llamar a ERPbo, y en caché.
        $this->como($admin)->postJson("{$f}/verificar-nit", ['nit' => '403519029'])->assertOk()->assertJsonPath('data.estado', 'VALIDO');
        $this->como($admin)->postJson("{$f}/verificar-nit", ['nit' => '1020304050'])->assertOk()->assertJsonPath('data.estado', 'INVALIDO');
        $this->como($admin)->postJson("{$f}/verificar-nit", ['nit' => '12-AB'])->assertOk()->assertJsonPath('data.estado', 'INVALIDO');
        $this->como($admin)->postJson("{$f}/verificar-nit", ['nit' => '403519029'])->assertOk()->assertJsonPath('data.estado', 'VALIDO');
        $this->assertCount(2, self::enviados('api_consultar_nit'));
        $this->assertSame('1020304050', self::enviados('api_consultar_nit')->last()['cliente']['nitVerificacion']);

        // Rechazada por NIT inválido: el comprador lo confirma y sale con excepción.
        $this->como($admin)->getJson("{$f}/{$rechazada}")->assertOk()->assertJsonPath('data.nit_invalido', true)->assertJsonPath('data.con_excepcion', false);
        $this->como($admin)->postJson("{$f}/{$rechazada}/reintentar", ['con_excepcion' => true])->assertAccepted();
        $this->como($admin)->getJson("{$f}/{$rechazada}")->assertOk()->assertJsonPath('data.estado', 'EMITIDA')->assertJsonPath('data.con_excepcion', true)
            ->assertJsonPath('data.nit_invalido', false);
        $cab = self::enviados('api_facturar')->last()['factura']['cabecera'];
        $this->assertSame([1, 5, '1020304050'], [$cab['codigoExcepcion'], $cab['codigoTipoDocumentoIdentidad'], $cab['numeroDocumento']]);
    }
}
