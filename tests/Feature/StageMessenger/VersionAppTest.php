<?php

namespace Tests\Feature\StageMessenger;

use App\Models\Dispositivo;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * Control de versión de NexsolCargo Messenger: la app manda `X-App` + `X-App-Version`. Un cambio de
 * parche deja seguir con aviso; uno menor o mayor bloquea hasta el login (426 con el APK). La versión
 * con la que entra queda en el usuario y en su celular. Las demás apps (sin `X-App`) no cambian.
 */
class VersionAppTest extends StageAdminTestCase
{
    private const APK = 'https://descargas.nexsolcargo.com/nc-messenger-1.2.1.apk';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.apps_moviles.nc-messenger.version' => '1.2.1', 'services.apps_moviles.nc-messenger.apk_url' => self::APK]);
    }

    private function app(string $version): static
    {
        Auth::forgetGuards();

        return $this->withHeaders(['X-App' => 'nc-messenger', 'X-App-Version' => $version]);
    }

    public function test_login_registra_la_version_y_parche_viejo_sigue_con_aviso(): void
    {
        $this->empresa('test-msg-version');
        $moto = $this->usuario('moto@version.test', 'mensajero');
        $this->tenant->run(fn () => Dispositivo::create(['user_id' => $moto, 'identificador' => 'CEL-MOTO', 'estado' => 'ACTIVO', 'registrado_en' => now()]));
        tenancy()->end();

        // 1.2.0 contra 1.2.1: solo falta un parche → entra, con aviso.
        $login = $this->app('1.2.0')->postJson("{$this->base}/login", ['email' => 'moto@version.test', 'password' => 'Clave2026x', 'dispositivo' => 'CEL-MOTO', 'version_app' => '1.2.0'])
            ->assertOk()->assertHeader('X-App-Actualizacion', 'OPCIONAL')->assertHeader('X-App-Version-Vigente', '1.2.1')
            ->assertJsonPath('user.version_app', '1.2.0');

        $this->tenant->run(function () use ($moto) {
            $this->assertSame('1.2.0', User::find($moto)->version_app);
            $this->assertNotNull(User::find($moto)->version_app_en);
            $this->assertSame('1.2.0', Dispositivo::where('identificador', 'CEL-MOTO')->value('version_app'));
        });
        tenancy()->end();

        // Instala el parche: el siguiente request (ya logueado) actualiza su versión, sin aviso.
        $this->app('1.2.1')->withHeader('Authorization', 'Bearer '.$login->json('token'))->getJson("{$this->base}/me")
            ->assertOk()->assertHeader('X-App-Actualizacion', 'AL_DIA');
        $this->tenant->run(fn () => $this->assertSame('1.2.1', User::find($moto)->version_app));
    }

    public function test_version_menor_vieja_no_puede_ingresar_ni_trabajar(): void
    {
        $this->empresa('test-msg-version-vieja');
        $this->usuario('moto@vieja.test', 'mensajero');
        $token = $this->token('moto@vieja.test');

        // 1.1.1 contra 1.2.1: cambió la versión menor → ni login ni requests con sesión.
        $this->app('1.1.1')->postJson("{$this->base}/login", ['email' => 'moto@vieja.test', 'password' => 'Clave2026x'])
            ->assertStatus(426)->assertJsonPath('codigo', 'APP_DESACTUALIZADA')
            ->assertJsonPath('actualizacion', 'OBLIGATORIA')->assertJsonPath('version_vigente', '1.2.1')->assertJsonPath('apk_url', self::APK);
        $this->app('1.1.1')->withHeader('Authorization', "Bearer {$token}")->getJson("{$this->base}/me")->assertStatus(426);
        // Si la app se identifica pero no dice su versión, también va a actualizar.
        $this->withHeaders(['X-App' => 'nc-messenger', 'X-App-Version' => ''])->postJson("{$this->base}/login", ['email' => 'moto@vieja.test', 'password' => 'Clave2026x'])
            ->assertStatus(426);

        // La pantalla de actualización sí puede consultar la versión vigente y el APK.
        $this->app('1.1.1')->getJson("{$this->base}/public/apps/nc-messenger/version")->assertOk()
            ->assertJsonPath('data.version_vigente', '1.2.1')->assertJsonPath('data.actualizacion', 'OBLIGATORIA')->assertJsonPath('data.apk_url', self::APK);
        $this->getJson("{$this->base}/public/apps/otra-app/version")->assertNotFound();
    }

    public function test_las_demas_apps_sin_x_app_no_se_ven_afectadas(): void
    {
        $this->empresa('test-msg-version-otras');
        $this->usuario('admin@otras.test');

        // StageADMIN, StageLOG, ...: sin X-App ni versión → login normal, sin headers de versión.
        $this->postJson("{$this->base}/login", ['email' => 'admin@otras.test', 'password' => 'Clave2026x'])
            ->assertOk()->assertHeaderMissing('X-App-Actualizacion')->assertJsonPath('user.version_app', null);
        // Una versión inválida en el body se rechaza como cualquier dato mal formado.
        $this->postJson("{$this->base}/login", ['email' => 'admin@otras.test', 'password' => 'Clave2026x', 'version_app' => 'uno'])
            ->assertUnprocessable()->assertJsonValidationErrors('version_app');
    }
}
