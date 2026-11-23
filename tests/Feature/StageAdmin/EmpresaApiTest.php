<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Parametro;
use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

/** StageADMIN · ADM-02 Empresa y parámetros. */
class EmpresaApiTest extends StageAdminTestCase
{
    public function test_el_admin_ve_y_edita_datos_parametros_y_branding_y_otros_roles_no_entran(): void
    {
        $this->empresa('test-sa-empresa');
        $this->usuario('admin@sa-empresa.test');
        $this->usuario('caja@sa-empresa.test', 'cajero');
        $admin = $this->token('admin@sa-empresa.test');

        $this->como($admin)->getJson("{$this->base}/admin/empresa")
            ->assertOk()
            ->assertJsonPath('data.sigla', 'TES')
            ->assertJsonPath('data.dominio', 'test-sa-empresa.courier-saas.test')
            ->assertJsonPath('data.operacion.intentos_max_entrega', 3)
            ->assertJsonPath('data.clientes.alta_corporativo', 'aprobacion')
            ->assertJsonPath('data.datos.nit', null)
            ->assertJsonPath('data.integraciones.qr', false);

        $this->como($admin)->patchJson("{$this->base}/admin/empresa", [
            'nombre' => 'Courier Andino',
            'color_primario' => '#0f4c81',
            'datos' => ['razon_social' => 'Courier Andino S.R.L.', 'nit' => '1020304050'],
            'operacion' => ['intentos_max_entrega' => 2, 'hora_corte_recojos' => '16:30'],
        ])->assertOk()
            ->assertJsonPath('data.nombre', 'Courier Andino')
            ->assertJsonPath('data.color_primario', '#0F4C81')
            ->assertJsonPath('data.datos.nit', '1020304050')
            ->assertJsonPath('data.operacion.intentos_max_entrega', 2)
            ->assertJsonPath('data.operacion.hora_corte_recojos', '16:30')
            ->assertJsonPath('data.operacion.dias_custodia', 30); // lo no enviado conserva su default

        $this->assertSame('Courier Andino', Tenant::find('test-sa-empresa')->name);

        $this->como($admin)->patchJson("{$this->base}/admin/empresa", [
            'color_primario' => 'azul',
            'operacion' => ['intentos_max_entrega' => 0, 'inventado' => 1],
            'clientes' => ['alta_persona' => 'nunca'],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['color_primario', 'operacion', 'operacion.intentos_max_entrega', 'clientes.alta_persona']);

        // Auditoría del parámetro cambiado.
        $this->tenant->run(function () {
            $this->assertSame(2, Parametro::find('operacion.intentos_max_entrega')->valor);
            $this->assertTrue(Activity::where('subject_type', Parametro::class)->exists());
        });
        tenancy()->end();

        $this->como($this->token('caja@sa-empresa.test'))->getJson("{$this->base}/admin/empresa")->assertForbidden();
    }

    public function test_sube_reemplaza_y_quita_el_logo(): void
    {
        $this->empresa('test-sa-logo');
        $this->usuario('admin@sa-logo.test');
        $admin = $this->token('admin@sa-logo.test');

        $this->como($admin)->postJson("{$this->base}/admin/empresa/logo", ['logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml')])
            ->assertUnprocessable()->assertJsonValidationErrors('logo');

        $primero = $this->como($admin)->postJson("{$this->base}/admin/empresa/logo", ['logo' => UploadedFile::fake()->image('logo.png', 200, 80)])
            ->assertOk()->json('data.logo_url');
        $this->assertStringContainsString('test-sa-logo.courier-saas.test/tenancy/assets/branding/logo-', $primero);
        $rutaPrimera = Tenant::find('test-sa-logo')->branding_config['logo_path'];

        $this->como($admin)->postJson("{$this->base}/admin/empresa/logo", ['logo' => UploadedFile::fake()->image('nuevo.png', 200, 80)])->assertOk();
        $rutaNueva = Tenant::find('test-sa-logo')->branding_config['logo_path'];

        $this->tenant->run(function () use ($rutaPrimera, $rutaNueva) {
            Storage::disk('public')->assertMissing($rutaPrimera);
            Storage::disk('public')->assertExists($rutaNueva);
        });
        tenancy()->end();

        $this->como($admin)->deleteJson("{$this->base}/admin/empresa/logo")->assertOk()->assertJsonPath('data.logo_url', null);
        $this->tenant->run(fn () => Storage::disk('public')->assertMissing($rutaNueva));
        tenancy()->end();
    }
}
