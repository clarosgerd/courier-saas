<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\EnviarFacturaErp;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Factura;
use App\Models\Parametro;
use App\Support\Facturacion\CodigosSin;
use App\Support\Facturacion\ColaFacturas;
use App\Support\Facturacion\Erpbo\ArmadorFacturaErpbo;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorNoDisponible;
use App\Support\Facturacion\FacturadorSimulado;
use App\Support\Facturacion\RepresentacionGrafica;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * ERPbo (bloque 3): emisión real. El body sale de la factura y los códigos SIN, viaja con el uuid
 * de la factura como `idTransaccion` (reintentar no duplica), y lo validado queda con número, CUF,
 * fecha y XML firmado; el PDF lo arma la plataforma y se abre por enlace firmado. Un barrido
 * recupera las facturas trabadas o sin respuesta.
 */
class FacturacionEmisionTest extends StageAdminTestCase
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

    /** Empresa con credenciales y códigos SIN, y una sucursal con su código del SIN. */
    private function empresaLista(string $id): int
    {
        $this->empresa($id);
        $this->usuario("admin@{$id}.test");

        return $this->tenant->run(function () {
            tenant()->update(['sin_credentials' => json_encode(['nit' => '403519029', 'usuario' => 'user.demo', 'password' => 'secreta', 'imeimac' => 'AA:BB', 'usuario_factura' => 'caja1'])]);
            Parametro::create(['clave' => 'facturacion.actividad', 'valor' => '620100']);
            Parametro::create(['clave' => 'facturacion.codigo_producto_sin', 'valor' => 99100]);
            Parametro::create(['clave' => 'datos.email', 'valor' => 'facturas@empresa.test']);
            $vvi = Ciudad::where('codigo', 'VVI')->first();

            return Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'Av. Busch 1',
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

    public function test_emision_idempotente_xml_y_pdf_por_enlace_firmado(): void
    {
        $sucursal = $this->empresaLista('test-sa-fac-emi');
        $admin = $this->token('admin@test-sa-fac-emi.test');

        $id = $this->tenant->run(function () use ($sucursal) {
            Http::fake([
                self::URL.'/token' => Http::response(self::fixture('token')),
                self::URL.'/api_facturar*' => Http::sequence()->push(self::fixture('nota_credito_no_habilitada'), 500)->push(self::fixture('facturar')),
            ]);
            $f = $this->factura($sucursal);

            // ERPbo caído: PENDIENTE por conexión (aviso en StageADMIN), la cola reintenta.
            $this->enviar($f->id);
            $this->assertSame(['PENDIENTE', 'CONEXION'], [$f->fresh()->estado, $f->fresh()->error_tipo]);

            return $f->id;
        });
        tenancy()->end();
        $this->como($admin)->getJson("{$this->base}/facturas")->assertOk()->assertJsonPath('meta.erp_con_problemas', true)
            ->assertJsonPath('data.0.error_tipo', 'CONEXION');

        $this->tenant->run(function () use ($id) {
            // Reintento: VALIDADA, con número, CUF, fecha (La Paz → UTC) y el XML firmado aparte.
            $this->enviar($id);
            $f = Factura::find($id);
            $this->assertSame('EMITIDA', $f->estado);
            $this->assertSame('33520', $f->erp_numero);
            $this->assertSame('1B9C21E8333DB56DFC8C96100979F1FB632A67F6012F69188D967BF74', $f->erp_cuf);
            $this->assertSame('2026-12-11 13:34:54', $f->emitida_en->utc()->format('Y-m-d H:i:s'));
            $this->assertNull($f->error_tipo);
            $this->assertStringStartsWith('<?xml', $f->erp_xml);
            $this->assertArrayNotHasKey('factura_xml_base64', $f->erp_respuesta);
            $this->assertArrayNotHasKey('erp_xml', $f->toArray());
            // Las líneas quedan con los códigos con que se emitieron.
            $this->assertSame(['620100', 99100, 'FLETE'], [$f->detalle[0]->actividad, $f->detalle[0]->codigo_producto_sin, $f->detalle[0]->codigo_producto]);

            // Los dos intentos con el mismo idTransaccion: ERPbo no la duplica.
            $enviados = Http::recorded(fn (Request $r) => str_contains($r->url(), 'api_facturar'))->map(fn ($p) => $p[0]->data());
            $this->assertCount(2, $enviados);
            $this->assertSame([$f->id_transaccion, $f->id_transaccion], $enviados->pluck('factura.cabecera.idTransaccion')->all());
            $body = $enviados->first();
            $this->assertSame(['nit' => '403519029', 'usuario' => 'user.demo', 'password' => 'secreta', 'codigo_documentos_sector_id' => 1,
                'sucursal' => 0, 'pos' => 0, 'actividadEconomica' => '620100', 'imeimac' => 'AA:BB'], $body['cliente']);
            $cab = $body['factura']['cabecera'];
            $this->assertSame([1, '4844775', 1, 35.0, 35.0, 1, 'caja1', 1, 0],
                [$cab['codigoTipoDocumentoIdentidad'], $cab['numeroDocumento'], $cab['codigoMetodoPago'], $cab['montoTotal'], $cab['montoTotalMoneda'],
                    $cab['codigoMoneda'], $cab['usuario'], $cab['codigoDocumentoSector'], $cab['codigoExcepcion']]);
            $this->assertSame(['actividadEconomica' => '620100', 'codigoProductoSin' => 99100, 'codigoProducto' => 'FLETE', 'descripcion' => 'SERVICIO DE ENVIO GUIA G-1',
                'cantidad' => 1.0, 'unidadMedida' => 58, 'precioUnitario' => 35.0, 'montoDescuento' => 0.0, 'subTotal' => 35.0, 'numeroSerie' => '', 'numeroImei' => ''],
                $body['factura']['detalle'][0]);

            // Representación gráfica: emisor y leyenda del XML (bien codificados), monto en letras, QR del SIN.
            $d = app(RepresentacionGrafica::class)->datos($f);
            $this->assertSame(['EERPBO', '403519029', 'CASA MATRIZ'], [$d['emisor']['razon_social'], $d['emisor']['nit'], $d['emisor']['sucursal']]);
            $this->assertSame('TREINTA Y CINCO 00/100 BOLIVIANOS', $d['en_letras']);
            $this->assertStringStartsWith('Ley N° 453', $d['leyenda']);
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $d['qr']);
            $this->assertSame('11/12/2026 09:34 AM', $d['fecha']);
            $this->assertFalse($d['simulada']);
        });
        tenancy()->end();

        // PDF y XML por enlace firmado (se abren sin token); sin firma, no.
        $ficha = $this->como($admin)->getJson("{$this->base}/facturas/{$id}")->assertOk()->assertJsonPath('data.tiene_pdf', true);
        $this->get($ficha->json('data.url_pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');
        $xml = $this->get($ficha->json('data.url_xml'))->assertOk();
        $this->assertStringContainsString('<numeroFactura>33520</numeroFactura>', $xml->getContent());
        $this->get(strtok($ficha->json('data.url_pdf'), '?'))->assertForbidden();
        $this->como($admin)->get("{$this->base}/facturas/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_rechazo_nota_sin_habilitar_y_simulada_con_pdf(): void
    {
        $sucursal = $this->empresaLista('test-sa-fac-rech');
        $admin = $this->token('admin@test-sa-fac-rech.test');

        $simulada = $this->tenant->run(function () use ($sucursal) {
            Http::fake([
                self::URL.'/token' => Http::response(self::fixture('token')),
                self::URL.'/api_facturar*' => Http::response(self::fixture('facturar_rechazo'), 403),
            ]);
            // Rechazo de ERPbo: RECHAZADA con su descripción (se corrige y se reintenta a mano).
            $f = $this->factura($sucursal);
            $this->enviar($f->id);
            $this->assertSame(['RECHAZADA', 'RECHAZO'], [$f->fresh()->estado, $f->fresh()->error_tipo]);
            $this->assertStringStartsWith('EL CALCULO DEL MONTO TOTAL', $f->fresh()->ultimo_error);
            $this->assertNull($f->fresh()->urlDocumento());

            // Las notas todavía no viajan (bloque 4): esperan, sin llamar a ERPbo.
            $nota = Factura::create(['nit_ci' => '4844775', 'razon_social' => 'X', 'tipo' => 'NOTA_CREDITO', 'importe_total' => 10, 'factura_origen_id' => $f->id, 'sucursal_id' => $sucursal]);
            $this->enviar($nota->id);
            $this->assertSame(['PENDIENTE', 'CONFIGURACION'], [$nota->fresh()->estado, $nota->fresh()->error_tipo]);
            Http::assertSentCount(2); // token + el rechazo

            // Consumidor final sin datos: código especial 99002 como NIT con excepción 1 (ERPbo no acepta "S/N"),
            // y el correo de la empresa (ERPbo lo exige). Sin correo en ningún lado, falta configurar.
            $sn = $this->factura($sucursal, ['nit_ci' => '0', 'razon_social' => 'S/N', 'tipo_documento' => null, 'complemento' => '1A']);
            $cab = app(ArmadorFacturaErpbo::class)->armar($sn, ['nit' => '1', 'usuario' => 'u', 'password' => 'p', 'imeimac' => 'm'])['factura']['cabecera'];
            $this->assertSame(['99002', 'CONTROL TRIBUTARIO', 5, 1, null, 'facturas@empresa.test', 'u'],
                [$cab['numeroDocumento'], $cab['nombreRazonSocial'], $cab['codigoTipoDocumentoIdentidad'], $cab['codigoExcepcion'], $cab['complemento'], $cab['correoElectronico'], $cab['usuario']]);
            Parametro::whereKey('datos.email')->delete();
            $this->assertStringStartsWith('Falta el correo de la empresa', app(CodigosSin::class)->faltantes($sn)[0]);
            Parametro::create(['clave' => 'datos.email', 'valor' => 'facturas@empresa.test']);

            // Facturador simulado: también tiene PDF, marcado "sin valor fiscal".
            $s = $this->factura($sucursal);
            (new EnviarFacturaErp($s->id))->handle(new FacturadorSimulado);
            $d = app(RepresentacionGrafica::class)->datos($s->fresh());
            $this->assertTrue($d['simulada']);
            $this->assertNull($d['qr']);

            return $s->id;
        });
        tenancy()->end();

        $url = $this->como($admin)->getJson("{$this->base}/facturas/{$simulada}")->assertOk()->json('data.url_pdf');
        $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->como($admin)->getJson("{$this->base}/facturas/{$simulada}")->assertJsonPath('data.url_xml', null);
    }

    public function test_barrido_de_trabadas_y_reencolado_al_configurar(): void
    {
        $sucursal = $this->empresaLista('test-sa-fac-barr');
        $admin = $this->token('admin@test-sa-fac-barr.test');

        $ids = $this->tenant->run(function () use ($sucursal) {
            $nueva = fn (array $datos, string $creada = '-1 minute') => tap($this->factura($sucursal), function (Factura $f) use ($datos, $creada) {
                $f->forceFill([...$datos, 'created_at' => now()->modify($creada)])->save();
            })->id;

            return [
                'trabada' => $nueva(['estado' => 'ENVIADA', 'intentos' => 1, 'ultimo_intento_en' => now()->subMinutes(20)], '-20 minutes'),
                'enviando' => $nueva(['estado' => 'ENVIADA', 'intentos' => 1, 'ultimo_intento_en' => now()->subMinutes(2)]),
                'sin_salir' => $nueva([], '-15 minutes'),
                'recien' => $nueva([]),
                'caida_vieja' => $nueva(['intentos' => 5, 'error_tipo' => 'CONEXION', 'ultimo_intento_en' => now()->subHours(2)], '-3 hours'),
                'caida_nueva' => $nueva(['intentos' => 1, 'error_tipo' => 'CONEXION', 'ultimo_intento_en' => now()->subMinutes(5)], '-1 hour'),
                'config' => $nueva(['intentos' => 1, 'error_tipo' => 'CONFIGURACION', 'ultimo_intento_en' => now()->subHours(3)], '-3 hours'),
            ];
        });

        Queue::fake();
        // Antes de mandar, el barrido pregunta si el SIN está en línea.
        Http::fake([
            self::URL.'/token' => Http::response(self::fixture('token')),
            self::URL.'/api_consulta_estado_servicios*' => Http::response(self::fixture('estado_servicios')),
        ]);
        $this->tenant->run(function () use ($ids) {
            $this->artisan('facturas:barrer')->expectsOutputToContain('1 trabada(s), 1 sin enviar, 1 sin respuesta de ERPbo. SIN en línea.')->assertSuccessful();
            $this->assertSame('PENDIENTE', Factura::find($ids['trabada'])->estado);
            $this->assertSame('ENVIADA', Factura::find($ids['enviando'])->estado);
        });
        $enviadas = fn () => Queue::pushed(EnviarFacturaErp::class)->map(fn ($j) => $j->facturaId)->sort()->values()->all();
        $this->assertSame([$ids['trabada'], $ids['sin_salir'], $ids['caida_vieja']], $enviadas());
        tenancy()->end();

        // Al guardar la configuración de facturación, vuelve a la cola la que la esperaba.
        $this->como($admin)->putJson("{$this->base}/admin/empresa/facturacion-sin", ['general' => ['actividad' => '620100']])->assertOk();
        $this->assertContains($ids['config'], $enviadas());
        $this->assertSame(1, $this->tenant->run(fn () => app(ColaFacturas::class)->reencolarConfiguracion()));
    }
}
