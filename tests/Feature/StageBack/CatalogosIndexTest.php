<?php

namespace Tests\Feature\StageBack;

use App\Livewire\StageBack\Catalogos\Index;
use App\Models\SuperAdmin;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** BCK-04 -- CRUD de catálogos centrales + push on-demand. */
class CatalogosIndexTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        DB::table('tipo_carga')->where('codigo', 'TESTCAT')->delete();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function actingAsSuperAdmin(): SuperAdmin
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'catalogos-test@central.test'], ['name' => 'Admin', 'password' => 'clave']);
        $this->actingAs($admin, 'super_admin_web');

        return $admin;
    }

    public function test_agrega_una_fila_con_booleanos_omitidos_y_los_defaults_de_postgres_aplican(): void
    {
        $this->actingAsSuperAdmin();

        Livewire::test(Index::class)
            ->call('cambiarTipo', 'tipo_carga')
            ->set('nuevaFila.codigo', 'TESTCAT')
            ->set('nuevaFila.descripcion', 'Catálogo de prueba')
            ->call('agregar')
            ->assertSet('error', null);

        $fila = DB::table('tipo_carga')->where('codigo', 'TESTCAT')->first();
        $this->assertNotNull($fila);
        $this->assertSame('Catálogo de prueba', $fila->descripcion);
        // restringida/prohibida_aerea se dejaron vacías -- debe aplicar el default de la columna
        // (false), no un NULL explícito que viole el NOT NULL.
        $this->assertFalse((bool) $fila->restringida);
        $this->assertFalse((bool) $fila->prohibida_aerea);
    }

    public function test_un_codigo_vacio_o_repetido_se_rechaza_sin_crear_nada(): void
    {
        $this->actingAsSuperAdmin();

        Livewire::test(Index::class)
            ->call('cambiarTipo', 'tipo_carga')
            ->set('nuevaFila.descripcion', 'sin codigo')
            ->call('agregar')
            ->assertSet('error', fn ($e) => str_contains($e, 'required'));

        $this->assertFalse(DB::table('tipo_carga')->where('descripcion', 'sin codigo')->exists());

        Livewire::test(Index::class)
            ->call('cambiarTipo', 'tipo_carga')
            ->set('nuevaFila.codigo', 'DOC')
            ->set('nuevaFila.descripcion', 'duplicado')
            ->call('agregar')
            ->assertSet('error', fn ($e) => str_contains($e, 'taken'));
    }

    public function test_edita_una_fila_existente(): void
    {
        $this->actingAsSuperAdmin();
        DB::table('tipo_carga')->insert(['codigo' => 'TESTCAT', 'descripcion' => 'Original']);

        Livewire::test(Index::class)
            ->call('cambiarTipo', 'tipo_carga')
            ->call('editar', 'TESTCAT')
            ->set('filaEditada.descripcion', 'Editado')
            ->call('guardarEdicion')
            ->assertSet('editandoClave', null);

        $this->assertSame('Editado', DB::table('tipo_carga')->where('codigo', 'TESTCAT')->first()->descripcion);
    }

    public function test_sincronizar_empuja_el_cambio_a_una_empresa_real(): void
    {
        $this->actingAsSuperAdmin();
        $tenant = $this->createTenant('test-catalogos-livewire-sync');
        DB::table('tipo_carga')->insert(['codigo' => 'TESTCAT', 'descripcion' => 'Para sincronizar']);

        Livewire::test(Index::class)
            ->call('cambiarTipo', 'tipo_carga')
            ->call('sincronizar')
            ->assertSet('mensaje', fn ($m) => str_contains($m, '1 empresa'));

        tenancy()->initialize($tenant);
        $sincronizado = DB::table('tipo_carga')->where('codigo', 'TESTCAT')->exists();
        tenancy()->end();

        $this->assertTrue($sincronizado);
    }

    public function test_la_ruta_real_esta_protegida_y_renderiza(): void
    {
        $this->actingAsSuperAdmin();

        $this->get('http://admin.courier-saas.test/catalogos')
            ->assertOk()
            ->assertSee('Catálogos');
    }
}
