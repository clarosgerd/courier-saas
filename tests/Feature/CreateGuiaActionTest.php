<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\EventoTracking;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\TarifaSeguro;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Reemplaza CreateShipmentActionTest (T18): ciclo de vida completo de la guía. */
class CreateGuiaActionTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_genera_numero_unico_y_registra_el_primer_evento(): void
    {
        $tenant = $this->createTenant('test-guia-action');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $this->assertNotNull($guia->numero);
        $this->assertSame('PRE', $guia->estado); // canal por defecto WEB -> PRE, no REC

        $this->assertSame(1, $guia->eventos()->count());
        $this->assertSame('PRE', $guia->eventos()->first()->estado);
        $this->assertSame('Guía creada', $guia->eventos()->first()->descripcion);

        $otro = (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $this->assertNotSame($guia->numero, $otro->numero);
    }

    public function test_cada_cambio_de_estado_agrega_un_evento_al_historial_con_el_usuario_real(): void
    {
        $tenant = $this->createTenant('test-guia-history');
        tenancy()->initialize($tenant);

        $user = User::create(['name' => 'Operador', 'email' => 'op@test-guia-history.test', 'password' => bcrypt('x'), 'role' => 'operador']);
        $this->actingAs($user, 'sanctum');

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);

        $accion = new RecordGuiaEventoAction;
        $accion->handle($guia, ['estado' => 'REC']);
        $accion->handle($guia, ['estado' => 'ENT']);

        $this->assertSame(3, $guia->eventos()->count());
        $this->assertSame(['PRE', 'REC', 'ENT'], $guia->eventos()->pluck('estado')->all());
        $this->assertTrue($guia->eventos()->get()->every(fn (EventoTracking $e) => $e->user_id === $user->id));
    }

    private function datosBase(): array
    {
        return [
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ];
    }

    /**
     * Wiring del seguro opcional (sección 8 del .sql) a `CreateGuiaAction`,
     * agregado después de la fase 10 -- las triggers (`fn_guia_valida_seguro`/
     * `fn_valida_seguro_electronico`) ya existían desde la fase 3, pero nada
     * las llamaba todavía.
     */
    public function test_seguro_general_calcula_la_prima_server_side_y_actualiza_la_guia(): void
    {
        $tenant = $this->createTenant('test-guia-seguro-general');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'admite_seguro' => true]);
        TarifaSeguro::create(['categoria' => 'GENERAL', 'tasa' => 0.0150, 'prima_minima' => 10]);

        $guia = (new CreateGuiaAction)->handle([
            ...$this->datosBase(), 'servicio_id' => $servicio->id,
            'seguro' => ['categoria' => 'GENERAL', 'valor_asegurado' => 1000, 'contenido' => 'Ropa'],
        ]);

        $this->assertTrue($guia->asegurado);
        $this->assertEquals(1000, $guia->valor_declarado);
        $this->assertEquals(15, $guia->importe_seguro); // 1000 * 0.015
        $this->assertEquals('GENERAL', $guia->seguro->categoria);
        $this->assertEquals(15, $guia->seguro->prima);
        $this->assertNotNull($guia->cargos()->where('concepto', 'SEGURO')->first());
    }

    public function test_seguro_electronico_exige_que_los_items_sumen_el_valor_asegurado(): void
    {
        $tenant = $this->createTenant('test-guia-seguro-electronico');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'admite_seguro' => true]);
        TarifaSeguro::create(['categoria' => 'ELECTRONICO', 'tasa' => 0.02, 'prima_minima' => 20, 'valor_max_asegurable' => 5000]);

        $guia = (new CreateGuiaAction)->handle([
            ...$this->datosBase(), 'servicio_id' => $servicio->id,
            'seguro' => [
                'categoria' => 'ELECTRONICO', 'valor_asegurado' => 1500, 'contenido' => 'Laptop',
                'items' => [['articulo' => 'Laptop', 'modelo' => 'X1', 'serie_imei' => '123', 'estado' => 'NUEVO', 'valor_unitario' => 1500]],
            ],
        ]);
        $this->assertSame(1, $guia->seguro->items()->count());

        // Items que no cuadran con valor_asegurado: la BD lo rechaza al cerrar
        // la transacción (CONSTRAINT TRIGGER diferida fn_valida_seguro_electronico)
        // -- no es un QueryException como el resto de las reglas de negocio de
        // este dominio, sino un PDOException crudo, porque el error ocurre al
        // hacer COMMIT, no durante un statement puntual.
        $guiaCantidadAntes = Guia::count();
        try {
            (new CreateGuiaAction)->handle([
                ...$this->datosBase(), 'servicio_id' => $servicio->id,
                'seguro' => [
                    'categoria' => 'ELECTRONICO', 'valor_asegurado' => 1500, 'contenido' => 'Laptop',
                    'items' => [['articulo' => 'Laptop', 'modelo' => 'X1', 'serie_imei' => '999', 'estado' => 'NUEVO', 'valor_unitario' => 999]],
                ],
            ]);
            $this->fail('Debería haber rechazado items que no cuadran con el valor asegurado.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('no coincide con el valor asegurado', $e->getMessage());
        }

        // La guía en sí se crea igual (falla solo el seguro, dentro del mismo
        // handle), pero el rollback de la transacción del seguro deja esa guía
        // sin asegurar.
        $guiaRechazada = Guia::orderBy('created_at')->get()->last();
        $this->assertSame($guiaCantidadAntes + 1, Guia::count());
        $this->assertFalse((bool) $guiaRechazada->asegurado);
        $this->assertNull($guiaRechazada->seguro);
    }

    public function test_seguro_se_rechaza_si_el_servicio_de_la_guia_no_admite_seguro(): void
    {
        $tenant = $this->createTenant('test-guia-seguro-no-admite');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'NOI', 'nombre' => 'Sin seguro', 'ambito' => 'NACIONAL', 'admite_seguro' => false]);
        TarifaSeguro::create(['categoria' => 'GENERAL', 'tasa' => 0.0150, 'prima_minima' => 10]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('no admite seguro');

        (new CreateGuiaAction)->handle([
            ...$this->datosBase(), 'servicio_id' => $servicio->id,
            'seguro' => ['categoria' => 'GENERAL', 'valor_asegurado' => 500, 'contenido' => 'Ropa'],
        ]);
    }

    public function test_seguro_se_rechaza_sin_tocar_la_bd_si_no_hay_tarifa_activa_para_la_categoria(): void
    {
        $tenant = $this->createTenant('test-guia-seguro-sin-tarifa');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'admite_seguro' => true]);
        // Ninguna TarifaSeguro configurada para FRAGIL.

        $this->expectException(ValidationException::class);

        (new CreateGuiaAction)->handle([
            ...$this->datosBase(), 'servicio_id' => $servicio->id,
            'seguro' => ['categoria' => 'FRAGIL', 'valor_asegurado' => 500, 'contenido' => 'Vidrio'],
        ]);
    }

    public function test_seguro_se_rechaza_si_el_valor_asegurado_supera_el_maximo_de_la_categoria(): void
    {
        $tenant = $this->createTenant('test-guia-seguro-sobre-tope');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'admite_seguro' => true]);
        TarifaSeguro::create(['categoria' => 'ELECTRONICO', 'tasa' => 0.02, 'prima_minima' => 20, 'valor_max_asegurable' => 5000]);

        $this->expectException(ValidationException::class);

        (new CreateGuiaAction)->handle([
            ...$this->datosBase(), 'servicio_id' => $servicio->id,
            'seguro' => [
                'categoria' => 'ELECTRONICO', 'valor_asegurado' => 9000, 'contenido' => 'Equipo',
                'items' => [['articulo' => 'Equipo', 'modelo' => 'Y1', 'serie_imei' => '999', 'estado' => 'NUEVO', 'valor_unitario' => 9000]],
            ],
        ]);
    }
}
