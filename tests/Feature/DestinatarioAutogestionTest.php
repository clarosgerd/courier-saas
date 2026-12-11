<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\EnlaceDestinatario;
use App\Models\Guia;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Wiring de aplicación de la fase 8 (autogestión del destinatario) --
 * `DestinatarioController` (público, por token) y los 2 endpoints internos
 * de `GuiaController` (generar enlace, registrar un cambio manual vía
 * CALLCENTER). `fn_valida_cambio_destinatario()` y `enlace_destinatario`/
 * `solicitud_cambio_entrega` ya existían desde la fase 8, sin que nada los
 * llamara -- a diferencia de otros tests de este dominio, este sí golpea
 * las rutas HTTP reales (no solo las Actions) porque es justamente la
 * superficie pública nueva la que hace falta verificar de punta a punta.
 */
class DestinatarioAutogestionTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuia(string $tenantId, array $overrides = []): Guia
    {
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);

        return Guia::create([
            ...$overrides,
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
    }

    private function tokenAdmin(string $dominio): string
    {
        User::create(['name' => 'Admin', 'email' => "admin@{$dominio}", 'password' => bcrypt('x'), 'role' => 'admin']);

        return $this->postJson("http://{$dominio}.courier-saas.test/api/login", ['email' => "admin@{$dominio}", 'password' => 'x'])->json('token');
    }

    public function test_ver_la_guia_por_el_token_del_enlace_sin_sesion(): void
    {
        $tenant = $this->createTenant('test-destinatario-ver');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia('test-destinatario-ver');
        [, $token] = EnlaceDestinatario::generarPara($guia, '70000000');
        tenancy()->end();

        $this->getJson("http://test-destinatario-ver.courier-saas.test/api/destinatario/{$token}")
            ->assertOk()
            ->assertJsonPath('data.numero', $guia->numero)
            ->assertJsonPath('data.puede_pedir_cambios', true);
    }

    public function test_un_token_invalido_o_vencido_da_404(): void
    {
        $tenant = $this->createTenant('test-destinatario-404');
        tenancy()->initialize($tenant);
        tenancy()->end();

        $this->getJson('http://test-destinatario-404.courier-saas.test/api/destinatario/token-que-no-existe')
            ->assertNotFound();
    }

    public function test_cambio_de_fecha_por_autoservicio_se_aplica_directo(): void
    {
        // Lunes 10:00 en La Paz, antes del corte: las fechas ofrecidas no dependen de la hora en que corre la suite.
        $this->travelTo(Carbon::parse('2026-12-07 14:00:00'));
        $tenant = $this->createTenant('test-destinatario-fecha');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia('test-destinatario-fecha');
        [, $token] = EnlaceDestinatario::generarPara($guia, '70000000');
        tenancy()->end();

        $this->postJson("http://test-destinatario-fecha.courier-saas.test/api/destinatario/{$token}/cambios", [
            'tipo' => 'FECHA', 'nueva_fecha' => '2026-12-09',
        ])->assertCreated()->assertJsonPath('data.estado', 'APLICADA');
    }

    public function test_autoservicio_rechaza_pedir_cambio_de_direccion_sin_llegar_a_la_bd(): void
    {
        $tenant = $this->createTenant('test-destinatario-sin-direccion');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia('test-destinatario-sin-direccion');
        [, $token] = EnlaceDestinatario::generarPara($guia, '70000000');
        tenancy()->end();

        $this->postJson("http://test-destinatario-sin-direccion.courier-saas.test/api/destinatario/{$token}/cambios", [
            'tipo' => 'DIRECCION', 'nueva_direccion_id' => 999999,
        ])->assertStatus(422);

        tenancy()->initialize($tenant);
        $this->assertSame(0, $guia->solicitudesCambioEntrega()->count());
    }

    public function test_un_agente_genera_un_enlace_nuevo_y_funciona_de_punta_a_punta(): void
    {
        $tenant = $this->createTenant('test-destinatario-enlace-agente');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia('test-destinatario-enlace-agente');
        $adminToken = $this->tokenAdmin('test-destinatario-enlace-agente');
        tenancy()->end();

        $token = $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("http://test-destinatario-enlace-agente.courier-saas.test/api/shipments/{$guia->id}/enlace-destinatario", ['celular' => '70000000'])
            ->assertCreated()
            ->json('data.token');

        $this->getJson("http://test-destinatario-enlace-agente.courier-saas.test/api/destinatario/{$token}")
            ->assertOk()
            ->assertJsonPath('data.numero', $guia->numero);
    }

    public function test_un_agente_registra_un_cambio_de_direccion_por_callcenter_sin_otp(): void
    {
        $tenant = $this->createTenant('test-destinatario-callcenter');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia('test-destinatario-callcenter');
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $direccion = Direccion::create(['cliente_id' => $guia->cliente_id, 'ciudad_id' => $ciudad->id, 'calle' => 'x', 'punto' => [-63.18, -17.78]]);
        $adminToken = $this->tokenAdmin('test-destinatario-callcenter');
        tenancy()->end();

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("http://test-destinatario-callcenter.courier-saas.test/api/shipments/{$guia->id}/cambios-entrega", [
                'tipo' => 'DIRECCION', 'nueva_direccion_id' => $direccion->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.estado', 'APLICADA')
            ->assertJsonPath('data.canal', 'CALLCENTER');
    }

    public function test_cambio_de_direccion_en_guia_asegurada_queda_pendiente_de_aprobacion_incluso_por_callcenter(): void
    {
        $tenant = $this->createTenant('test-destinatario-callcenter-seguro');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuia('test-destinatario-callcenter-seguro', ['asegurado' => true, 'valor_declarado' => 500]);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $direccion = Direccion::create(['cliente_id' => $guia->cliente_id, 'ciudad_id' => $ciudad->id, 'calle' => 'x', 'punto' => [-63.18, -17.78]]);
        $adminToken = $this->tokenAdmin('test-destinatario-callcenter-seguro');
        tenancy()->end();

        $this->withHeader('Authorization', "Bearer {$adminToken}")
            ->postJson("http://test-destinatario-callcenter-seguro.courier-saas.test/api/shipments/{$guia->id}/cambios-entrega", [
                'tipo' => 'DIRECCION', 'nueva_direccion_id' => $direccion->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.estado', 'PENDIENTE_APROBACION');
    }
}
