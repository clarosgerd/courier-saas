<?php

namespace Tests\Feature;

use App\Models\SuperAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lo que necesita un despliegue: dominios centrales desde APP_URL y el primer super admin. */
class DespliegueTest extends TestCase
{
    use RefreshDatabase;

    public function test_los_dominios_centrales_salen_de_app_url(): void
    {
        $dominios = config('tenancy.central_domains');
        $host = parse_url(config('app.url'), PHP_URL_HOST);

        $this->assertContains($host, $dominios);
        $this->assertContains("admin.{$host}", $dominios);
        $this->assertNotContains('', $dominios);
    }

    public function test_un_subdominio_sin_empresa_responde_404(): void
    {
        $this->getJson('http://no-existe.'.parse_url(config('app.url'), PHP_URL_HOST).'/api/me')
            ->assertNotFound()->assertJsonPath('codigo', 'EMPRESA_NO_EXISTE');
    }

    public function test_crea_y_restablece_el_super_admin_de_stageback(): void
    {
        $this->artisan('stageback:crear-admin', ['email' => 'Ops@Plataforma.test'])->assertSuccessful();
        $admin = SuperAdmin::where('email', 'ops@plataforma.test')->firstOrFail();
        $hash = $admin->password;

        $this->artisan('stageback:crear-admin', ['email' => 'ops@plataforma.test'])->assertFailed();
        Artisan::call('stageback:crear-admin', ['email' => 'ops@plataforma.test', '--restablecer' => true]);
        $this->assertNotSame($hash, $admin->fresh()->password);
        $salida = Artisan::output();
        $this->assertMatchesRegularExpression('/Contraseña: (\S{20})/', $salida);
        preg_match('/Contraseña: (\S{20})/', $salida, $m);
        $this->assertTrue(Hash::check($m[1], $admin->fresh()->password));
        $this->artisan('stageback:crear-admin', ['email' => 'no-es-correo'])->assertFailed();
    }
}
