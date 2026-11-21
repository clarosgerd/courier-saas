<?php

namespace Tests\Feature;

use App\Actions\RecordGuiaEventoAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Jornada;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * "Cierre de mensajero" sobre `pago`+`jornada` -- diseño nuevo de esta
 * sesión (no una función de Postgres que ya existiera, a diferencia del
 * resto de los wirings). `Settlement`/`SettlementController` (T22) sigue
 * activo en paralelo, sin tocarse -- ver `DeclararArqueoAction` para el
 * porqué de cada decisión de diseño.
 */
class CierreMensajeroTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    /** Hay que crear el usuario con tenancy() todavía inicializado -- users vive por tenant, no en central_db. */
    private function login(string $dominio, string $email): string
    {
        return $this->postJson("http://{$dominio}.courier-saas.test/api/login", ['email' => $email, 'password' => 'x'])->json('token');
    }

    private function crearGuiaCodEntregable(?int $courierId, float $montoCod = 150): Guia
    {
        $branch = Branch::query()->first() ?? Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id,
            'modalidad_pago' => 'COD', 'monto_cod' => $montoCod, 'courier_id' => $courierId,
        ]);
        Pieza::create(['guia_id' => $guia->id, 'estado' => $guia->estado]);

        return $guia;
    }

    public function test_entregar_una_guia_cod_crea_el_pago_y_la_jornada_del_dia(): void
    {
        $tenant = $this->createTenant('test-cierre-pago');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-cierre-pago.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $guia = $this->crearGuiaCodEntregable($mensajero->id);
        $this->actingAs($mensajero, 'sanctum');
        tenancy()->end();

        $this->postJson("http://test-cierre-pago.courier-saas.test/api/shipments/{$guia->id}/record-event", ['estado' => 'ENT'], ['Idempotency-Key' => 'ent-1'])
            ->assertOk();

        tenancy()->initialize($tenant);
        $pago = Pago::first();
        $this->assertSame('COD', $pago->concepto);
        $this->assertSame('EFECTIVO', $pago->medio);
        $this->assertEquals(150, $pago->importe);
        $this->assertSame($mensajero->id, $pago->cobrado_por);
        $jornada = Jornada::first();
        $this->assertSame($mensajero->id, $jornada->user_id);
        $this->assertSame($jornada->id, $pago->jornada_id);
        $this->assertSame('ABIERTA', $jornada->estado);
    }

    /**
     * Bug real encontrado con la suite completa: MerchantApiTest llama a
     * RecordGuiaEventoAction directo, sin pasar por el request autenticado
     * real, para armar sus fixtures -- Auth::id() es null ahí. Sin esto,
     * ResuelveJornadaDelDia reventaba (jornada.user_id no admite null).
     */
    public function test_marcar_ent_sin_un_usuario_autenticado_no_crea_pago_ni_revienta(): void
    {
        $tenant = $this->createTenant('test-cierre-sin-auth');
        tenancy()->initialize($tenant);

        $guia = $this->crearGuiaCodEntregable(null);

        (new RecordGuiaEventoAction)->handle($guia, ['estado' => 'ENT']);

        $this->assertSame(0, Pago::count());
        $this->assertSame(0, Jornada::count());
    }

    public function test_entregar_dos_guias_cod_el_mismo_dia_comparten_la_misma_jornada(): void
    {
        $tenant = $this->createTenant('test-cierre-jornada-compartida');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-cierre-jornada-compartida.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $guia1 = $this->crearGuiaCodEntregable($mensajero->id, 100);
        $guia2 = $this->crearGuiaCodEntregable($mensajero->id, 50);
        $this->actingAs($mensajero, 'sanctum');
        tenancy()->end();

        $this->postJson("http://test-cierre-jornada-compartida.courier-saas.test/api/shipments/{$guia1->id}/record-event", ['estado' => 'ENT'], ['Idempotency-Key' => 'ent-a'])->assertOk();
        $this->postJson("http://test-cierre-jornada-compartida.courier-saas.test/api/shipments/{$guia2->id}/record-event", ['estado' => 'ENT'], ['Idempotency-Key' => 'ent-b'])->assertOk();

        tenancy()->initialize($tenant);
        $this->assertSame(1, Jornada::count());
        $this->assertSame(2, Pago::count());
    }

    public function test_declarar_y_confirmar_el_cierre_sin_diferencia_cuadra_la_jornada(): void
    {
        $tenant = $this->createTenant('test-cierre-ok');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-cierre-ok.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $cajero = User::create(['name' => 'C', 'email' => 'c@test-cierre-ok.test', 'password' => bcrypt('x'), 'role' => 'cajero']);
        $guia = $this->crearGuiaCodEntregable($mensajero->id);
        tenancy()->end();

        // Dos actores distintos en el mismo test -- nunca actingAs() acá, pisa
        // la autenticacion real de cualquier request posterior en todo el test
        // (bug real encontrado escribiendo este mismo test).
        $mensajeroToken = $this->login('test-cierre-ok', 'm@test-cierre-ok.test');
        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson("http://test-cierre-ok.courier-saas.test/api/shipments/{$guia->id}/record-event", ['estado' => 'ENT'], ['Idempotency-Key' => 'ent-1'])
            ->assertOk();

        $arqueoId = $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson('http://test-cierre-ok.courier-saas.test/api/jornada/arqueo', ['importe_entregado' => 150])
            ->assertCreated()
            ->assertJsonPath('data.importe_esperado', '150.00')
            ->assertJsonPath('data.estado', 'DECLARADO')
            ->json('data.id');

        Auth::forgetGuards(); // guard sanctum cachea el user resuelto -- hace falta soltarlo para que el proximo Bearer (del cajero) se vuelva a resolver de verdad.
        $cajeroToken = $this->login('test-cierre-ok', 'c@test-cierre-ok.test');
        $this->withHeader('Authorization', "Bearer {$cajeroToken}")
            ->postJson("http://test-cierre-ok.courier-saas.test/api/arqueos/{$arqueoId}/confirmar")
            ->assertOk()
            ->assertJsonPath('data.estado', 'CONFIRMADO');

        tenancy()->initialize($tenant);
        $this->assertSame('CUADRADA', Jornada::first()->estado);
    }

    public function test_declarar_menos_de_lo_esperado_queda_con_diferencia_y_no_cuadra_la_jornada(): void
    {
        $tenant = $this->createTenant('test-cierre-diferencia');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-cierre-diferencia.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $cajero = User::create(['name' => 'C', 'email' => 'c@test-cierre-diferencia.test', 'password' => bcrypt('x'), 'role' => 'cajero']);
        $guia = $this->crearGuiaCodEntregable($mensajero->id, 200);
        tenancy()->end();

        $mensajeroToken = $this->login('test-cierre-diferencia', 'm@test-cierre-diferencia.test');
        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson("http://test-cierre-diferencia.courier-saas.test/api/shipments/{$guia->id}/record-event", ['estado' => 'ENT'], ['Idempotency-Key' => 'ent-1'])
            ->assertOk();

        $arqueoId = $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson('http://test-cierre-diferencia.courier-saas.test/api/jornada/arqueo', ['importe_entregado' => 180])
            ->assertCreated()
            ->json('data.id');

        Auth::forgetGuards();
        $cajeroToken = $this->login('test-cierre-diferencia', 'c@test-cierre-diferencia.test');
        $this->withHeader('Authorization', "Bearer {$cajeroToken}")
            ->postJson("http://test-cierre-diferencia.courier-saas.test/api/arqueos/{$arqueoId}/confirmar")
            ->assertOk()
            ->assertJsonPath('data.estado', 'CON_DIFERENCIA');

        tenancy()->initialize($tenant);
        $this->assertSame('CERRADA', Jornada::first()->estado); // no cuadrada: se abre un reclamo/ajuste aparte, fuera de este alcance
    }

    public function test_un_mensajero_sin_jornada_abierta_hoy_no_puede_declarar_cierre(): void
    {
        $tenant = $this->createTenant('test-cierre-sin-jornada');
        tenancy()->initialize($tenant);
        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-cierre-sin-jornada.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        tenancy()->end();

        $mensajeroToken = $this->login('test-cierre-sin-jornada', $mensajero->email);
        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson('http://test-cierre-sin-jornada.courier-saas.test/api/jornada/arqueo', ['importe_entregado' => 0])
            ->assertStatus(422);
    }

    public function test_no_se_puede_declarar_dos_veces_la_misma_jornada_ni_confirmar_dos_veces_el_mismo_arqueo(): void
    {
        $tenant = $this->createTenant('test-cierre-doble');
        tenancy()->initialize($tenant);

        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-cierre-doble.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);
        $cajero = User::create(['name' => 'C', 'email' => 'c@test-cierre-doble.test', 'password' => bcrypt('x'), 'role' => 'cajero']);
        $guia = $this->crearGuiaCodEntregable($mensajero->id);
        tenancy()->end();

        $mensajeroToken = $this->login('test-cierre-doble', 'm@test-cierre-doble.test');
        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson("http://test-cierre-doble.courier-saas.test/api/shipments/{$guia->id}/record-event", ['estado' => 'ENT'], ['Idempotency-Key' => 'ent-1'])
            ->assertOk();

        $arqueoId = $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson('http://test-cierre-doble.courier-saas.test/api/jornada/arqueo', ['importe_entregado' => 150])
            ->assertCreated()
            ->json('data.id');

        $this->withHeader('Authorization', "Bearer {$mensajeroToken}")
            ->postJson('http://test-cierre-doble.courier-saas.test/api/jornada/arqueo', ['importe_entregado' => 150])
            ->assertStatus(422);

        Auth::forgetGuards();
        $cajeroToken = $this->login('test-cierre-doble', 'c@test-cierre-doble.test');
        $this->withHeader('Authorization', "Bearer {$cajeroToken}")
            ->postJson("http://test-cierre-doble.courier-saas.test/api/arqueos/{$arqueoId}/confirmar")->assertOk();
        $this->withHeader('Authorization', "Bearer {$cajeroToken}")
            ->postJson("http://test-cierre-doble.courier-saas.test/api/arqueos/{$arqueoId}/confirmar")->assertStatus(422);
    }
}
