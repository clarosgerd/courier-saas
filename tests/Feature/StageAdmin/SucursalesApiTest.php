<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\Ciudad;

/** StageADMIN · ADM-03 Sucursales y hubs. */
class SucursalesApiTest extends StageAdminTestCase
{
    public function test_crea_edita_filtra_y_desactiva_sucursales_con_horarios_y_ubicacion(): void
    {
        $this->empresa('test-sa-sucursales');
        $this->usuario('admin@sa-suc.test');
        $this->usuario('ope@sa-suc.test', 'operador');
        [$scz, $lpb] = $this->tenant->run(fn () => [Ciudad::where('codigo', 'VVI')->first(), Ciudad::where('codigo', 'LPB')->first()]);
        tenancy()->end();
        $admin = $this->token('admin@sa-suc.test');

        $creada = $this->como($admin)->postJson("{$this->base}/admin/sucursales", [
            'abreviatura' => 'scz1',
            'nombre' => 'Santa Cruz Centro',
            'tipo' => 'OFICINA',
            'ciudad_id' => $scz->id,
            'direccion' => 'Av. Cañoto 123',
            'telefono' => '33445566',
            'lat' => -17.7833, 'lng' => -63.1821,
            'horarios' => [
                ['dia_semana' => 1, 'desde' => '08:00', 'hasta' => '12:30'],
                ['dia_semana' => 1, 'desde' => '14:30', 'hasta' => '19:00'],
                ['dia_semana' => 6, 'desde' => '09:00', 'hasta' => '13:00'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.abreviatura', 'SCZ1')
            ->assertJsonPath('data.ciudad.nombre', $scz->nombre)
            ->assertJsonPath('data.lat', -17.7833)
            ->assertJsonPath('data.activa', true)
            ->assertJsonCount(3, 'data.horarios')
            ->json('data');

        // Ciudad de texto (columna vieja que leen guías/almacén) sincronizada.
        $this->assertSame($scz->nombre, $this->tenant->run(fn () => Branch::find($creada['id'])->city));
        tenancy()->end();

        $this->como($admin)->postJson("{$this->base}/admin/sucursales", [
            'abreviatura' => 'SCZ1', 'nombre' => 'Otra', 'tipo' => 'NAVE', 'ciudad_id' => 999999, 'direccion' => 'x',
            'horarios' => [
                ['dia_semana' => 2, 'desde' => '08:00', 'hasta' => '13:00'],
                ['dia_semana' => 2, 'desde' => '12:00', 'hasta' => '18:00'],
                ['dia_semana' => 3, 'desde' => '18:00', 'hasta' => '09:00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['abreviatura', 'tipo', 'ciudad_id', 'horarios']);

        $this->como($admin)->postJson("{$this->base}/admin/sucursales", [
            'abreviatura' => 'LPZHUB', 'nombre' => 'Hub El Alto', 'tipo' => 'HUB', 'ciudad_id' => $lpb->id, 'direccion' => 'Zona aeropuerto',
            'es_hub_transito' => true,
        ])->assertCreated()->assertJsonPath('data.es_hub_transito', true)->assertJsonPath('data.horario_hoy', null);

        // Edición parcial: `horarios` reemplaza todo, lo demás queda como estaba.
        $this->como($admin)->patchJson("{$this->base}/admin/sucursales/{$creada['id']}", [
            'nombre' => 'Santa Cruz Centro (Matriz)',
            'horarios' => [['dia_semana' => 7, 'desde' => '10:00', 'hasta' => '12:00']],
        ])->assertOk()
            ->assertJsonPath('data.nombre', 'Santa Cruz Centro (Matriz)')
            ->assertJsonPath('data.telefono', '33445566')
            ->assertJsonPath('data.horarios', [['dia_semana' => 7, 'desde' => '10:00', 'hasta' => '12:00']]);

        $this->como($admin)->patchJson("{$this->base}/admin/sucursales/{$creada['id']}", ['activa' => false])->assertOk();

        $this->como($admin)->getJson("{$this->base}/admin/sucursales?activa=1")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.abreviatura', 'LPZHUB');
        $this->como($admin)->getJson("{$this->base}/admin/sucursales?q=matriz")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.activa', false);

        $this->como($this->token('ope@sa-suc.test'))->getJson("{$this->base}/admin/sucursales")->assertForbidden();
    }
}
