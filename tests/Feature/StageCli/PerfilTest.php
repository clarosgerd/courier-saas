<?php

namespace Tests\Feature\StageCli;

use App\Actions\RecordGuiaEventoAction;
use App\Mail\AvisoRemitente;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Support\Cli\CodigoAcceso;
use Illuminate\Support\Facades\Mail;

/** StageCLI · CLI-18 Perfil, usuarios, notificaciones y sesiones; y "Alta de servicio". */
class PerfilTest extends StageCliTestCase
{
    use PreparaEnvios;

    private function esperar(): void
    {
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
    }

    public function test_perfil_cambio_de_celular_y_sesiones(): void
    {
        $this->preparar('test-cli-perfil');
        $p = "{$this->base}/cli/perfil";

        $this->como($this->token)->getJson($p)->assertOk()->assertJsonPath('data.usuario.nombre', 'Marco Quispe')
            ->assertJsonPath('data.factura.nit_ci', '6543210');
        $this->como($this->token)->patchJson($p, ['cargo' => 'Dueño', 'cuenta' => ['email' => 'marco@nuevo.bo', 'razon_social' => 'QUISPE SRL']])->assertOk()
            ->assertJsonPath('data.usuario.cargo', 'Dueño')->assertJsonPath('data.cuenta.email', 'marco@nuevo.bo')->assertJsonPath('data.factura.razon_social', 'QUISPE SRL');

        // Celular nuevo: con el código que llega a ese número.
        $this->esperar();
        $s = $this->como($this->token)->postJson("{$p}/celular", ['celular' => '79998887'])->assertOk()->assertJsonPath('enviado_a', '+591 7••• 8887')->json('solicitud');
        $this->como($this->token)->postJson("{$p}/celular/verificar", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo() === '000000' ? '111111' : '000000'])->assertUnprocessable();
        $this->como($this->token)->postJson("{$p}/celular/verificar", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo('79998887')])->assertOk()
            ->assertJsonPath('data.usuario.celular', '79998887')->assertJsonPath('data.cuenta.celular', '79998887');
        // Ahora entra con el celular nuevo.
        $this->esperar();
        $s = $this->postJson("{$this->base}/cli/acceso/codigo", ['tipo' => 'PERSONA', 'carnet' => '6543210', 'celular' => '79998887'])->json('solicitud');
        $otro = $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo(), 'equipo' => 'Android'])->assertOk()->json('token');

        // Sesiones: las dos; cerrar las demás deja solo la actual.
        $this->como($otro)->getJson("{$this->base}/cli/sesiones")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.actual', true)->assertJsonPath('data.0.equipo', 'Android');
        $this->como($otro)->postJson("{$this->base}/cli/sesiones/cerrar-otras")->assertOk()->assertJsonPath('cerradas', 1);
        $this->como($this->token)->getJson("{$this->base}/cli/me")->assertUnauthorized();
        $this->como($otro)->getJson("{$this->base}/cli/sesiones")->assertJsonCount(1, 'data');

        // Una persona no tiene usuarios dependientes.
        $this->como($otro)->getJson("{$this->base}/cli/usuarios")->assertForbidden()->assertJsonPath('codigo', 'SOLO_CORPORATIVO');
    }

    public function test_usuarios_del_nit(): void
    {
        $this->empresa('test-cli-usuarios');
        $s = $this->postJson("{$this->base}/cli/registro", [
            'tipo' => 'CORPORATIVO', 'razon_social' => 'Tienda Kantuta SRL', 'nit' => '1023456027', 'nombre_administrador' => 'Carla Rojas',
            'celular' => '71234521', 'email' => 'carla@kantuta.bo', 'acepta_terminos' => true,
        ])->assertOk()->json('solicitud');
        $carla = $this->postJson("{$this->base}/cli/registro/verificar", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo()])->assertCreated()->json('token');
        $this->tenant->run(fn () => Cliente::query()->update(['estado' => 'ACTIVO']));
        tenancy()->end();
        $u = "{$this->base}/cli/usuarios";

        $this->como($carla)->postJson($u, ['nombre' => 'Juan', 'celular' => '70011223'])->assertUnprocessable()->assertJsonValidationErrors('usuario');
        $juan = $this->como($carla)->postJson($u, ['nombre' => 'Juan Pérez', 'carnet' => '5544332', 'usuario' => 'juan', 'celular' => '70011223',
            'area' => 'Logística', 'puede_credito' => false])->assertCreated()->assertJsonPath('data.rol', 'USUARIO')->json('data.id');
        $this->assertSame('invitacion_cliente', end($this->whatsapps)['plantilla']);
        $this->como($carla)->postJson($u, ['nombre' => 'Otro', 'usuario' => 'JUAN', 'celular' => '70011224'])->assertUnprocessable()->assertJsonValidationErrors('usuario');
        $this->como($carla)->getJson($u)->assertOk()->assertJsonCount(2, 'data');

        // Juan entra con NIT + su usuario + su celular; no administra usuarios.
        $this->esperar();
        $s = $this->postJson("{$this->base}/cli/acceso/codigo", ['tipo' => 'CORPORATIVO', 'nit' => '1023456027', 'usuario' => 'juan', 'celular' => '70011223'])->json('solicitud');
        $tJuan = $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo('70011223')])->assertOk()
            ->assertJsonPath('usuario.nombre', 'Juan Pérez')->assertJsonPath('usuario.puede_credito', false)->json('token');
        $this->como($tJuan)->getJson($u)->assertForbidden()->assertJsonPath('codigo', 'SOLO_ADMIN_CUENTA');

        // Carla no se desactiva a sí misma; a Juan sí: pierde la sesión.
        $carlaId = $this->como($carla)->getJson("{$this->base}/cli/me")->json('usuario.id');
        $this->como($carla)->patchJson("{$u}/{$carlaId}", ['activo' => false])->assertUnprocessable();
        $this->como($carla)->patchJson("{$u}/{$juan}", ['activo' => false])->assertOk()->assertJsonPath('data.activo', false);
        $this->como($tJuan)->getJson("{$this->base}/cli/me")->assertUnauthorized();
    }

    public function test_notificaciones_al_remitente_segun_su_matriz(): void
    {
        Mail::fake();
        $this->preparar('test-cli-notificaciones');
        $n = "{$this->base}/cli/notificaciones";

        $this->como($this->token)->getJson($n)->assertOk()->assertJsonCount(6, 'data.eventos')
            ->assertJsonPath('data.eventos.3.codigo', 'ENTREGADO')->assertJsonPath('data.eventos.3.canales.WHATSAPP', true)
            ->assertJsonPath('data.eventos.3.canales.EMAIL', false);
        $this->como($this->token)->putJson($n, ['eventos' => ['OTRO' => []]])->assertUnprocessable();
        $this->como($this->token)->putJson($n, ['eventos' => ['ENTREGADO' => ['WHATSAPP', 'EMAIL'], 'RECOGIDO' => ['EMAIL']]])->assertOk()
            ->assertJsonPath('data.eventos.1.canales.EMAIL', true)->assertJsonPath('data.eventos.3.canales.EMAIL', true);
        $this->como($this->token)->patchJson("{$this->base}/cli/perfil", ['email' => 'marco@email.com'])->assertOk();

        $guia = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['pago' => ['medio' => 'MENSAJERO']]))->json('data.guia.id');
        $this->whatsapps = [];
        $this->tenant->run(function () use ($guia) {
            foreach (['REC', 'RUT', 'ENT'] as $estado) {
                app(RecordGuiaEventoAction::class)->handle(Guia::find($guia), ['estado' => $estado]);
            }
        });
        tenancy()->end();

        // Recogido: solo correo. Entregado: WhatsApp (plantilla de aviso) y correo. En camino: nada.
        $avisos = collect($this->whatsapps)->where('plantilla', 'aviso_remitente');
        $this->assertCount(1, $avisos);
        $this->assertSame('Entregado', $avisos->first()['parametros'][3]);
        Mail::assertQueued(AvisoRemitente::class, 2);
        Mail::assertQueued(AvisoRemitente::class, fn (AvisoRemitente $m) => $m->evento === 'RECOGIDO' && $m->hasTo('marco@email.com'));
    }

    public function test_alta_de_servicio_manual_y_automatica(): void
    {
        $this->preparar('test-cli-alta-servicio');
        $this->usuario('admin@cli-srv.test');
        [$cod, $carga] = $this->tenant->run(function () {
            $cod = Servicio::create(['codigo' => 'COD', 'nombre' => 'Contra entrega', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5,
                'requiere_habilitacion' => true, 'habilitacion' => 'MANUAL']);
            $carga = Servicio::create(['codigo' => 'CAR', 'nombre' => 'Carga', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5,
                'requiere_habilitacion' => true, 'habilitacion' => 'AUTOMATICA']);
            foreach ([$cod, $carga] as $s) {
                $t = Tarifario::create(['nombre' => $s->nombre, 'servicio_id' => $s->id, 'metodo' => 'MATRIZ', 'vigente_desde' => '2026-01-01']);
                TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $this->vvi, 'ciudad_destino_id' => $this->lpb, 'peso_desde' => 0, 'importe_base' => 60, 'importe_kg_adicional' => 0]);
            }

            return [$cod->id, $carga->id];
        });
        tenancy()->end();
        $cotizar = fn () => collect($this->como($this->token)->postJson("{$this->base}/cli/cotizar", [
            'origen' => ['ciudad_id' => $this->vvi], 'destino' => ['ciudad_id' => $this->lpb], 'piezas' => [['peso_kg' => 1]],
        ])->assertOk()->json('data.servicios'))->pluck('servicio.codigo')->sort()->values()->all();

        $this->como($this->token)->getJson("{$this->base}/cli/servicios")->assertOk()
            ->assertJsonPath('data.0.codigo', 'CAR')->assertJsonPath('data.0.estado', 'SOLICITABLE')
            ->assertJsonPath('data.1.codigo', 'COD')->assertJsonPath('data.1.habilitacion', 'MANUAL')
            ->assertJsonPath('data.2.codigo', 'STD')->assertJsonPath('data.2.estado', 'DISPONIBLE');
        // Sin habilitar no se ofrecen en el cotizador, el catálogo ni la pre-guía.
        $this->assertSame(['EXP', 'STD'], $cotizar());
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['servicio_id' => $cod]))->assertUnprocessable()->assertJsonValidationErrors('servicio_id');

        $s = "{$this->base}/cli/servicios/solicitudes";
        $this->como($this->token)->postJson($s, ['servicio_id' => $this->exp, 'ciudad_origen_id' => $this->vvi, 'destinos' => 'La Paz', 'descripcion' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('servicio_id');
        // Automática: queda habilitado al instante.
        $this->como($this->token)->postJson($s, ['servicio_id' => $carga, 'ciudad_origen_id' => $this->vvi, 'destinos' => 'La Paz', 'descripcion' => 'Muebles'])
            ->assertCreated()->assertJsonPath('data.estado', 'ACTIVO')->assertJsonPath('data.codigo', fn ($c) => str_starts_with($c, 'SOL-SRV-'));
        // Manual: pendiente hasta que la empresa lo aprueba.
        $pedido = $this->como($this->token)->postJson($s, ['servicio_id' => $cod, 'ciudad_origen_id' => $this->vvi, 'destinos' => 'Santa Cruz, Cochabamba y Sucre',
            'descripcion' => 'Entregas de pedidos de nuestra tienda'])->assertCreated()->assertJsonPath('data.estado', 'PENDIENTE')->json('data.id');
        $this->como($this->token)->postJson($s, ['servicio_id' => $cod, 'ciudad_origen_id' => $this->vvi, 'destinos' => 'x', 'descripcion' => 'x'])->assertUnprocessable();
        $this->assertSame(['CAR', 'EXP', 'STD'], $cotizar());

        $admin = $this->token('admin@cli-srv.test');
        $this->como($admin)->getJson("{$this->base}/admin/clientes/solicitudes-servicio")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cliente.nombre', 'Marco Quispe');
        $this->como($admin)->postJson("{$this->base}/admin/clientes/solicitudes-servicio/{$pedido}/aprobar")->assertOk()->assertJsonPath('data.estado', 'ACTIVO');
        $this->assertSame('servicio_habilitado', end($this->whatsapps)['plantilla']);
        $this->como($this->token)->getJson("{$this->base}/cli/servicios")->assertJsonPath('data.1.estado', 'HABILITADO');
        $this->assertSame(['CAR', 'COD', 'EXP', 'STD'], $cotizar());
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['servicio_id' => $cod, 'pago' => ['medio' => 'MENSAJERO']]))->assertCreated();

        // Suspendido: deja de ofrecerse.
        $this->como($admin)->postJson("{$this->base}/admin/clientes/solicitudes-servicio/{$pedido}/suspender")->assertOk();
        $this->assertSame(['CAR', 'EXP', 'STD'], $cotizar());
    }
}
