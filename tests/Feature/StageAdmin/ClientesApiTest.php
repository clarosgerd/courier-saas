<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Direccion;
use App\Models\TipoCliente;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;

/** StageADMIN · ADM-10 Clientes: alta, bandeja de solicitudes, crédito, bloqueo, usuarios del NIT y ventanas. */
class ClientesApiTest extends StageAdminTestCase
{
    public function test_alta_bandeja_de_solicitudes_credito_y_bloqueo(): void
    {
        Bus::fake([SendWhatsAppPlantilla::class]);
        $this->empresa('test-sa-clientes');
        $this->usuario('admin@sa-cli.test');
        [$contado, $empresas, $pendiente] = $this->tenant->run(fn () => [
            TipoCliente::create(['codigo' => 'B', 'descripcion' => 'Contado', 'permite_credito' => false])->id,
            TipoCliente::create(['codigo' => 'A', 'descripcion' => 'Empresas', 'permite_credito' => true])->id,
            // Alta desde StageCLI: un corporativo queda pendiente de aprobación.
            Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Farmacia Sur', 'razon_social' => 'Farmacia Sur SRL',
                'nit' => '555001', 'celular' => '70000001', 'canal_alta' => 'WEB'])->id,
        ]);
        tenancy()->end();
        $admin = $this->token('admin@sa-cli.test');
        $c = "{$this->base}/admin/clientes";

        // Alta en ADMIN: activa al instante, con código automático.
        $persona = $this->como($admin)->postJson($c, [
            'tipo_persona' => 'NATURAL', 'nombre' => 'Lucía Rojas', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '4455667', 'celular' => '71112222',
        ])->assertCreated()
            ->assertJsonPath('data.estado', 'ACTIVO')
            ->assertJsonPath('data.codigo', fn ($v) => str_starts_with($v, 'CLI-'))
            ->assertJsonPath('data.documento', 'CI 4455667')
            ->assertJsonPath('data.alta.canal', 'ADMIN')
            ->json('data.id');

        $this->como($admin)->postJson($c, ['tipo_persona' => 'NATURAL', 'nombre' => 'Otra', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '4455667'])
            ->assertUnprocessable()->assertJsonValidationErrors('nro_documento');
        $this->como($admin)->postJson($c, ['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Sin NIT'])
            ->assertUnprocessable()->assertJsonValidationErrors(['nit', 'razon_social']);
        $this->como($admin)->postJson($c, ['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Copia', 'razon_social' => 'X', 'nit' => '555001'])
            ->assertUnprocessable()->assertJsonValidationErrors('nit');

        // Bandeja: aprobar con tipo de cliente y crédito; el tipo "Contado" no permite crédito.
        $this->como($admin)->getJson("{$c}?estado=PENDIENTE")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.pendientes', 1)->assertJsonPath('data.0.documento', 'NIT 555001');
        $this->como($admin)->postJson("{$c}/{$pendiente}/aprobar", ['tipo_cliente_id' => $contado, 'modalidad_pago' => 'CREDITO', 'limite_credito' => 5000, 'dias_credito' => 30])
            ->assertUnprocessable()->assertJsonValidationErrors('modalidad_pago');
        $this->como($admin)->postJson("{$c}/{$pendiente}/aprobar", ['tipo_cliente_id' => $empresas, 'modalidad_pago' => 'CREDITO', 'limite_credito' => 5000])
            ->assertUnprocessable()->assertJsonValidationErrors('limite_credito'); // faltan los días
        $this->como($admin)->postJson("{$c}/{$pendiente}/aprobar", ['tipo_cliente_id' => $empresas, 'modalidad_pago' => 'CREDITO', 'limite_credito' => 5000, 'dias_credito' => 30])
            ->assertOk()->assertJsonPath('data.estado', 'ACTIVO')->assertJsonPath('data.alta.aprobado_por', 'Admin');
        Bus::assertDispatched(SendWhatsAppPlantilla::class, fn ($j) => $j->celular === '70000001' && $j->claveConfig === 'plantilla_cliente_aprobado');
        $this->como($admin)->postJson("{$c}/{$pendiente}/aprobar")->assertUnprocessable()->assertJsonValidationErrors('estado');

        // Saldo y vencido de la cuenta corriente: 800 + 400 (vencido) - 300 abonado.
        $this->tenant->run(function () use ($pendiente) {
            CuentaCorrienteMov::create(['cliente_id' => $pendiente, 'tipo' => 'CARGO', 'importe' => 800, 'vence_en' => now()->addDays(10)->toDateString()]);
            CuentaCorrienteMov::create(['cliente_id' => $pendiente, 'tipo' => 'CARGO', 'importe' => 400, 'vence_en' => now()->subDays(5)->toDateString()]);
            CuentaCorrienteMov::create(['cliente_id' => $pendiente, 'tipo' => 'ABONO', 'importe' => -300]);
        });
        tenancy()->end();
        $this->como($admin)->getJson("{$c}/{$pendiente}")->assertOk()
            ->assertJsonPath('data.credito.saldo', 900)
            ->assertJsonPath('data.credito.vencido', 100)
            ->assertJsonPath('data.credito.disponible', 4100)
            ->assertJsonPath('data.saldo', 900);

        // Bloqueo manual con motivo, y vuelta.
        $this->como($admin)->postJson("{$c}/{$pendiente}/bloquear")->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($admin)->postJson("{$c}/{$pendiente}/bloquear", ['motivo' => 'Deuda vencida'])->assertOk()
            ->assertJsonPath('data.credito.bloqueado', true)
            ->assertJsonPath('data.ultimo_cambio.descripcion', 'bloqueado');
        // Bloqueado no genera envíos nuevos.
        $crearGuia = fn () => (new CreateGuiaAction)->handle([
            'cliente_id' => $pendiente, 'sender_name' => 'Farmacia Sur', 'sender_phone' => '70000001', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '7', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $this->tenant->run(function () use ($crearGuia) {
            try {
                $crearGuia();
                $this->fail('Un cliente bloqueado pudo generar una guía.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('bloqueado', $e->errors()['cliente_id'][0]);
            }
        });
        tenancy()->end();

        $this->como($admin)->postJson("{$c}/{$pendiente}/desbloquear")->assertOk()->assertJsonPath('data.estado', 'ACTIVO');
        $this->tenant->run(fn () => $this->assertNotNull($crearGuia()->id));
        tenancy()->end();

        // Rechazo de otra solicitud, con motivo obligatorio y aviso.
        $otra = $this->tenant->run(fn () => Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Dudosa', 'razon_social' => 'D', 'nit' => '999', 'celular' => '70000009'])->id);
        tenancy()->end();
        $this->como($admin)->postJson("{$c}/{$otra}/rechazar", ['motivo' => 'NIT no válido'])->assertOk()
            ->assertJsonPath('data.estado', 'RECHAZADO')->assertJsonPath('data.alta.motivo_rechazo', 'NIT no válido');
        Bus::assertDispatched(SendWhatsAppPlantilla::class, fn ($j) => $j->claveConfig === 'plantilla_cliente_rechazado' && $j->parametros[2] === 'NIT no válido');

        // Edición parcial y búsqueda.
        $this->como($admin)->patchJson("{$c}/{$persona}", ['email' => 'lucia@correo.test', 'expedidor_conocido' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('expedidor_conocido_vence');
        $this->como($admin)->patchJson("{$c}/{$persona}", ['email' => 'lucia@correo.test', 'expedidor_conocido' => true, 'expedidor_conocido_vence' => now()->addYear()->toDateString()])
            ->assertOk()->assertJsonPath('data.seguridad_aerea.vigente', true)->assertJsonPath('data.datos.email', 'lucia@correo.test');
        $this->como($admin)->getJson("{$c}?q=4455667")->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_usuarios_del_nit_y_ventanas_de_recojo(): void
    {
        $this->empresa('test-sa-clientes-dep');
        $this->usuario('admin@sa-dep.test');
        $moto = $this->usuario('moto@sa-dep.test', 'mensajero');
        $caja = $this->usuario('caja@sa-dep.test', 'cajero');
        [$corp, $persona, $direccion] = $this->tenant->run(function () {
            $corp = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Importadora', 'razon_social' => 'Imp SA', 'nit' => '100200', 'canal_alta' => 'ADMIN']);
            $persona = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Juan', 'canal_alta' => 'ADMIN']);
            $direccion = Direccion::create(['cliente_id' => $corp->id, 'alias' => 'Depósito', 'ciudad_id' => Ciudad::where('codigo', 'VVI')->value('id'),
                'calle' => 'Av. Banzer 100', 'punto' => [-63.18, -17.78]]);

            return [$corp->id, $persona->id, $direccion->id];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-dep.test');
        $c = "{$this->base}/admin/clientes";

        $usuario = $this->como($admin)->postJson("{$c}/{$corp}/usuarios", ['nombre' => 'Carla', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '321', 'celular' => '72223333', 'puede_credito' => false])
            ->assertCreated()->assertJsonPath('data.puede_credito', false)->json('data.id');
        $this->como($admin)->patchJson("{$c}/{$corp}/usuarios/{$usuario}", ['area' => 'Logística'])->assertOk()->assertJsonPath('data.area', 'Logística');
        $this->como($admin)->postJson("{$c}/{$persona}/usuarios", ['nombre' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('cliente');

        // Ventanas: FIJO exige dirección propia; mínimo 30 min; mensajero habitual con rol mensajero.
        $this->como($admin)->postJson("{$c}/{$corp}/ventanas", ['tipo' => 'FIJO', 'dias_semana' => [1, 3, 5], 'hora_desde' => '09:00', 'hora_hasta' => '09:15', 'user_id' => $caja])
            ->assertUnprocessable()->assertJsonValidationErrors(['direccion_id', 'hora_hasta', 'user_id']);
        $ventana = $this->como($admin)->postJson("{$c}/{$corp}/ventanas", [
            'tipo' => 'FIJO', 'direccion_id' => $direccion, 'dias_semana' => [5, 1, 3], 'hora_desde' => '09:00', 'hora_hasta' => '11:00', 'user_id' => $moto,
        ])->assertCreated()
            ->assertJsonPath('data.dias_semana', [1, 3, 5])
            ->assertJsonPath('data.direccion.texto', 'Depósito')
            ->assertJsonPath('data.mensajero_habitual.nombre', 'Moto')
            ->json('data.id');
        $this->como($admin)->postJson("{$c}/{$corp}/ventanas", ['tipo' => 'A_DEMANDA', 'dias_semana' => [6], 'hora_desde' => '08:00', 'hora_hasta' => '12:00'])
            ->assertCreated()->assertJsonPath('data.direccion', null); // todas las direcciones
        $this->como($admin)->patchJson("{$c}/{$corp}/ventanas/{$ventana}", ['activa' => false])->assertOk()->assertJsonPath('data.activa', false);
        $this->como($admin)->patchJson("{$c}/{$persona}/ventanas/{$ventana}", ['activa' => true])->assertNotFound();

        $this->como($admin)->getJson("{$c}/{$corp}")->assertOk()
            ->assertJsonCount(1, 'data.usuarios')
            ->assertJsonCount(1, 'data.direcciones')
            ->assertJsonCount(2, 'data.ventanas_recojo');
    }
}
