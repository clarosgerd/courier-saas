<?php

namespace Tests\Feature;

use App\Actions\AddGuiaToManifiestoAction;
use App\Actions\CreateGuiaAction;
use App\Actions\CreateManifiestoAction;
use App\Actions\DispatchManifiestoAction;
use App\Actions\ReceiveManifiestoFisicaAction;
use App\Actions\ReceiveManifiestoItemAction;
use App\Actions\ReceiveManifiestoTeoricaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Transportista;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * T19 del plan, cutover completo a `manifiesto`/`despacho`/`manifiesto_item`
 * (fase 6 de STAGE-CARGO, decisión del usuario posterior a las 10 fases).
 * Reemplaza el `ManifestLifecycleTest` original (contra `Manifest`, que
 * queda congelado -- ver `app/Models/Manifest.php`).
 */
class ManifestLifecycleTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearSucursales(): array
    {
        $origen = Branch::create(['name' => 'Santa Cruz Central', 'city' => 'Santa Cruz', 'address' => 'x', 'ciudad_id' => Ciudad::where('nombre', 'Santa Cruz')->value('id')]);
        $destino = Branch::create(['name' => 'La Paz Central', 'city' => 'La Paz', 'address' => 'y', 'ciudad_id' => Ciudad::where('nombre', 'La Paz')->value('id')]);

        return [$origen, $destino];
    }

    private function crearGuia(string $originCity, string $destinationCity): Guia
    {
        return (new CreateGuiaAction)->handle([
            'sender_name' => 'X', 'sender_phone' => (string) random_int(10000000, 99999999), 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => $originCity, 'destination_city' => $destinationCity,
        ]);
    }

    public function test_ciclo_de_vida_completo_de_un_manifiesto(): void
    {
        $tenant = $this->createTenant('test-manifiesto');
        tenancy()->initialize($tenant);

        $despachador = User::create(['name' => 'D', 'email' => 'd@test-manifiesto.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        $this->actingAs($despachador, 'sanctum');

        [$origen, $destino] = $this->crearSucursales();
        $manifiesto = (new CreateManifiestoAction)->handle(['sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id]);
        $this->assertSame('ABIERTO', $manifiesto->estado);
        $this->assertNotNull($manifiesto->numero);

        $interdepto = $this->crearGuia('Santa Cruz', 'La Paz');
        $local = $this->crearGuia('Santa Cruz', 'Santa Cruz');

        (new AddGuiaToManifiestoAction)->handle($manifiesto, $interdepto);
        $this->assertSame(1, $manifiesto->guias()->count());

        $this->expectException(ValidationException::class);
        try {
            (new AddGuiaToManifiestoAction)->handle($manifiesto, $local);
        } finally {
            $this->assertSame(1, $manifiesto->guias()->count(), 'La guia con ruta distinta no debe haber entrado');
        }
    }

    public function test_agregar_la_misma_guia_dos_veces_al_mismo_manifiesto_no_duplica_el_item(): void
    {
        $tenant = $this->createTenant('test-manifiesto-idempotente');
        tenancy()->initialize($tenant);

        [$origen, $destino] = $this->crearSucursales();
        $manifiesto = (new CreateManifiestoAction)->handle(['sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id]);
        $guia = $this->crearGuia('Santa Cruz', 'La Paz');

        (new AddGuiaToManifiestoAction)->handle($manifiesto, $guia);
        (new AddGuiaToManifiestoAction)->handle($manifiesto, $guia);

        $this->assertSame(1, $manifiesto->guias()->count());
    }

    public function test_despachar_crea_un_despacho_real_pasa_las_guias_a_despachado_y_la_recepcion_en_dos_pasos_cierra_todo(): void
    {
        $tenant = $this->createTenant('test-manifiesto-ciclo');
        tenancy()->initialize($tenant);

        $despachador = User::create(['name' => 'D', 'email' => 'd@test-manifiesto-ciclo.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        $this->actingAs($despachador, 'sanctum');

        [$origen, $destino] = $this->crearSucursales();
        $transportista = Transportista::create(['nombre' => 'Flota propia', 'abreviatura' => 'FP', 'tipo_transporte' => 'BUS']);
        $manifiesto = (new CreateManifiestoAction)->handle(['sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id]);
        $guia = $this->crearGuia('Santa Cruz', 'La Paz');
        (new AddGuiaToManifiestoAction)->handle($manifiesto, $guia);

        $manifiesto = (new DispatchManifiestoAction)->handle($manifiesto, ['transportista_id' => $transportista->id], new RecordGuiaEventoAction);
        $this->assertSame('EN_TRANSITO', $manifiesto->estado);
        $this->assertNotNull($manifiesto->emitido_en);
        $this->assertSame('DES', $guia->refresh()->estado);
        $despacho = $manifiesto->despachos()->first();
        $this->assertNotNull($despacho->numero);
        $this->assertSame('EN_TRANSITO', $despacho->estado);

        $manifiesto = (new ReceiveManifiestoTeoricaAction)->handle($manifiesto, $despachador->id);
        $this->assertSame('RECIBIDO', $manifiesto->estado); // sucursal_destino_id coincide, no hay transbordo
        $item = $manifiesto->items()->first();
        $this->assertSame('RECIBIDO_TEORICO', $item->refresh()->estado);

        (new ReceiveManifiestoItemAction)->handle($item, $despachador->id);
        $this->assertSame('RECIBIDO', $item->refresh()->estado);

        $manifiesto = (new ReceiveManifiestoFisicaAction)->handle($manifiesto, $despachador->id);
        // Llegar a la bodega de destino no es lo mismo que entregarse al
        // destinatario final -- el estado de la guia no se toca.
        $this->assertSame('DES', $guia->refresh()->estado);
        $this->assertSame('RECIBIDO', $item->refresh()->estado); // fue escaneado, no quedó FALTANTE
    }

    public function test_un_item_nunca_escaneado_queda_faltante_al_cerrar_la_recepcion_fisica(): void
    {
        $tenant = $this->createTenant('test-manifiesto-faltante');
        tenancy()->initialize($tenant);

        $user = User::create(['name' => 'D', 'email' => 'd@test-manifiesto-faltante.test', 'password' => bcrypt('x'), 'role' => 'despachador']);
        [$origen, $destino] = $this->crearSucursales();
        $transportista = Transportista::create(['nombre' => 'Flota propia', 'abreviatura' => 'FP', 'tipo_transporte' => 'BUS']);
        $manifiesto = (new CreateManifiestoAction)->handle(['sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id]);
        $guia = $this->crearGuia('Santa Cruz', 'La Paz');
        (new AddGuiaToManifiestoAction)->handle($manifiesto, $guia);
        (new DispatchManifiestoAction)->handle($manifiesto, ['transportista_id' => $transportista->id], new RecordGuiaEventoAction);
        (new ReceiveManifiestoTeoricaAction)->handle($manifiesto, $user->id);

        // Nadie escaneó el item -- se cierra la física sin pasar por ReceiveManifiestoItemAction.
        $manifiesto = (new ReceiveManifiestoFisicaAction)->handle($manifiesto, $user->id);

        $this->assertSame('FALTANTE', $manifiesto->items()->first()->estado);
        $this->assertSame('CON_DIFERENCIAS', $manifiesto->estado);
    }

    public function test_no_se_puede_despachar_un_manifiesto_vacio(): void
    {
        $tenant = $this->createTenant('test-manifiesto-vacio');
        tenancy()->initialize($tenant);

        [$origen, $destino] = $this->crearSucursales();
        $transportista = Transportista::create(['nombre' => 'Flota propia', 'abreviatura' => 'FP', 'tipo_transporte' => 'BUS']);
        $manifiesto = (new CreateManifiestoAction)->handle(['sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id]);

        $this->expectException(ValidationException::class);
        (new DispatchManifiestoAction)->handle($manifiesto, ['transportista_id' => $transportista->id], new RecordGuiaEventoAction);
    }
}
