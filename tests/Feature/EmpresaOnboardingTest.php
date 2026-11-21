<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * StageBACK (T39) -- alta real de una empresa + su primer admin. Primer
 * test contra el dominio central de este proyecto (`super_admins`) -- a
 * diferencia del resto de los tests, acá nunca se llama
 * `tenancy()->initialize()`/`->end()` a mano: las rutas de `routes/api.php`
 * son del dominio central, no de un tenant.
 */
class EmpresaOnboardingTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        $this->cleanupTenants();
        parent::tearDown();
    }

    /** `central_db_testing` es compartida entre tests (no se recrea por test, a diferencia de cada tenant) -- firstOrCreate para no chocar con el UNIQUE de email. */
    private function tokenSuperAdmin(): string
    {
        SuperAdmin::firstOrCreate(['email' => 'sa@central.test'], ['name' => 'SA', 'password' => 'x']);

        return $this->postJson('http://courier-saas.test/api/login', ['email' => 'sa@central.test', 'password' => 'x'])->json('token');
    }

    public function test_el_alta_real_crea_la_bd_del_tenant_migrada_el_dominio_y_un_admin_que_puede_loguearse(): void
    {
        $token = $this->tokenSuperAdmin();

        $respuesta = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas', [
                'name' => 'Empresa Alta SRL', 'slug' => 'test-alta-empresa',
                'admin_nombre' => 'Admin Nuevo', 'admin_email' => 'admin@test-alta-empresa.test',
            ])
            ->assertCreated()
            ->assertJsonPath('data.tenant.id', 'test-alta-empresa')
            ->assertJsonPath('data.tenant.status', 'trial')
            ->assertJsonPath('data.dominio', 'test-alta-empresa.courier-saas.test')
            ->json('data');

        $this->createdTenantIds[] = 'test-alta-empresa';

        $this->assertNotEmpty($respuesta['password_temporal']);

        tenancy()->initialize(Tenant::find('test-alta-empresa'));
        $admin = User::where('email', 'admin@test-alta-empresa.test')->first();
        $this->assertSame('admin', $admin->role);
        tenancy()->end();

        // El admin recién creado puede loguearse de verdad con la contraseña temporal.
        $this->postJson('http://test-alta-empresa.courier-saas.test/api/login', [
            'email' => 'admin@test-alta-empresa.test', 'password' => $respuesta['password_temporal'],
        ])->assertOk()->assertJsonPath('user.role', 'admin');
    }

    public function test_un_slug_ya_usado_se_rechaza_sin_tocar_la_bd(): void
    {
        $token = $this->tokenSuperAdmin();
        $tenant = $this->createTenant('test-slug-repetido');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas', [
                'name' => 'Otra', 'slug' => 'test-slug-repetido',
                'admin_nombre' => 'X', 'admin_email' => 'x@test.com',
            ])
            ->assertStatus(422);
    }

    public function test_un_slug_con_mayusculas_o_espacios_se_rechaza(): void
    {
        $token = $this->tokenSuperAdmin();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas', [
                'name' => 'Mal', 'slug' => 'Empresa Mal',
                'admin_nombre' => 'X', 'admin_email' => 'x@test.com',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('slug');
    }

    public function test_sin_token_de_super_admin_se_rechaza(): void
    {
        $this->postJson('http://courier-saas.test/api/empresas', [
            'name' => 'Sin Auth', 'slug' => 'test-sin-auth',
            'admin_nombre' => 'X', 'admin_email' => 'x@test.com',
        ])->assertStatus(401);
    }

    public function test_listar_empresas_incluye_el_plan(): void
    {
        $token = $this->tokenSuperAdmin();
        $plan = Plan::create(['name' => 'Básico', 'monthly_price' => 199, 'included_shipments' => 500, 'extra_shipment_price' => 1.5]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas', [
                'name' => 'Con Plan', 'slug' => 'test-con-plan', 'plan_id' => $plan->id,
                'admin_nombre' => 'X', 'admin_email' => 'x@test-con-plan.test',
            ])->assertCreated();
        $this->createdTenantIds[] = 'test-con-plan';

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('http://courier-saas.test/api/empresas')
            ->assertOk()
            ->assertJsonFragment(['id' => 'test-con-plan', 'plan_id' => $plan->id]);
    }
}
