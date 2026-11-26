<?php

namespace Tests\Feature\StageCli;

use App\Actions\RecordGuiaEventoAction;
use App\Models\Cliente;
use App\Models\Guia;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

/** StageCLI · CLI-18 Integraciones: API keys de la cuenta y webhook de cambios de estado. */
class IntegracionesTest extends StageCliTestCase
{
    use PreparaEnvios;

    public function test_api_keys_para_la_api_de_comercios_y_webhook(): void
    {
        Http::fake(['https://tienda.example/*' => Http::response(['ok' => true], 200)]);
        $this->preparar('test-cli-integraciones');
        $i = "{$this->base}/cli/integraciones";

        $this->como($this->token)->getJson($i)->assertOk()->assertJsonPath('data.api_keys', [])->assertJsonPath('data.webhook_url', null);

        // Una key: el token completo solo esta vez; después, el prefijo.
        $r = $this->como($this->token)->postJson("{$i}/api-keys", ['nombre' => 'Tienda Shopify'])->assertCreated()
            ->assertJsonPath('data.nombre', 'Tienda Shopify');
        $key = $r->json('data.token');
        $this->assertStringStartsWith($r->json('data.id').'|', $key);
        $this->como($this->token)->getJson($i)->assertJsonCount(1, 'data.api_keys')->assertJsonMissingPath('data.api_keys.0.token')
            ->assertJsonPath('data.api_keys.0.prefijo', fn ($p) => str_starts_with($p, $r->json('data.id').'|') && str_ends_with($p, '…'));

        // Con la key se usa la API de comercios, sobre los envíos de esta cuenta.
        $guia = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['pago' => ['medio' => 'MENSAJERO']]))->json('data.guia.id');
        Auth::forgetGuards();
        $this->withToken($key)->getJson("{$this->base}/merchant/shipments")->assertOk()->assertJsonPath('data.0.id', $guia);
        // El portal sigue entrando con su sesión de siempre.
        $this->como($this->token)->getJson("{$this->base}/cli/me")->assertOk();

        // Webhook: se guarda, se prueba y recibe los cambios de estado.
        $this->como($this->token)->postJson("{$i}/webhook/probar")->assertUnprocessable();
        $this->como($this->token)->putJson("{$i}/webhook", ['url' => 'no-es-url'])->assertUnprocessable();
        $this->como($this->token)->putJson("{$i}/webhook", ['url' => 'https://tienda.example/hooks/courier'])->assertOk()
            ->assertJsonPath('data.webhook_url', 'https://tienda.example/hooks/courier');
        $this->como($this->token)->postJson("{$i}/webhook/probar")->assertOk()->assertJsonPath('data.ok', true);
        $this->tenant->run(fn () => app(RecordGuiaEventoAction::class)->handle(Guia::find($guia), ['estado' => 'REC']));
        tenancy()->end();
        Http::assertSent(fn ($req) => $req->url() === 'https://tienda.example/hooks/courier' && $req['event'] === 'guia.status_updated' && $req['estado'] === 'REC');

        // Revocar: la key deja de servir.
        $this->como($this->token)->deleteJson("{$i}/api-keys/{$r->json('data.id')}")->assertOk();
        Auth::forgetGuards();
        $this->withToken($key)->getJson("{$this->base}/merchant/shipments")->assertUnauthorized();
        $this->como($this->token)->getJson($i)->assertJsonCount(0, 'data.api_keys');
    }

    public function test_solo_el_administrador_de_la_cuenta(): void
    {
        $this->empresa('test-cli-integraciones-admin');
        $s = $this->postJson("{$this->base}/cli/registro", [
            'tipo' => 'CORPORATIVO', 'razon_social' => 'Tienda Kantuta SRL', 'nit' => '1023456027', 'nombre_administrador' => 'Carla Rojas',
            'celular' => '71234521', 'email' => 'carla@kantuta.bo', 'acepta_terminos' => true,
        ])->json('solicitud');
        $carla = $this->postJson("{$this->base}/cli/registro/verificar", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo()])->json('token');
        $this->tenant->run(fn () => Cliente::query()->update(['estado' => 'ACTIVO']));
        tenancy()->end();
        $this->como($carla)->postJson("{$this->base}/cli/usuarios", ['nombre' => 'Juan', 'usuario' => 'juan', 'celular' => '70011223'])->assertCreated();
        $this->travel(46)->seconds();
        $s = $this->postJson("{$this->base}/cli/acceso/codigo", ['tipo' => 'CORPORATIVO', 'nit' => '1023456027', 'usuario' => 'juan', 'celular' => '70011223'])->json('solicitud');
        $juan = $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo('70011223')])->json('token');

        $this->como($juan)->getJson("{$this->base}/cli/integraciones")->assertForbidden()->assertJsonPath('codigo', 'SOLO_ADMIN_CUENTA');
        $this->como($carla)->postJson("{$this->base}/cli/integraciones/api-keys", ['nombre' => 'ERP'])->assertCreated();
    }
}
