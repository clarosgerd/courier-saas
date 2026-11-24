<?php

namespace Tests\Feature\StageAdmin;

/** La API no deja operar con la contraseña temporal: solo /me, /password y /logout. */
class PasswordTemporalApiTest extends StageAdminTestCase
{
    public function test_con_contrasena_temporal_solo_me_password_y_logout(): void
    {
        $this->empresa('test-sa-pwd-temporal');
        $this->usuario('admin@sa-pwd.test', 'admin', ['debe_cambiar_password' => true]);
        $token = $this->token('admin@sa-pwd.test');

        $this->como($token)->getJson("{$this->base}/admin/sucursales")->assertForbidden()
            ->assertJsonPath('codigo', 'DEBE_CAMBIAR_PASSWORD');
        $this->como($token)->getJson("{$this->base}/shipments")->assertForbidden();
        $this->como($token)->getJson("{$this->base}/me")->assertOk()->assertJsonPath('debe_cambiar_password', true);

        $this->como($token)->postJson("{$this->base}/password", [
            'actual' => 'Clave2026x', 'nueva' => 'NuevaClave2026', 'nueva_confirmation' => 'NuevaClave2026',
        ])->assertOk()->assertJsonPath('debe_cambiar_password', false);

        $this->como($token)->getJson("{$this->base}/admin/sucursales")->assertOk();
    }
}
