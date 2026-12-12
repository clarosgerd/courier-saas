<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\User;
use App\Support\WhatsApp\MetaWhatsAppSender;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Autogestión del destinatario (fase 8) -- salida real por WhatsApp.
 * Decisión del usuario: Meta Cloud API, solo salida en esta vuelta (sin
 * webhook de entrada todavía). `WHATSAPP_DRIVER=log` por defecto; `meta`
 * llama de verdad a la Cloud API (`Http::fake()` acá, nunca pega a Meta).
 */
class WhatsAppEnlaceDestinatarioTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuia(): Guia
    {
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);

        return Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
    }

    public function test_generar_el_enlace_sin_proveedor_configurado_usa_el_driver_log_y_no_llama_a_nada_externo(): void
    {
        Http::fake(); // sin respuestas registradas -- cualquier llamada real revienta el test.
        Log::spy();

        $tenant = $this->createTenant('test-wa-log');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia();
        $admin = User::create(['name' => 'A', 'email' => 'a@test-wa-log.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        tenancy()->end();

        $this->postJson("http://test-wa-log.courier-saas.test/api/shipments/{$guia->id}/enlace-destinatario", ['celular' => '70000000'])
            ->assertCreated();

        Http::assertNothingSent();
        Log::shouldHaveReceived('info')->withArgs(fn ($mensaje) => str_contains($mensaje, 'driver log'))->once();
    }

    public function test_generar_el_enlace_con_meta_configurado_llama_a_la_cloud_api_con_la_plantilla_y_el_celular_normalizado(): void
    {
        config([
            'services.whatsapp.driver' => 'meta',
            'services.whatsapp.meta.token' => 'token-de-prueba',
            'services.whatsapp.meta.phone_number_id' => '999',
            'services.whatsapp.plantilla_enlace_destinatario' => 'enlace_destinatario',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.x']]], 200)]);

        $tenant = $this->createTenant('test-wa-meta');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia();
        $admin = User::create(['name' => 'A', 'email' => 'a@test-wa-meta.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        tenancy()->end();

        $this->postJson("http://test-wa-meta.courier-saas.test/api/shipments/{$guia->id}/enlace-destinatario", ['celular' => '70000000'])
            ->assertCreated();

        Http::assertSent(function ($request) use ($guia) {
            return $request->url() === 'https://graph.facebook.com/v21.0/999/messages'
                && $request->hasHeader('Authorization', 'Bearer token-de-prueba')
                && $request['messaging_product'] === 'whatsapp'
                && $request['to'] === '59170000000'
                && $request['type'] === 'template'
                && $request['template']['name'] === 'enlace_destinatario'
                && $request['template']['components'][0]['parameters'][0]['text'] === (string) $guia->numero;
        });
    }

    public function test_un_envio_fallido_de_meta_no_rompe_el_flujo_solo_lo_deja_logueado(): void
    {
        config(['services.whatsapp.driver' => 'meta', 'services.whatsapp.meta.token' => 'x', 'services.whatsapp.meta.phone_number_id' => '999']);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid token']], 401)]);
        Log::spy();

        $tenant = $this->createTenant('test-wa-fallo');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia();
        $admin = User::create(['name' => 'A', 'email' => 'a@test-wa-fallo.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        tenancy()->end();

        $this->postJson("http://test-wa-fallo.courier-saas.test/api/shipments/{$guia->id}/enlace-destinatario", ['celular' => '70000000'])
            ->assertCreated(); // el enlace se genera igual -- mandarlo por WhatsApp es best-effort, no bloquea el flujo real.

        Log::shouldHaveReceived('error')->withArgs(fn ($mensaje) => str_contains($mensaje, 'Meta Cloud API'))->once();
    }

    public function test_el_celular_boliviano_se_normaliza_a_e164_sin_el_mas(): void
    {
        $sender = new MetaWhatsAppSender('token', '999');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => []], 200)]);

        $sender->enviarPlantilla('70000000', 'cualquiera');
        Http::assertSent(fn ($request) => $request['to'] === '59170000000');

        $sender->enviarPlantilla('59170000000', 'cualquiera'); // ya viene con el codigo de pais -- no se duplica.
        Http::assertSent(fn ($request) => $request['to'] === '59170000000');
    }

    public function test_el_codigo_de_acceso_va_en_el_cuerpo_y_en_el_boton_de_copiar(): void
    {
        $sender = new MetaWhatsAppSender('token', '999');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.c']]], 200)]);

        $envio = $sender->enviarCodigo('70000000', 'codigo_acceso', '042913');

        $this->assertTrue($envio->ok);
        Http::assertSent(fn ($request) => $request['template']['name'] === 'codigo_acceso'
            && $request['template']['components'] === [
                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '042913']]],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => '042913']]],
            ]);
    }
}
