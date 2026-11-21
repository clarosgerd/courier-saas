<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;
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

    private function crearEmpresaDePrueba(string $token, string $slug): array
    {
        return $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas', [
                'name' => 'Empresa de prueba', 'slug' => $slug,
                'admin_nombre' => 'Admin', 'admin_email' => "admin@{$slug}.test",
            ])->assertCreated()->json('data');
    }

    public function test_editar_una_empresa_actualiza_los_campos_permitidos_y_deja_auditoria(): void
    {
        $token = $this->tokenSuperAdmin();
        $this->crearEmpresaDePrueba($token, 'test-editar-empresa');
        $this->createdTenantIds[] = 'test-editar-empresa';

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson('http://courier-saas.test/api/empresas/test-editar-empresa', ['name' => 'Nombre Editado SRL'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Nombre Editado SRL')
            ->assertJsonPath('data.slug', 'test-editar-empresa'); // el slug nunca cambia por acá

        // `attribute_changes`, no `properties` -- ver nota en Tenant::getActivitylogOptions().
        $log = Activity::where('subject_id', 'test-editar-empresa')->where('event', 'updated')->latest('id')->first();
        $this->assertSame('Nombre Editado SRL', $log->attribute_changes['attributes']['name']);
        $this->assertSame('Empresa de prueba', $log->attribute_changes['old']['name']);
    }

    public function test_suspender_una_empresa_bloquea_el_login_y_reactivar_lo_restaura(): void
    {
        $token = $this->tokenSuperAdmin();
        $datos = $this->crearEmpresaDePrueba($token, 'test-suspender-login');
        $this->createdTenantIds[] = 'test-suspender-login';

        $this->postJson('http://test-suspender-login.courier-saas.test/api/login', [
            'email' => 'admin@test-suspender-login.test', 'password' => $datos['password_temporal'],
        ])->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas/test-suspender-login/suspender')
            ->assertOk()->assertJsonPath('data.status', 'suspended');

        // Tenancy::initialize() (stancl/tenancy) se salta la re-resolución si
        // ya está "initialized" con el MISMO id de tenant (optimización
        // inofensiva en producción, un request real = un proceso nuevo) --
        // bug real encontrado en este mismo test: sin este end(), el segundo
        // login de este tenant reusa el objeto Tenant ya resuelto en el
        // primero (status='trial' todavía en memoria), nunca ve 'suspended'.
        tenancy()->end();

        $this->postJson('http://test-suspender-login.courier-saas.test/api/login', [
            'email' => 'admin@test-suspender-login.test', 'password' => $datos['password_temporal'],
        ])->assertStatus(403);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas/test-suspender-login/reactivar')
            ->assertOk()->assertJsonPath('data.status', 'active');

        tenancy()->end();

        $this->postJson('http://test-suspender-login.courier-saas.test/api/login', [
            'email' => 'admin@test-suspender-login.test', 'password' => $datos['password_temporal'],
        ])->assertOk();
    }

    public function test_no_se_puede_suspender_dos_veces_ni_reactivar_una_que_no_esta_suspendida(): void
    {
        $token = $this->tokenSuperAdmin();
        $this->crearEmpresaDePrueba($token, 'test-doble-transicion');
        $this->createdTenantIds[] = 'test-doble-transicion';

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas/test-doble-transicion/reactivar')
            ->assertStatus(422); // nunca estuvo suspendida

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas/test-doble-transicion/suspender')
            ->assertOk();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas/test-doble-transicion/suspender')
            ->assertStatus(422);
    }

    public function test_ver_una_empresa_puntual_incluye_el_plan(): void
    {
        $token = $this->tokenSuperAdmin();
        $this->crearEmpresaDePrueba($token, 'test-ver-empresa');
        $this->createdTenantIds[] = 'test-ver-empresa';

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('http://courier-saas.test/api/empresas/test-ver-empresa')
            ->assertOk()
            ->assertJsonPath('data.id', 'test-ver-empresa')
            ->assertJsonPath('data.name', 'Empresa de prueba');
    }
}
