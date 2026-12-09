<?php

namespace Tests\Feature\StageCli;

use App\Models\CobroQr;
use App\Models\Pago;
use App\Support\Pagos\ConfigPasarelaQr;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Cobro con QR real: SIP de MC4 con las credenciales de la empresa (StageADMIN → Integraciones →
 * Cobro con QR), el QR del envío, el aviso de pago por el webhook, la consulta de respaldo y la
 * inhabilitación de los QR reemplazados o vencidos.
 */
class PasarelaQrSipTest extends StageCliTestCase
{
    use PreparaEnvios;

    private const AUTH = 'https://sip.test/autenticacion/v1/';

    private const API = 'https://sip.test/api/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.qr.driver' => 'sip', 'services.qr.sip.auth_url' => self::AUTH, 'services.qr.sip.api_url' => self::API]);
        Cache::flush();
    }

    /** JWT de mentira con `exp` (SIP lo da así; se cachea hasta un minuto antes). */
    private static function jwt(): string
    {
        $b = fn (array $a) => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');

        return $b(['alg' => 'HS256']).'.'.$b(['exp' => time() + 3600]).'.firma';
    }

    /** @param  list<array<string, mixed>>  $estados  respuestas de estadoTransaccion, en orden */
    private function fakeSip(array $estados = []): void
    {
        $qr = 0;
        Http::fake([
            self::AUTH.'generarToken' => Http::response(['codigo' => 'OK', 'mensaje' => 'ok', 'objeto' => ['token' => self::jwt()]]),
            self::API.'generaQr' => function () use (&$qr) {
                $qr++;

                return Http::response(['codigo' => '0000', 'mensaje' => 'ok', 'objeto' => ['imagenQr' => 'iVBORw0KGgo=', 'idQr' => "QR-{$qr}", 'fechaVencimiento' => '01/12/2026']]);
            },
            self::API.'inhabilitarPago' => Http::response(['codigo' => '0000', 'mensaje' => 'ok']),
            self::API.'estadoTransaccion' => Http::sequence(array_map(fn ($e) => ['codigo' => '0000', 'objeto' => $e], $estados))
                ->whenEmpty(Http::response(['codigo' => '0000', 'objeto' => ['estadoActual' => 'PENDIENTE']])),
        ]);
    }

    private function configurarSip(array $extra = []): array
    {
        $this->usuario('admin@qr-sip.test');
        $admin = $this->token('admin@qr-sip.test');

        return $this->como($admin)->putJson("{$this->base}/admin/empresa/integraciones/qr", [
            'proveedor' => 'SIP', 'username' => 'courier_demo', 'password' => 'clave-sip', 'apikey' => 'ak-auth', 'apikey_servicio' => 'ak-serv',
        ] + $extra)->assertOk()->json('data');
    }

    public function test_configuracion_desde_stageadmin_sin_exponer_secretos(): void
    {
        $this->preparar('test-qr-sip-config');
        $this->usuario('admin@qr-sip.test');
        $this->usuario('caja@qr-sip.test', 'cajero');
        $admin = $this->token('admin@qr-sip.test');
        $u = "{$this->base}/admin/empresa/integraciones/qr";

        $this->como($admin)->getJson($u)->assertOk()->assertJsonPath('data.configurada', false)->assertJsonPath('data.driver', 'sip');
        // La primera vez los secretos son obligatorios.
        $this->como($admin)->putJson($u, ['proveedor' => 'SIP', 'username' => 'courier_demo'])->assertUnprocessable()
            ->assertJsonValidationErrors(['password', 'apikey', 'apikey_servicio']);
        $d = $this->como($admin)->putJson($u, [
            'proveedor' => 'SIP', 'username' => 'courier_demo', 'password' => 'clave-sip', 'apikey' => 'ak-auth', 'apikey_servicio' => 'ak-serv',
            'callback_usuario' => 'mc4',
        ])->assertUnprocessable()->assertJsonValidationErrors('callback_password');
        $d = $this->como($admin)->putJson($u, [
            'proveedor' => 'SIP', 'username' => 'courier_demo', 'password' => 'clave-sip', 'apikey' => 'ak-auth', 'apikey_servicio' => 'ak-serv',
        ])->assertOk()->assertJsonPath('data.configurada', true)->assertJsonPath('data.proveedor_nombre', 'SIP (MC4)')
            ->assertJsonPath('data.secretos', ['password' => true, 'apikey' => true, 'apikey_servicio' => true, 'callback_password' => false]);
        $this->assertStringNotContainsString('clave-sip', $d->getContent());
        $this->assertStringNotContainsString('ak-serv', $d->getContent());
        $callback = $d->json('data.callback_url');
        $this->assertStringContainsString('/api/webhooks/qr/sip/', $callback);

        // Cambiar el usuario sin mandar los secretos: se conservan, y el token del aviso no cambia.
        $this->como($admin)->putJson($u, ['proveedor' => 'SIP', 'username' => 'otro_usuario'])->assertOk()
            ->assertJsonPath('data.username', 'otro_usuario')->assertJsonPath('data.callback_url', $callback);
        $c = $this->tenant->run(fn () => ConfigPasarelaQr::de(tenant()));
        tenancy()->end();
        $this->assertSame('clave-sip', $c['password']);
        // Guardado encriptado: en la tabla no está en claro.
        $this->assertStringNotContainsString('clave-sip', (string) DB::table('tenants')->where('id', $this->tenant->id)->value('qr_gateway_config'));

        // Probar conexión: pide un token a SIP.
        $this->fakeSip();
        $this->como($admin)->postJson("{$this->base}/admin/empresa/integraciones/qr/probar")->assertOk()
            ->assertJsonPath('data.estado', 'OK')->assertJsonPath('data.detalle', 'SIP (MC4) aceptó las credenciales del usuario otro_usuario.');
        Http::assertSent(fn (Request $r) => $r->url() === self::AUTH.'generarToken' && $r->hasHeader('apikey', 'ak-auth') && $r['password'] === 'clave-sip');

        $this->como($this->token('caja@qr-sip.test'))->getJson($u)->assertForbidden();
        $this->como($admin)->deleteJson($u)->assertOk()->assertJsonPath('data.configurada', false);
        $this->como($admin)->postJson("{$this->base}/admin/empresa/integraciones/qr/probar")->assertJsonPath('data.estado', 'NO_CONFIGURADA');
    }

    public function test_qr_del_envio_pagado_por_el_aviso_de_sip(): void
    {
        $this->preparar('test-qr-sip-aviso');
        $config = $this->configurarSip(['callback_usuario' => 'mc4', 'callback_password' => 'aviso-secreto']);
        $this->fakeSip();

        $r = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio())->assertCreated()
            ->assertJsonPath('data.qr.qr', 'data:image/png;base64,iVBORw0KGgo=');
        $codigo = $r->json('data.qr.codigo');
        $guia = $r->json('data.guia.id');
        Http::assertSent(fn (Request $q) => $q->url() === self::API.'generaQr' && $q['alias'] === $codigo && $q['monto'] == 40
            && $q['moneda'] === 'BOB' && $q['callback'] === $config['callback_url'] && $q['detalleGlosa'] === 'Envio '.$r->json('data.guia.numero')
            && $q['fechaVencimiento'] === '01/12/2026' && $q->hasHeader('apikeyServicio', 'ak-serv') && str_starts_with($q->header('Authorization')[0], 'Bearer '));
        // En SIP no se simula: el pago lo avisa el banco.
        $this->como($this->token)->postJson("{$this->base}/cli/pagos-qr/{$codigo}/simular-pago")->assertNotFound();

        $aviso = ['alias' => $codigo, 'idQr' => 'QR-1', 'numeroOrdenOriginante' => 'ORD-778', 'monto' => 40, 'moneda' => 'BOB'];
        $url = parse_url($config['callback_url'], PHP_URL_PATH);
        $this->postJson("{$this->base}".substr($url, 4).'x', $aviso)->assertUnauthorized()->assertJsonPath('codigo', '9999');
        $this->postJson("{$this->base}".substr($url, 4), $aviso)->assertUnauthorized(); // falta el Basic Auth
        $this->withBasicAuth('mc4', 'mal')->postJson("{$this->base}".substr($url, 4), $aviso)->assertUnauthorized();
        $this->withBasicAuth('mc4', 'aviso-secreto')->postJson("{$this->base}".substr($url, 4), ['alias' => 'no-existe'] + $aviso)->assertNotFound();
        $this->withBasicAuth('mc4', 'aviso-secreto')->postJson("{$this->base}".substr($url, 4), $aviso)->assertOk()
            ->assertExactJson(['codigo' => '0000', 'mensaje' => 'Registro Exitoso']);
        // El reintento de SIP no duplica el pago.
        $this->withBasicAuth('mc4', 'aviso-secreto')->postJson("{$this->base}".substr($url, 4), $aviso)->assertOk();

        $this->flushHeaders();
        $this->como($this->token)->getJson("{$this->base}/cli/envios/{$guia}/qr")->assertOk()->assertJsonPath('data.estado', 'PAGADO');
        $this->tenant->run(function () use ($codigo) {
            $this->assertSame(1, Pago::where('medio', 'QR')->count());
            $this->assertSame('ORD-778', Pago::value('referencia_externa'));
            $this->assertSame('SIP', CobroQr::where('codigo', $codigo)->value('proveedor'));
        });
    }

    public function test_consulta_de_respaldo_reemplazo_y_vencimiento(): void
    {
        $this->preparar('test-qr-sip-consulta');
        $this->configurarSip();
        $this->fakeSip([['estadoActual' => 'PENDIENTE'], ['estadoActual' => 'PAGADO', 'numeroOrdenOriginante' => 'ORD-9', 'idQr' => 'QR-2']]);
        $this->flushHeaders();

        $guia = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio())->assertCreated()->json('data.guia.id');
        $q = "{$this->base}/cli/envios/{$guia}/qr";
        $primero = $this->como($this->token)->getJson($q)->assertJsonPath('data.estado', 'ESPERANDO')->json('data.codigo');

        // Pedir otro QR anula el anterior y lo inhabilita en SIP.
        $segundo = $this->como($this->token)->postJson($q)->assertCreated()->json('data.codigo');
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'inhabilitarPago' && $r['alias'] === $primero);
        $this->tenant->run(fn () => $this->assertSame('ANULADO', CobroQr::where('codigo', $primero)->value('estado')));
        tenancy()->end();

        // Si el aviso no llega, la consulta a SIP lo da por pagado.
        $this->como($this->token)->getJson($q)->assertJsonPath('data.codigo', $segundo)->assertJsonPath('data.estado', 'PAGADO');
        $this->tenant->run(fn () => $this->assertSame('ORD-9', Pago::value('referencia_externa')));
        tenancy()->end();

        // Un QR que vence (10 minutos) se inhabilita en SIP.
        $tercero = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio())->assertCreated()->json('data.guia.id');
        $alias = $this->como($this->token)->getJson("{$this->base}/cli/envios/{$tercero}/qr")->json('data.codigo');
        $this->travel(11)->minutes();
        $this->como($this->token)->getJson("{$this->base}/cli/envios/{$tercero}/qr")->assertJsonPath('data.estado', 'VENCIDO');
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'inhabilitarPago' && $r['alias'] === $alias);
    }

    public function test_sin_configurar_o_con_sip_caido_el_envio_se_crea_sin_qr(): void
    {
        $this->preparar('test-qr-sip-sin-config');

        // Sin credenciales: el envío se crea igual (sin QR) y pedir el QR explica por qué.
        $guia = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio())->assertCreated()
            ->assertJsonPath('data.qr', null)->json('data.guia.id');
        $this->como($this->token)->postJson("{$this->base}/cli/envios/{$guia}/qr")->assertUnprocessable()->assertJsonPath('codigo', 'QR_NO_CONFIGURADO');

        // SIP no responde bien: 503 y no queda ningún cobro a medias.
        $this->configurarSip();
        $this->flushHeaders();
        Http::fake([
            self::AUTH.'generarToken' => Http::response(['codigo' => 'OK', 'objeto' => ['token' => self::jwt()]]),
            self::API.'generaQr' => Http::response(['codigo' => '1001', 'mensaje' => 'Servicio no disponible']),
        ]);
        $this->como($this->token)->postJson("{$this->base}/cli/envios/{$guia}/qr")->assertStatus(503)->assertJsonPath('codigo', 'QR_NO_DISPONIBLE');
        $this->tenant->run(fn () => $this->assertSame(0, CobroQr::count()));
    }
}
