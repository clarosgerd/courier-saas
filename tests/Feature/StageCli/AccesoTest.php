<?php

namespace Tests\Feature\StageCli;

use App\Models\Cliente;
use App\Models\ClienteUsuario;
use App\Models\User;
use App\Support\Cli\CodigoAcceso;

/** StageCLI · CLI-01/02: registro e ingreso con código por WhatsApp. */
class AccesoTest extends StageCliTestCase
{
    public function test_registro_de_persona_e_ingreso_con_codigo(): void
    {
        $this->empresa('test-cli-persona');
        $r = "{$this->base}/cli/registro";

        $this->postJson($r, ['tipo' => 'PERSONA', 'celular' => '71234567'])->assertUnprocessable()
            ->assertJsonValidationErrors(['nombre', 'carnet', 'acepta_terminos']);

        // Paso 1: los datos y el código al celular.
        $solicitud = $this->postJson($r, [
            'tipo' => 'PERSONA', 'nombre' => 'Marco Quispe', 'carnet' => '6543210 LP', 'celular' => '+591 71234567',
            'email' => 'marco@email.com', 'acepta_terminos' => true, 'factura' => ['nit_ci' => '6543210', 'razon_social' => 'QUISPE'],
        ])->assertOk()->assertJsonPath('enviado_a', '+591 7••• 4567')->json('solicitud');
        $codigo = $this->ultimoCodigo();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $codigo);

        // Paso 2: código incorrecto (quedan intentos), después el correcto → cuenta activa (alta automática).
        $v = "{$this->base}/cli/registro/verificar";
        $otro = $codigo === '000000' ? '111111' : '000000';
        $this->postJson($v, ['solicitud' => $solicitud, 'codigo' => $otro])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', 'Código incorrecto. Te quedan 2 intentos.');
        $token = $this->postJson($v, ['solicitud' => $solicitud, 'codigo' => $codigo, 'recordar' => true, 'equipo' => 'Chrome'])->assertCreated()
            ->assertJsonPath('cliente.estado', 'ACTIVO')->assertJsonPath('acceso', 'COMPLETO')
            ->assertJsonPath('cliente.documento.numero', '6543210')->assertJsonPath('cliente.nit', '6543210')
            ->assertJsonPath('usuario.es_admin', true)->json('token');
        // El código no se reusa.
        $this->postJson($v, ['solicitud' => $solicitud, 'codigo' => $codigo])->assertUnprocessable();

        $this->como($token)->getJson("{$this->base}/cli/me")->assertOk()->assertJsonPath('cliente.nombre', 'Marco Quispe')
            ->assertJsonPath('cliente.codigo', fn ($c) => str_starts_with($c, 'CLI-'));

        // Ya tiene cuenta: el registro con el mismo carnet manda a ingresar.
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
        $this->postJson($r, ['tipo' => 'PERSONA', 'nombre' => 'Otro', 'carnet' => '6543210', 'celular' => '70000000', 'acepta_terminos' => true])
            ->assertStatus(409)->assertJsonPath('codigo', 'CUENTA_EXISTENTE');

