<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Ciudad;

/** StageADMIN · ADM-09 Recargos (y que el cotizador los cobre) y ADM-16 Reglas de excepción/SLA. */
class RecargosReglasApiTest extends StageAdminTestCase
{
    public function test_recargos_con_condicion_y_vigencias_y_el_cotizador_los_cobra(): void
    {
        $this->empresa('test-sa-recargos');
        $this->usuario('admin@sa-rec.test');
        $this->usuario('caja@sa-rec.test', 'cajero');
        $scz = $this->tenant->run(fn () => Ciudad::where('codigo', 'VVI')->first());
        tenancy()->end();
        $admin = $this->token('admin@sa-rec.test');

        // Precio base: Santa Cruz → Santa Cruz, Bs 20 cualquier peso.
        $servicio = $this->como($admin)->postJson("{$this->base}/admin/servicios", [
            'codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'LOCAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5,
        ])->json('data.id');
        $tarifario = $this->como($admin)->postJson("{$this->base}/admin/tarifarios", [
            'nombre' => 'Local', 'servicio_id' => $servicio, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString(),
        ])->json('data.id');
        $this->como($admin)->putJson("{$this->base}/admin/tarifarios/{$tarifario}/rutas/{$scz->id}/{$scz->id}", ['filas' => [
            ['desde' => 0, 'hasta' => null, 'base' => 20, 'adicional' => 0],
        ]])->assertOk();

        $pesado = $this->como($admin)->postJson("{$this->base}/admin/recargos", [
            'codigo' => 'pesado', 'nombre' => 'Carga pesada', 'tipo' => 'PORCENTAJE', 'valor' => 10,
            'condicion' => ['peso_kg_mayor' => 20, 'sobre' => 'flete'],
        ])->assertCreated()
            ->assertJsonPath('data.codigo', 'PESADO')
            ->assertJsonPath('data.condicion', ['peso_kg_mayor' => 20]) // `sobre: flete` es el default: no se guarda
            ->assertJsonPath('data.condicion_texto', 'Si la pieza pesa más de 20 kg')
            ->json('data.id');

        $this->como($admin)->postJson("{$this->base}/admin/recargos", [
            'codigo' => 'X', 'nombre' => 'Mal', 'tipo' => 'PORCENTAJE', 'valor' => 150, 'condicion' => ['zona' => 'norte'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['condicion']);
        $this->como($admin)->postJson("{$this->base}/admin/recargos", [
            'codigo' => 'X', 'nombre' => 'Mal', 'tipo' => 'PORCENTAJE', 'valor' => 150,
        ])->assertUnprocessable()->assertJsonValidationErrors(['valor']);

        $cotizar = fn (float $kg) => $this->postJson('http://test-sa-recargos.courier-saas.test/api/public/quote', [
            'origin_city' => $scz->nombre, 'destination_city' => $scz->nombre, 'servicio_id' => $servicio, 'weight_kg' => $kg,
        ])->assertOk()->json('data.price');

        $this->assertEquals(20, $cotizar(5));
        $this->assertEquals(22, $cotizar(30)); // 20 + 10 %

        // Combustible con vigencias: la nueva cierra la anterior y manda el valor vigente.
        $comb = $this->como($admin)->postJson("{$this->base}/admin/recargos", [
            'codigo' => 'COMB', 'nombre' => 'Combustible', 'tipo' => 'PORCENTAJE', 'valor' => 0,
        ])->assertCreated()->json('data.id');
        $this->como($admin)->postJson("{$this->base}/admin/recargos/{$comb}/vigencias", ['valor' => 5, 'vigente_desde' => now()->subMonth()->toDateString()])->assertCreated();
        $this->como($admin)->postJson("{$this->base}/admin/recargos/{$comb}/vigencias", ['valor' => 4, 'vigente_desde' => now()->subMonths(2)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('vigente_desde');
        $this->como($admin)->postJson("{$this->base}/admin/recargos/{$comb}/vigencias", ['valor' => 8, 'vigente_desde' => now()->toDateString()])
            ->assertCreated()
            ->assertJsonPath('data.usa_vigencias', true)
            ->assertJsonPath('data.valor_vigente', 8)
            ->assertJsonPath('data.vigencias.0.vigente_hasta', now()->subDay()->toDateString())
            ->assertJsonPath('data.vigencias.1.vigente_hasta', null)
            ->assertJsonPath('data.ultimo_cambio.por', 'Admin');

        $this->assertEquals(21.6, $cotizar(5)); // 20 + 8 %

        // Desactivar deja de cobrarlo.
        $this->como($admin)->patchJson("{$this->base}/admin/recargos/{$comb}", ['activo' => false])->assertOk()->assertJsonPath('data.activo', false);
        $this->como($admin)->patchJson("{$this->base}/admin/recargos/{$pesado}", ['condicion' => null])->assertOk()
            ->assertJsonPath('data.condicion_texto', 'Todos los envíos');
        $this->assertEquals(22, $cotizar(5));

        $this->como($admin)->getJson("{$this->base}/admin/recargos?activo=1")->assertOk()->assertJsonCount(1, 'data');
        $this->como($this->token('caja@sa-rec.test'))->getJson("{$this->base}/admin/recargos")->assertForbidden();
    }

    public function test_reglas_de_excepcion_y_sla_por_servicio(): void
    {
        $this->empresa('test-sa-reglas');
        $this->usuario('admin@sa-reg.test');
        $admin = $this->token('admin@sa-reg.test');

        $this->como($admin)->postJson("{$this->base}/admin/servicios", [
            'codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24, 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 2,
        ])->assertCreated();

        $regla = $this->como($admin)->postJson("{$this->base}/admin/reglas-excepcion", [
            'codigo' => 'sla80', 'tipo' => 'RIESGO_SLA', 'descripcion' => 'Alertar al 80 % del plazo', 'severidad' => 'MEDIA',
            'rol_notificar' => 'despachador', 'parametros' => ['umbral_pct' => 80],
        ])->assertCreated()->assertJsonPath('data.codigo', 'SLA80')->json('data.id');

        $this->como($admin)->postJson("{$this->base}/admin/reglas-excepcion", [
            'codigo' => 'X', 'tipo' => 'INVENTADO', 'descripcion' => 'x', 'severidad' => 'URGENTE', 'rol_notificar' => 'jefe',
            'parametros' => ['otra' => 1],
        ])->assertUnprocessable()->assertJsonValidationErrors(['tipo', 'severidad', 'rol_notificar', 'parametros']);

        $this->como($admin)->getJson("{$this->base}/admin/sla")->assertOk()
            ->assertJsonPath('data.umbral_riesgo_pct', 80)
            ->assertJsonPath('data.servicios.0.alertar_a_las_horas', 19.2); // 80 % de 24 h

        $this->como($admin)->patchJson("{$this->base}/admin/reglas-excepcion/{$regla}", ['activa' => false])->assertOk()->assertJsonPath('data.activa', false);
        $this->como($admin)->getJson("{$this->base}/admin/sla")->assertOk()->assertJsonPath('data.umbral_riesgo_pct', null);
        $this->como($admin)->getJson("{$this->base}/admin/reglas-excepcion")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonCount(8, 'tipos');
    }
}
