<?php

namespace Tests\Feature;

use App\Models\SuperAdmin;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * StageBACK -- catálogos/plantillas realmente centralizados (4.6), modelo
 * "push on-demand" (decisión del usuario): el maestro vive en central_db
 * (migración central homónima a la de cada tenant) y `sincronizar()` lo
 * empuja a todas las empresas con `SincronizarCatalogoCentralAction`.
 * Nunca es lectura en vivo -- cada tenant sigue con su copia física
 * propia -- y nunca borra del lado del tenant (solo upsert).
 */
class CatalogoCentralTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        $this->cleanupTenants();
        parent::tearDown();
    }

    /** `central_db_testing` es compartida entre tests -- firstOrCreate para no chocar con el UNIQUE de email. */
    private function tokenSuperAdmin(): string
    {
        SuperAdmin::firstOrCreate(['email' => 'sa-catalogos@central.test'], ['name' => 'SA', 'password' => 'x']);

        return $this->postJson('http://courier-saas.test/api/login', ['email' => 'sa-catalogos@central.test', 'password' => 'x'])->json('token');
    }

    private function crearEmpresaDePrueba(string $token, string $slug): void
    {
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/empresas', [
                'name' => 'Empresa de prueba', 'slug' => $slug,
                'admin_nombre' => 'Admin', 'admin_email' => "admin@{$slug}.test",
            ])->assertCreated();

        $this->createdTenantIds[] = $slug;
    }

    public function test_lista_los_tipos_de_catalogo_disponibles(): void
    {
        $token = $this->tokenSuperAdmin();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('http://courier-saas.test/api/catalogos')
            ->assertOk()
            ->assertJson(['data' => ['pais', 'ciudad', 'tipo_documento', 'estado_tracking', 'motivo_no_entrega', 'tipo_carga', 'tipo_embalaje', 'plantilla_notificacion']]);
    }

    public function test_sin_token_de_super_admin_se_rechaza(): void
    {
        $this->getJson('http://courier-saas.test/api/catalogos')->assertStatus(401);
    }

    public function test_el_alta_de_una_empresa_nace_ya_sincronizada_con_el_maestro_central(): void
    {
        DB::table('plantilla_notificacion')->insert([
            'evento' => 'TEST_ALTA_SYNC', 'canal' => 'EMAIL', 'cuerpo' => 'x', 'activa' => true,
        ]);

        try {
            $token = $this->tokenSuperAdmin();
            $this->crearEmpresaDePrueba($token, 'test-catalogo-alta-sync');

            tenancy()->initialize(Tenant::find('test-catalogo-alta-sync'));
            $tienePlantilla = DB::table('plantilla_notificacion')->where('evento', 'TEST_ALTA_SYNC')->exists();
            tenancy()->end();

            $this->assertTrue($tienePlantilla, 'la empresa nueva debería nacer con la plantilla del maestro central, no vacía (su propia migración no siembra ninguna)');
        } finally {
            DB::table('plantilla_notificacion')->where('evento', 'TEST_ALTA_SYNC')->delete();
        }
    }

    public function test_sincronizar_empuja_un_alta_del_maestro_a_todas_las_empresas_existentes(): void
    {
        $token = $this->tokenSuperAdmin();
        $this->crearEmpresaDePrueba($token, 'test-catalogo-sync-a');
        $this->crearEmpresaDePrueba($token, 'test-catalogo-sync-b');

        try {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson('http://courier-saas.test/api/catalogos/motivo_no_entrega', [
                    'codigo' => 'TESTSYNC', 'descripcion' => 'Motivo de prueba', 'reprogramable' => true,
                ])->assertCreated();

            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson('http://courier-saas.test/api/catalogos/motivo_no_entrega/sincronizar')
                ->assertOk()
                ->assertJsonPath('data.tenants_actualizados', 2);

            foreach (['test-catalogo-sync-a', 'test-catalogo-sync-b'] as $slug) {
                tenancy()->initialize(Tenant::find($slug));
                $recibido = DB::table('motivo_no_entrega')->where('codigo', 'TESTSYNC')->exists();
                tenancy()->end();

                $this->assertTrue($recibido, "la empresa {$slug} debería haber recibido el motivo nuevo");
            }
        } finally {
            DB::table('motivo_no_entrega')->where('codigo', 'TESTSYNC')->delete();
        }
    }

    public function test_sincronizar_nunca_borra_una_fila_que_el_tenant_ya_tenia_y_el_central_no_tiene(): void
    {
        $token = $this->tokenSuperAdmin();
        $this->crearEmpresaDePrueba($token, 'test-catalogo-no-borra');

        tenancy()->initialize(Tenant::find('test-catalogo-no-borra'));
        DB::table('motivo_no_entrega')->insert(['codigo' => 'LOCALONLY', 'descripcion' => 'Solo de este tenant', 'reprogramable' => true]);
        tenancy()->end();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/catalogos/motivo_no_entrega/sincronizar')
            ->assertOk();

        tenancy()->initialize(Tenant::find('test-catalogo-no-borra'));
        $sigueAhi = DB::table('motivo_no_entrega')->where('codigo', 'LOCALONLY')->exists();
        tenancy()->end();

        $this->assertTrue($sigueAhi, 'sincronizar no debería borrar una fila que el tenant ya tenía y que el maestro central no tiene');
    }

    public function test_editar_una_fila_del_maestro_central(): void
    {
        $token = $this->tokenSuperAdmin();

        try {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->patchJson('http://courier-saas.test/api/catalogos/tipo_carga/DOC', ['descripcion' => 'Documentos (editado)'])
                ->assertOk()
                ->assertJsonPath('data.descripcion', 'Documentos (editado)');
        } finally {
            DB::table('tipo_carga')->where('codigo', 'DOC')->update(['descripcion' => 'Documentos']);
        }
    }

    public function test_editar_una_clave_que_no_existe_da_404(): void
    {
        $token = $this->tokenSuperAdmin();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson('http://courier-saas.test/api/catalogos/tipo_carga/NOEXISTE', ['descripcion' => 'x'])
            ->assertStatus(404);
    }

    public function test_crear_con_una_clave_natural_repetida_se_rechaza(): void
    {
        $token = $this->tokenSuperAdmin();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('http://courier-saas.test/api/catalogos/tipo_carga', [
                'codigo' => 'DOC', 'descripcion' => 'duplicado',
            ])->assertStatus(422);
    }
}