        // Ingreso: carnet (con o sin extensión) + celular (en cualquier formato).
        $solicitud = $this->postJson("{$this->base}/cli/acceso/codigo", ['tipo' => 'PERSONA', 'carnet' => '6543210', 'celular' => '71234567'])
            ->assertOk()->json('solicitud');
        $this->como('x')->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo()])->assertOk()
            ->assertJsonPath('usuario.nombre', 'Marco Quispe')->assertJsonStructure(['token', 'expira_en', 'usuario', 'cliente', 'acceso']);

        // Con el usuario de StageCLI no se entra por el login del personal, ni al revés.
        $email = $this->tenant->run(fn () => User::where('role', 'cliente')->value('email'));
        tenancy()->end();
        $this->postJson("{$this->base}/login", ['email' => $email, 'password' => 'x'])->assertUnprocessable();
        $this->como($token)->getJson("{$this->base}/admin/clientes")->assertForbidden()->assertJsonPath('codigo', 'SIN_PERMISO');
        $this->usuario('admin@cli-p.test');
        $this->como($this->token('admin@cli-p.test'))->getJson("{$this->base}/cli/me")->assertForbidden();

        $this->como($token)->postJson("{$this->base}/cli/logout")->assertOk();
    }

    public function test_corporativo_pendiente_de_aprobacion_e_ingreso_por_correo(): void
    {
        $this->empresa('test-cli-corp');
        $this->usuario('admin@cli-c.test');
        $solicitud = $this->postJson("{$this->base}/cli/registro", [
            'tipo' => 'CORPORATIVO', 'razon_social' => 'Tienda Kantuta SRL', 'nit' => '1023456027', 'nombre_administrador' => 'Carla Rojas',
            'cargo' => 'Administradora', 'celular' => '71234521', 'email' => 'carla@kantuta.bo', 'acepta_terminos' => true,
        ])->assertOk()->json('solicitud');
        $token = $this->postJson("{$this->base}/cli/registro/verificar", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo()])->assertCreated()
            ->assertJsonPath('cliente.estado', 'PENDIENTE')->assertJsonPath('acceso', 'LIMITADO')
            ->assertJsonPath('usuario.email', 'carla@kantuta.bo')->assertJsonPath('usuario.cargo', 'Administradora')->json('token');
        $this->como($token)->getJson("{$this->base}/cli/me")->assertOk()->assertJsonPath('cliente.estado', 'PENDIENTE');

        // StageADMIN la aprueba (ADM-10) y le avisa por WhatsApp.
        $id = $this->tenant->run(fn () => Cliente::where('nit', '1023456027')->value('id'));
        tenancy()->end();
        $this->como($this->token('admin@cli-c.test'))->postJson("{$this->base}/admin/clientes/{$id}/aprobar")->assertOk();
        $this->como($token)->getJson("{$this->base}/cli/me")->assertOk()->assertJsonPath('cliente.estado', 'ACTIVO')->assertJsonPath('acceso', 'COMPLETO');

        // Ingreso corporativo: NIT + correo (o usuario) + celular. Un dato que no coincide: misma respuesta, el código no sirve.
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
        $a = "{$this->base}/cli/acceso/codigo";
        $enviados = count($this->whatsapps);
        $falsa = $this->postJson($a, ['tipo' => 'CORPORATIVO', 'nit' => '1023456027', 'usuario' => 'otra@kantuta.bo', 'celular' => '71234521'])
            ->assertOk()->json('solicitud');
        $this->assertCount($enviados, $this->whatsapps);
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $falsa, 'codigo' => '123456'])->assertUnprocessable();

        $this->tenant->run(fn () => ClienteUsuario::where('email', 'carla@kantuta.bo')->update(['usuario' => 'carla']));
        tenancy()->end();
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
        $solicitud = $this->postJson($a, ['tipo' => 'CORPORATIVO', 'nit' => '1023456027', 'usuario' => 'CARLA', 'celular' => '+591 71234521'])->assertOk()->json('solicitud');
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo()])->assertOk()
            ->assertJsonPath('cliente.razon_social', 'Tienda Kantuta SRL');
    }

    public function test_bloqueo_reenvio_y_vencimiento(): void
    {
        $this->empresa('test-cli-otp');
        $this->registrarPersona('7845123', '76543298');
        $a = "{$this->base}/cli/acceso/codigo";
        $datos = ['tipo' => 'PERSONA', 'carnet' => '7845123', 'celular' => '76543298'];

        $solicitud = $this->postJson($a, $datos)->assertOk()->json('solicitud');
        // Reenviar recién a los 45 segundos.
        $this->postJson($a, $datos)->assertStatus(429)->assertJsonPath('codigo', 'REENVIO_PRONTO');

        // Vence a los 5 minutos.
        $codigo = $this->ultimoCodigo();
        $this->travel(CodigoAcceso::VIGENCIA_MIN * 60 + 1)->seconds();
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $codigo])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', 'El código venció. Pedí uno nuevo.');

        // 3 intentos fallidos: bloqueado 15 minutos (ni verificar ni pedir otro código).
        $solicitud = $this->postJson($a, $datos)->assertOk()->json('solicitud');
        $codigo = $this->ultimoCodigo();
        $malo = $codigo === '000000' ? '111111' : '000000';
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $malo])->assertUnprocessable();
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $malo])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', 'Código incorrecto. Te queda 1 intento.');
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $malo])->assertStatus(429)->assertJsonPath('codigo', 'OTP_BLOQUEADO');
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $codigo])->assertStatus(429);
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
        $this->postJson($a, $datos)->assertStatus(429)->assertJsonPath('codigo', 'OTP_BLOQUEADO');

        $this->travel(CodigoAcceso::BLOQUEO_MIN)->minutes();
        $solicitud = $this->postJson($a, $datos)->assertOk()->json('solicitud');
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo()])->assertOk();
    }

    public function test_primer_ingreso_de_un_cliente_del_mostrador_y_usuario_desactivado(): void
    {
        $this->empresa('test-cli-mostrador');
        $this->tenant->run(fn () => Cliente::create([
            'tipo_persona' => 'NATURAL', 'nombre' => 'Ana Flores', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '4455667',
            'celular' => '70011223', 'canal_alta' => 'MOSTRADOR',
        ]));
        tenancy()->end();

        // Sin usuario del portal todavía: con el carnet y el celular de su ficha se crea su acceso.
        $solicitud = $this->postJson("{$this->base}/cli/acceso/codigo", ['tipo' => 'PERSONA', 'carnet' => '4455667', 'celular' => '70011223'])->assertOk()->json('solicitud');
        $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo()])->assertOk()
            ->assertJsonPath('cliente.nombre', 'Ana Flores')->assertJsonPath('usuario.es_admin', true);
        $this->tenant->run(function () {
            $this->assertSame(1, ClienteUsuario::count());
            $this->assertNotNull(Cliente::where('nro_documento', '4455667')->value('user_id'));
            ClienteUsuario::query()->update(['activo' => false]);
        });
        tenancy()->end();

        // Desactivado: no recibe código (la respuesta es la misma, sin revelar nada).
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
        $enviados = count($this->whatsapps);
        $this->postJson("{$this->base}/cli/acceso/codigo", ['tipo' => 'PERSONA', 'carnet' => '4455667', 'celular' => '70011223'])->assertOk();
        $this->assertCount($enviados, $this->whatsapps);
    }
}
