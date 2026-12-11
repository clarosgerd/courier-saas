<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\EnviarFacturaErp;
use App\Models\Factura;
use App\Models\IntegracionLog;
use App\Models\Tenant;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\FacturadorNoConfigurado;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorErpbo;
use App\Support\Facturacion\FacturadorNoDisponible;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * ERPbo (bloque 1): credenciales de la empresa, "Probar conexión" real, cliente HTTP (token,
 * reintento con token vencido, caídas) y bitácora `integracion_log`. Las respuestas de ERPbo son
 * las reales del entorno de pruebas (`tests/Fixtures/erpbo`, de `php artisan erpbo:sondear`).
 */
class FacturacionErpboTest extends StageAdminTestCase
{
    private const URL = 'https://erpbo.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.erpbo.url' => self::URL, 'services.facturacion.driver' => 'erpbo']);
        Cache::flush();
    }

    private static function fixture(string $nombre): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/erpbo/{$nombre}.json")), true);
    }

    public function test_credenciales_de_la_empresa_y_probar_conexion(): void
    {
        $this->empresa('test-sa-erpbo');
        $this->usuario('admin@sa-erpbo.test');
        $this->usuario('caja@sa-erpbo.test', 'cajero');
        $admin = $this->token('admin@sa-erpbo.test');
        $c = "{$this->base}/admin/empresa/integraciones/facturacion";

        $this->como($admin)->getJson($c)->assertOk()
            ->assertJsonPath('data.configurada', false)->assertJsonPath('data.driver', 'erpbo')->assertJsonPath('data.url', self::URL);
        $this->como($admin)->postJson("{$this->base}/admin/empresa/integraciones/facturacion/probar")->assertOk()
            ->assertJsonPath('data.estado', 'NO_CONFIGURADA');

        // La primera vez la contraseña es obligatoria; el NIT son solo números.
        $datos = ['nit' => '1020304050', 'usuario' => 'courier.demo', 'imeimac' => '56:3C:43:56:C7:B8'];
        $this->como($admin)->putJson($c, $datos)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->como($admin)->putJson($c, [...$datos, 'nit' => '10-20', 'password' => 'x'])->assertJsonValidationErrors('nit');
        $this->como($admin)->putJson($c, [...$datos, 'password' => 'Secreta123'])->assertOk()
            ->assertJsonPath('data.configurada', true)->assertJsonPath('data.nit', '1020304050')
            ->assertJsonPath('data.password_cargada', true)->assertJsonMissingPath('data.password');

        // Encriptada en la base central; sin mandarla se conserva; con otro NIT hay que volver a darla.
        $crudo = DB::connection('pgsql')->table('tenants')->where('id', 'test-sa-erpbo')->value('sin_credentials');
        $this->assertStringNotContainsString('Secreta123', (string) $crudo);
        $this->como($admin)->putJson($c, [...$datos, 'usuario_factura' => 'caja'])->assertOk()->assertJsonPath('data.usuario_factura', 'caja');
        $this->assertSame('Secreta123', json_decode(Tenant::find('test-sa-erpbo')->sin_credentials, true)['password']);
        $this->como($admin)->putJson($c, [...$datos, 'nit' => '99887766'])->assertJsonValidationErrors('password');

        // Probar conexión: token nuevo, sucursales del SIN y estado del servicio (respuestas reales).
        Http::fake([
            // La segunda vez, credenciales rechazadas.
            self::URL.'/token' => Http::sequence()->push(self::fixture('token'))
                ->push(['TRANSACCION' => false, 'DESCRIPCION' => 'USUARIO O CONTRASEÑA INCORRECTOS', 'CODIGO' => 702], 403),
            self::URL.'/api_consulta_sucursales*' => Http::response(self::fixture('sucursales')),
            self::URL.'/api_consulta_estado_servicios*' => Http::response(self::fixture('estado_servicios')),
        ]);
        $this->como($admin)->postJson("{$this->base}/admin/empresa/integraciones/facturacion/probar")->assertOk()
            ->assertJsonPath('data.estado', 'OK')
            ->assertJsonPath('data.detalle', fn ($d) => str_contains($d, 'NIT 1020304050') && str_contains($d, '0 (AVENIDA YEBARA NRO.50 ZONA VILLA SALOME)')
                && str_contains($d, 'SERVICIOS DE FACTURACION EN LINEA'));
        Http::assertSent(fn ($r) => $r->url() === self::URL.'/token' && $r['cliente']['password'] === 'Secreta123' && $r['cliente']['nit'] === '1020304050');
        Http::assertSent(fn ($r) => str_starts_with($r->url(), self::URL.'/api_consulta_sucursales?token=TOKEN-DE-PRUEBA') && $r['cliente'] === ['nit' => '1020304050']);

        // Cada llamada queda en la bitácora, sin la contraseña.
        $this->tenant->run(function () {
            $this->assertSame(['token', 'catalogo.sucursales', 'estado_servicios'], IntegracionLog::orderBy('id')->pluck('operacion')->all());
            $token = IntegracionLog::where('operacion', 'token')->first();
            $this->assertSame('***', $token->request['cliente']['password']);
            $this->assertSame('***', $token->response['TOKEN']);
            $this->assertTrue(IntegracionLog::where('operacion', 'estado_servicios')->value('ok'));
            $this->assertSame('730', IntegracionLog::where('operacion', 'estado_servicios')->value('codigo'));
        });
        tenancy()->end();

        // Credenciales rechazadas: ERROR con el motivo de ERPbo.
        $this->como($admin)->postJson("{$this->base}/admin/empresa/integraciones/facturacion/probar")->assertOk()
            ->assertJsonPath('data.estado', 'ERROR')->assertJsonPath('data.detalle', fn ($d) => str_contains($d, 'USUARIO O CONTRASEÑA INCORRECTOS'));

        $this->como($this->token('caja@sa-erpbo.test'))->getJson($c)->assertForbidden();
        $this->como($admin)->deleteJson($c)->assertOk()->assertJsonPath('data.configurada', false);
        $this->assertNull(Tenant::find('test-sa-erpbo')->sin_credentials);
    }

    public function test_cliente_token_vencido_caidas_catalogos_y_factura_sin_configurar(): void
    {
        $this->empresa('test-sa-erpbo-cli');
        $this->tenant->run(function () {
            $erp = new ErpboCliente(['nit' => '403519029', 'usuario' => 'u', 'password' => 'p', 'imeimac' => 'm'], 'prueba');

            // Token en caché; si ERPbo dice que no existe (700) se pide otro y se reintenta una vez.
            Http::fake([
                self::URL.'/token' => Http::sequence()->push(['TRANSACCION' => true, 'TOKEN' => 'T1'])->push(['TRANSACCION' => true, 'TOKEN' => 'T2']),
                self::URL.'/api_consulta_motivos*' => Http::sequence()->push(self::fixture('token_malo'), 403)->push(self::fixture('motivos')),
                self::URL.'/api_consulta_productos_sin*' => Http::response(self::fixture('productos_sin')),
            ]);
            $motivos = $erp->catalogo('motivos');
            $this->assertContains(['codigo' => '1', 'descripcion' => 'FACTURA MAL EMITIDA'], $motivos);
            Http::assertSent(fn ($r) => str_contains($r->url(), 'api_consulta_motivos?token=T2'));
            $this->assertSame('T2', $erp->token());

            // Productos SIN: "código|actividad" separado, sin repetir la actividad en el nombre. En caché.
            // El mismo código puede repetirse en varias actividades: se identifica por los dos.
            $prod = collect($erp->catalogo('productos_sin'))->where('codigo', '99100')->firstWhere('actividad', '620100');
            $this->assertSame(['codigo' => '99100', 'descripcion' => 'OTROS PRODUCTOS O SERVICIOS ALCANZADOS POR EL IVA', 'actividad' => '620100'], $prod);
            $erp->catalogo('productos_sin');
            Http::assertSentCount(5); // 2 tokens, 2 motivos, 1 productos

            // Caídas: sin respuesta o 5xx → no disponible (la cola reintenta). Un rechazo vuelve como respuesta.
            Http::fake([
                self::URL.'/api_facturar*' => Http::sequence()
                    ->pushFailedConnection()
                    ->push(self::fixture('nota_credito_no_habilitada'), 500)
                    ->push(self::fixture('facturar_rechazo'), 403),
            ]);
            foreach ([ConnectionException::class, 'ERPbo'] as $caso) {
                try {
                    $erp->facturar(['x' => 1], null);
                    $this->fail("Esperaba FacturadorNoDisponible ({$caso})");
                } catch (FacturadorNoDisponible $e) {
                    $this->assertNotEmpty($e->getMessage());
                }
            }
            $r = $erp->facturar(['cliente' => ['password' => 'p']], null);
            $this->assertFalse($r->ok);
            $this->assertSame(403, $r->http);
            $this->assertStringStartsWith('EL CALCULO DEL MONTO TOTAL', $r->mensaje());
            $this->assertSame('***', IntegracionLog::where('operacion', 'facturar')->latest('id')->first()->request['cliente']['password']);
            $this->assertStringStartsWith('Sin respuesta', IntegracionLog::where('operacion', 'facturar')->orderBy('id')->first()->descripcion);

            // Con ERPbo elegido y sin credenciales, la factura no se emite: queda PENDIENTE con el aviso.
            $this->assertInstanceOf(FacturadorNoConfigurado::class, app(FacturadorElectronico::class));
            $f = Factura::create(['nit_ci' => '0', 'razon_social' => 'S/N', 'tipo' => 'INDIVIDUAL', 'importe_total' => 10]);
            (new EnviarFacturaErp($f->id))->handle(app(FacturadorElectronico::class));
            $this->assertSame('PENDIENTE', $f->fresh()->estado);
            $this->assertSame(FacturadorNoConfigurado::MENSAJE, $f->fresh()->ultimo_error);

            // Con credenciales, el facturador real.
            tenant()->update(['sin_credentials' => json_encode(['nit' => '1', 'usuario' => 'u', 'password' => 'p', 'imeimac' => 'm'])]);
            $this->assertInstanceOf(FacturadorErpbo::class, app(FacturadorElectronico::class));
        });
    }
}
