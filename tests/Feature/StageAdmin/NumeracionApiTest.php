<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\RangoNumeracion;
use Illuminate\Database\QueryException;

/** StageADMIN · ADM-18 Numeración de guías. */
class NumeracionApiTest extends StageAdminTestCase
{
    public function test_asignar_rangos_sin_superposicion_alertar_al_80_y_pasar_al_siguiente_al_agotarse(): void
    {
        $this->empresa('test-sa-numeracion');
        $this->usuario('admin@sa-num.test');
        $sucursal = $this->tenant->run(fn () => Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x'])->id);
        tenancy()->end();
        $admin = $this->token('admin@sa-num.test');
        $base = "{$this->base}/admin/numeracion";

        // Banda chica para la sucursal: 10 números.
        $chico = $this->como($admin)->postJson($base, ['tipo' => 'GUIA', 'sucursal_id' => $sucursal, 'desde' => 1000, 'hasta' => 1009])
            ->assertCreated()
            ->assertJsonPath('data.siguiente', 1000)
            ->assertJsonPath('data.consumido_pct', 0)
            ->assertJsonPath('data.sucursal.abreviatura', 'SCZ')
            ->json('data.id');

        $this->como($admin)->postJson($base, ['tipo' => 'GUIA', 'desde' => 1005, 'hasta' => 2000])
            ->assertUnprocessable()->assertJsonValidationErrors('desde');
        // Otro tipo puede usar la misma banda: numeran cosas distintas.
        $this->como($admin)->postJson($base, ['tipo' => 'MANIFIESTO', 'desde' => 1000, 'hasta' => 1009])->assertCreated();
        $this->como($admin)->postJson($base, ['tipo' => 'GUIA', 'desde' => 50, 'hasta' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('hasta');

        // 8 de 10 usados → alerta.
        $this->tenant->run(function () use ($sucursal) {
            foreach (range(1, 8) as $_) {
                RangoNumeracion::reservarNumero('GUIA', $sucursal);
            }
        });
        tenancy()->end();
        $this->como($admin)->getJson("{$base}?tipo=GUIA")->assertOk()
            ->assertJsonPath('data.0.consumido_pct', 80)
            ->assertJsonPath('data.0.alerta', true)
            ->assertJsonPath('meta.en_alerta', 1);

        // No se puede achicar por debajo de lo usado; sí hasta el último usado (queda agotado).
        $this->como($admin)->patchJson("{$base}/{$chico}", ['hasta' => 1005])->assertUnprocessable()->assertJsonValidationErrors('hasta');
        $this->como($admin)->patchJson("{$base}/{$chico}", ['hasta' => 1007])->assertOk()
            ->assertJsonPath('data.agotado', true)->assertJsonPath('data.alerta', false);

        // Agotado y sin otro rango: error claro, no reusa números.
        $error = null;
        try {
            $this->tenant->run(fn () => RangoNumeracion::reservarNumero('GUIA', $sucursal));
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
            tenancy()->end();
        }
        $this->assertStringContainsString('asigná uno nuevo', (string) $error);

        // Nuevo rango global → la sucursal sigue numerando con él.
        $this->como($admin)->postJson($base, ['tipo' => 'GUIA', 'desde' => 5000, 'hasta' => 9999])->assertCreated();
        $this->assertSame(5000, $this->tenant->run(fn () => RangoNumeracion::reservarNumero('GUIA', $sucursal)));
        tenancy()->end();

        // La base también impide superponer (aunque alguien saltee la API).
        $this->tenant->run(function () {
            try {
                RangoNumeracion::create(['tipo' => 'GUIA', 'desde' => 9000, 'hasta' => 9100, 'siguiente' => 9000]);
                $this->fail('La base aceptó un rango superpuesto.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('rango_numeracion_sin_superposicion', $e->getMessage());
            }
        });
        tenancy()->end();
    }
}
