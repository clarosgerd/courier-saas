<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Pieza;
use App\Models\UbicacionAlmacen;

/** StageADMIN · ADM-19 Almacenes, zonas y ubicaciones. */
class AlmacenApiTest extends StageAdminTestCase
{
    public function test_arbol_zonas_generar_ubicaciones_ocupacion_y_etiquetas(): void
    {
        $this->empresa('test-sa-almacen');
        $this->usuario('admin@sa-alm.test');
        $this->usuario('ope@sa-alm.test', 'operador');
        $sucursal = $this->tenant->run(fn () => Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x'])->id);
        tenancy()->end();
        $admin = $this->token('admin@sa-alm.test');
        $a = "{$this->base}/admin";

        $almacen = $this->como($admin)->postJson("{$a}/almacenes", ['nombre' => 'Central', 'tipo' => 'GENERAL', 'sucursal_id' => $sucursal])
            ->assertCreated()->assertJsonPath('data.activo', true)->json('data.id');
        $this->como($admin)->postJson("{$a}/almacenes", ['nombre' => 'X', 'tipo' => 'BODEGA', 'sucursal_id' => $sucursal])
            ->assertUnprocessable()->assertJsonValidationErrors('tipo');

        $zona = $this->como($admin)->postJson("{$a}/almacenes/{$almacen}/zonas", ['codigo' => 'a', 'nombre' => 'General A', 'tipo' => 'GENERAL'])
            ->assertCreated()->assertJsonPath('data.codigo', 'A')->json('data.id');
        $this->como($admin)->postJson("{$a}/almacenes/{$almacen}/zonas", ['codigo' => 'A', 'nombre' => 'Repetida', 'tipo' => 'GENERAL'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($admin)->postJson("{$a}/almacenes/{$almacen}/zonas", ['codigo' => 'ORU', 'nombre' => 'Despacho a Oruro', 'tipo' => 'DESPACHO', 'sucursal_destino_id' => $sucursal])
            ->assertCreated()->assertJsonPath('data.sucursal_destino_id', $sucursal);

        // Generar A-01-1 … A-03-2 (6); repetir con una fila más solo crea las 2 nuevas.
        $this->como($admin)->postJson("{$a}/zonas/{$zona}/ubicaciones/generar", ['filas' => 3, 'niveles' => 2, 'capacidad_piezas' => 2])
            ->assertCreated()->assertJsonPath('data.creadas', 6)->assertJsonPath('data.codigos.0', 'A-01-1');
        $this->como($admin)->postJson("{$a}/zonas/{$zona}/ubicaciones/generar", ['filas' => 4, 'niveles' => 2, 'capacidad_piezas' => 2])
            ->assertCreated()->assertJsonPath('data.creadas', 2)->assertJsonPath('data.ya_existian', 6);
        $this->como($admin)->postJson("{$a}/zonas/{$zona}/ubicaciones", ['codigo' => 'a-01-1', 'tipo' => 'RACK'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $jaula = $this->como($admin)->postJson("{$a}/zonas/{$zona}/ubicaciones", ['codigo' => 'a-jaula', 'tipo' => 'JAULA', 'capacidad_piezas' => 10])
            ->assertCreated()->assertJsonPath('data.codigo', 'A-JAULA')->json('data.id');

        // Ubicar 2 piezas en A-01-1 (capacidad 2): llena; una entregada ya no cuenta.
        $this->tenant->run(function () {
            $crear = fn () => (new CreateGuiaAction)->handle([
                'sender_name' => 'R', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'D',
                'recipient_phone' => '7', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
            ]);
            $ubicacion = UbicacionAlmacen::where('codigo', 'A-01-1')->value('id');
            Pieza::whereIn('guia_id', [$crear()->id, $crear()->id])->update(['ubicacion_id' => $ubicacion]);
            Pieza::where('guia_id', $crear()->id)->update(['ubicacion_id' => $ubicacion, 'estado' => 'ENT']);
        });
        tenancy()->end();

        $this->como($admin)->getJson("{$a}/zonas/{$zona}/ubicaciones")->assertOk()
            ->assertJsonCount(9, 'data')
            ->assertJsonPath('data.0.codigo', 'A-01-1')
            ->assertJsonPath('data.0.piezas', 2)
            ->assertJsonPath('data.0.ocupacion_pct', 100)
            ->assertJsonPath('data.0.llena', true);
        $this->como($admin)->getJson("{$a}/almacenes")->assertOk()
            ->assertJsonPath('data.0.sucursal.abreviatura', 'SCZ')
            ->assertJsonPath('data.0.piezas', 2)
            ->assertJsonPath('data.0.almacenes.0.ubicaciones', 9)
            ->assertJsonPath('data.0.almacenes.0.zonas.0.codigo', 'A')
            ->assertJsonPath('data.0.almacenes.0.zonas.0.piezas', 2);

        // No se desactiva una ubicación con piezas; una vacía sí.
        $ocupada = $this->tenant->run(fn () => UbicacionAlmacen::where('codigo', 'A-01-1')->value('id'));
        tenancy()->end();
        $this->como($admin)->patchJson("{$a}/zonas/{$zona}/ubicaciones/{$ocupada}", ['activa' => false])->assertUnprocessable()->assertJsonValidationErrors('activa');
        $this->como($admin)->patchJson("{$a}/zonas/{$zona}/ubicaciones/{$jaula}", ['activa' => false])->assertOk()->assertJsonPath('data.activa', false);

        // Etiquetas: PDF con las activas.
        $pdf = $this->como($admin)->get("{$a}/zonas/{$zona}/etiquetas")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->como($this->token('ope@sa-alm.test'))->getJson("{$a}/almacenes")->assertForbidden();
    }
}
