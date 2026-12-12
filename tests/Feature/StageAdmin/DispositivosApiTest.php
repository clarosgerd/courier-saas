<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\Dispositivo;
use App\Models\Excepcion;
use App\Support\Excepciones\MotorExcepciones;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** ADM-04 dispositivos de mensajeros: registro, aprobación, uso con X-Dispositivo, revocación y "sin sincronizar". */
class DispositivosApiTest extends StageAdminTestCase
{
    private const CEL = 'android-7f3a9c21e0b4';

    /** Los headers quedan puestos entre requests: cada `como()` arranca sin el del celular. */
    protected function como(string $token): static
    {
        return parent::como($token)->withoutHeader('X-Dispositivo');
    }

    public function test_registro_aprobacion_revocacion_y_sin_sincronizar(): void
    {
        $this->aMediodiaEnBolivia();
        $this->empresa('test-sa-dispositivos');
        $this->usuario('admin@sa-dis.test');
        $moto = $this->usuario('moto@sa-dis.test', 'mensajero');
        $this->usuario('moto2@sa-dis.test', 'mensajero');
        $admin = $this->token('admin@sa-dis.test');

        // Login de la app atado al celular.
        Auth::forgetGuards();
        $tMoto = $this->postJson("{$this->base}/login", ['email' => 'moto@sa-dis.test', 'password' => 'Clave2026x', 'dispositivo' => self::CEL])
            ->assertOk()->assertJsonPath('user.permisos', ['avisos.ver', 'carga.vehiculo', 'chat.usar', 'dispositivo.registrar', 'entrega.registrar', 'envio.observar', 'etiqueta.contingencia', 'gps.reportar', 'guia.crear', 'guia.evento', 'jornada.cerrar', 'jornada.km', 'recojo.aceptar', 'recojo.registrar', 'tareas.ejecutar'])->json('token');
        $cel = fn (string $token) => $this->como($token)->withHeader('X-Dispositivo', self::CEL);
        $arqueo = "{$this->base}/jornada/arqueo"; // ruta del mensajero: 422 (sin datos) si pasa el control, 403 si no

        // Celular desconocido → no opera; se registra → PENDIENTE (puede consultar /me y su estado).
        $cel($tMoto)->postJson($arqueo)->assertForbidden()->assertJsonPath('codigo', 'DISPOSITIVO_NO_REGISTRADO');
        $cel($tMoto)->postJson("{$this->base}/dispositivos", ['identificador' => self::CEL, 'modelo' => 'Samsung A14', 'plataforma' => 'android', 'version_app' => '1.4.0'])
            ->assertCreated()->assertJsonPath('data.estado', 'PENDIENTE')->assertJsonPath('data.usuario.id', $moto);
        $cel($tMoto)->postJson("{$this->base}/dispositivos", ['identificador' => self::CEL, 'version_app' => '1.4.1'])
            ->assertOk()->assertJsonPath('data.version_app', '1.4.1')->assertJsonPath('data.modelo', 'Samsung A14');
        $cel($tMoto)->getJson("{$this->base}/me")->assertOk();
        $cel($tMoto)->postJson($arqueo)->assertForbidden()->assertJsonPath('codigo', 'DISPOSITIVO_PENDIENTE');

        // Otro mensajero no puede registrar ni usar ese celular.
        $tMoto2 = $this->token('moto2@sa-dis.test');
        $this->como($tMoto2)->postJson("{$this->base}/dispositivos", ['identificador' => self::CEL])->assertUnprocessable()->assertJsonValidationErrors('identificador');
        $cel($tMoto2)->postJson($arqueo)->assertForbidden()->assertJsonPath('codigo', 'DISPOSITIVO_AJENO');

        // Supervisor: bandeja de pendientes → aprobar.
        $d = "{$this->base}/admin/dispositivos";
        $id = $this->como($admin)->getJson("{$d}?estado=PENDIENTE")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.pendientes', 1)->assertJsonPath('meta.exigir_dispositivo', false)->json('data.0.id');
        $this->como($admin)->postJson("{$d}/{$id}/aprobar")->assertOk()->assertJsonPath('data.estado', 'ACTIVO')->assertJsonPath('data.aprobado.por', 'Admin');
        $cel($tMoto)->postJson($arqueo)->assertUnprocessable();
        $this->assertNotNull($this->tenant->run(fn () => Dispositivo::find($id)->ultima_sincronizacion_en));
        tenancy()->end();

        // Sin header: pasa mientras la empresa no lo exija; con exigir_dispositivo, el mensajero no opera.
        $this->como($tMoto2)->postJson($arqueo)->assertUnprocessable();
        $this->como($admin)->patchJson("{$this->base}/admin/empresa", ['operacion' => ['exigir_dispositivo' => true]])->assertOk();
        $this->como($tMoto2)->postJson($arqueo)->assertForbidden()->assertJsonPath('codigo', 'DISPOSITIVO_REQUERIDO');
        $this->como($admin)->getJson("{$this->base}/admin/usuarios")->assertOk(); // al resto no le afecta

        // Excepción "sin sincronizar": jornada abierta y 3 h sin noticias del celular.
        $this->tenant->run(function () use ($moto, $id) {
            $s = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x']);
            DB::table('jornada')->insert(['user_id' => $moto, 'sucursal_id' => $s->id, 'fecha' => now()->toDateString(), 'estado' => 'ABIERTA']);
            Dispositivo::whereKey($id)->update(['ultima_sincronizacion_en' => now()->subHours(3)]);
        });
        tenancy()->end();
        $this->como($admin)->postJson("{$this->base}/admin/reglas-excepcion/predeterminadas")->assertCreated();
        $this->como($admin)->postJson("{$this->base}/admin/reglas-excepcion/evaluar")->assertOk()
            ->assertJsonPath('data.por_tipo.SIN_SINCRONIZAR.nuevas', 1);
        $this->como($admin)->getJson("{$this->base}/excepciones?tipo=SIN_SINCRONIZAR")->assertOk()
            ->assertJsonPath('data.0.dispositivo.usuario', 'Moto')->assertJsonPath('data.0.dispositivo.modelo', 'Samsung A14');
        // Vuelve a sincronizar → la excepción se cierra sola.
        $this->travel(2)->minutes();
        $cel($tMoto)->postJson($arqueo)->assertUnprocessable();
        $this->assertSame(1, $this->tenant->run(fn () => (new MotorExcepciones)->evaluar(['SIN_SINCRONIZAR'], notificar: false)['cerradas']));
        $this->assertSame('ENCONTRADA', $this->tenant->run(fn () => Excepcion::where('tipo', 'SIN_SINCRONIZAR')->value('resolucion')));
        tenancy()->end();

        // Revocar (celular perdido): cierra la sesión de ese celular en el acto.
        $this->como($admin)->postJson("{$d}/{$id}/revocar")->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($admin)->postJson("{$d}/{$id}/revocar", ['motivo' => 'Celular robado'])->assertOk()
            ->assertJsonPath('data.estado', 'REVOCADO')->assertJsonPath('data.sesiones_cerradas', 1)->assertJsonPath('data.revocado.motivo', 'Celular robado');
        $cel($tMoto)->getJson("{$this->base}/me")->assertUnauthorized();
        $this->como($admin)->getJson("{$d}?user_id={$moto}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.estado', 'REVOCADO');
    }

    public function test_por_defecto_una_empresa_nueva_exige_celular_y_las_existentes_no_cambian(): void
    {
        // Como en producción (en las pruebas STAGEADMIN_EXIGIR_DISPOSITIVO=false).
        config(['services.dispositivos.exigir_por_defecto' => true]);
        $this->empresa('test-sa-exigir-def');
        $this->usuario('admin@sa-exd.test');
        $this->usuario('moto@sa-exd.test', 'mensajero');
        $admin = $this->token('admin@sa-exd.test');
        $tMoto = $this->token('moto@sa-exd.test');
        $arqueo = "{$this->base}/jornada/arqueo";

        $this->como($admin)->getJson("{$this->base}/admin/empresa")->assertOk()->assertJsonPath('data.operacion.exigir_dispositivo', true);
        $this->como($tMoto)->postJson($arqueo)->assertForbidden()->assertJsonPath('codigo', 'DISPOSITIVO_REQUERIDO');
        $this->como($tMoto)->getJson("{$this->base}/me")->assertOk(); // perfil y registro del celular, siempre
        $this->como($admin)->getJson("{$this->base}/admin/usuarios")->assertOk(); // al resto del personal no le afecta

        // Una empresa que ya operaba (tiene usuarios) queda como estaba: sin exigir.
        $this->tenant->run(fn () => (require database_path('migrations/tenant/2026_11_25_170000_exigir_dispositivo_en_empresas_existentes.php'))->up());
        tenancy()->end();
        $this->como($admin)->getJson("{$this->base}/admin/empresa")->assertOk()->assertJsonPath('data.operacion.exigir_dispositivo', false);
        $this->como($tMoto)->postJson($arqueo)->assertUnprocessable();
    }
}
