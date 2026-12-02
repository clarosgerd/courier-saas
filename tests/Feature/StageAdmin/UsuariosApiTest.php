<?php

namespace Tests\Feature\StageAdmin;

use App\Mail\AccesoUsuarioEmpresa;
use App\Models\Branch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;

/** StageADMIN · ADM-04 Usuarios y roles + login y cambio de contraseña de la API. */
class UsuariosApiTest extends StageAdminTestCase
{
    public function test_invita_un_usuario_que_entra_con_la_temporal_y_la_cambia(): void
    {
        $this->empresa('test-sa-usuarios');
        $this->usuario('admin@sa-usu.test');
        $sucursal = $this->tenant->run(fn () => Branch::create(['abreviatura' => 'CEN', 'name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x'])->id);
        tenancy()->end();
        $admin = $this->token('admin@sa-usu.test');

        $this->como($admin)->getJson("{$this->base}/admin/roles")->assertOk()
            ->assertJsonCount(8, 'data')->assertJsonPath('data.4.codigo', 'mensajero')->assertJsonPath('data.5.codigo', 'agente_aereo')->assertJsonPath('data.6.codigo', 'operador_box')->assertJsonPath('data.7.codigo', 'agente_movil');

        $invitado = $this->como($admin)->postJson("{$this->base}/admin/usuarios", [
            'name' => 'Rosa Cajera', 'email' => 'Rosa@SA-usu.test', 'role' => 'cajero', 'sucursal_ids' => [$sucursal],
        ])->assertCreated()
            ->assertJsonPath('data.email', 'rosa@sa-usu.test')
            ->assertJsonPath('data.debe_cambiar_password', true)
            ->assertJsonPath('data.sucursales.0.abreviatura', 'CEN')
            ->assertJsonPath('data.correo_enviado', true)
            ->json('data');

        Mail::assertSent(AccesoUsuarioEmpresa::class, fn ($m) => $m->hasTo('rosa@sa-usu.test')
            && $m->motivo === 'invitacion' && str_contains($m->render(), $invitado['password_temporal']));

        $this->como($admin)->postJson("{$this->base}/admin/usuarios", ['name' => 'X', 'email' => 'rosa@sa-usu.test', 'role' => 'merchant'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'role']);

        // Primer ingreso: la app ve que tiene que cambiar la contraseña.
        Auth::forgetGuards();
        $login = $this->postJson("{$this->base}/login", ['email' => 'rosa@sa-usu.test', 'password' => $invitado['password_temporal']])
            ->assertOk()->assertJsonPath('user.debe_cambiar_password', true)->assertJsonPath('user.sucursales.0.id', $sucursal);

        $this->como($login->json('token'))->postJson("{$this->base}/password", [
            'actual' => 'otra', 'nueva' => 'corta', 'nueva_confirmation' => 'corta',
        ])->assertUnprocessable()->assertJsonValidationErrors(['actual', 'nueva']);

        $this->como($login->json('token'))->postJson("{$this->base}/password", [
            'actual' => $invitado['password_temporal'], 'nueva' => 'RosaCaja2026', 'nueva_confirmation' => 'RosaCaja2026',
        ])->assertOk()->assertJsonPath('debe_cambiar_password', false);

        $this->token('rosa@sa-usu.test', 'RosaCaja2026');

        $this->como($admin)->getJson("{$this->base}/admin/usuarios?role=cajero")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Rosa Cajera')
            ->assertJsonPath('data.0.last_login_at', fn ($v) => $v !== null);
        // Rosa (asignada a CEN) + el admin (sin sucursales = todas).
        $this->como($admin)->getJson("{$this->base}/admin/usuarios?sucursal_id={$sucursal}")->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_bloquear_restablecer_y_proteger_al_ultimo_admin(): void
    {
        $this->empresa('test-sa-bloqueo');
        $adminId = $this->usuario('admin@sa-blq.test');
        $mensajeroId = $this->usuario('moto@sa-blq.test', 'mensajero');
        $admin = $this->token('admin@sa-blq.test');
        $tokenMoto = $this->token('moto@sa-blq.test');

        // Bloquear corta la sesión abierta y el login.
        $this->como($admin)->postJson("{$this->base}/admin/usuarios/{$mensajeroId}/bloquear")->assertOk()->assertJsonPath('data.is_active', false);
        $this->como($tokenMoto)->getJson("{$this->base}/me")->assertUnauthorized();
        Auth::forgetGuards();
        $this->postJson("{$this->base}/login", ['email' => 'moto@sa-blq.test', 'password' => 'Clave2026x'])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'Tu usuario está bloqueado. Consultá con el administrador de tu empresa.');

        $this->como($admin)->postJson("{$this->base}/admin/usuarios/{$mensajeroId}/desbloquear")->assertOk();
        $nueva = $this->como($admin)->postJson("{$this->base}/admin/usuarios/{$mensajeroId}/restablecer-acceso")->assertOk()
            ->assertJsonPath('data.debe_cambiar_password', true)->json('data.password_temporal');
        Mail::assertSent(AccesoUsuarioEmpresa::class, fn ($m) => $m->motivo === 'restablecido' && $m->hasTo('moto@sa-blq.test'));
        $this->token('moto@sa-blq.test', $nueva);

        // Nunca sin admin activo; y nadie se bloquea ni se cambia el rol a sí mismo.
        $this->como($admin)->postJson("{$this->base}/admin/usuarios/{$adminId}/bloquear")
            ->assertUnprocessable()->assertJsonValidationErrors('usuario');
        $this->como($admin)->patchJson("{$this->base}/admin/usuarios/{$adminId}", ['role' => 'operador'])
            ->assertUnprocessable()->assertJsonValidationErrors('role');

        $otroAdmin = $this->usuario('admin2@sa-blq.test');
        $admin2 = $this->token('admin2@sa-blq.test');
        $this->como($admin2)->patchJson("{$this->base}/admin/usuarios/{$adminId}", ['role' => 'operador'])
            ->assertOk()->assertJsonPath('data.role', 'operador');
        $this->como($admin2)->patchJson("{$this->base}/admin/usuarios/{$otroAdmin}", ['role' => 'cajero'])->assertUnprocessable();

        // El ex-admin (ahora operador) ya no entra a StageADMIN.
        $this->como($admin)->getJson("{$this->base}/admin/usuarios")->assertForbidden();
    }
}
