<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\ReglaExcepcion;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Illuminate\Support\Facades\DB;

/** StageADMIN · Puesta en marcha: checklist de configuración y valores por defecto. */
class PuestaEnMarchaTest extends StageAdminTestCase
{
    public function test_checklist_defaults_y_tarifas_de_seguro(): void
    {
        $this->empresa('test-sa-puesta-marcha');
        $this->usuario('admin@pm.test');
        $this->usuario('ope@pm.test', 'operador');
        $t = $this->token('admin@pm.test');
        $u = "{$this->base}/admin/puesta-en-marcha";
        $estado = fn ($r, $clave) => collect($r->json('data.items'))->firstWhere('clave', $clave);

        // Empresa recién creada: falta lo necesario para operar.
        $r = $this->como($t)->getJson($u)->assertOk()->assertJsonPath('data.resumen.puede_operar', false);
        $this->assertSame('FALTA', $estado($r, 'empresa')['estado']);
        $this->assertSame('FALTA', $estado($r, 'tarifas')['estado']);
        $this->assertSame(['PENDIENTE', true], [$estado($r, 'reglas_excepcion')['estado'], $estado($r, 'reglas_excepcion')['se_puede_aplicar']]);
        $this->assertSame('PUT /admin/plantillas/{evento}', $estado($r, 'plantillas')['configurar']);

        // Se configura lo del negocio.
        $this->como($t)->patchJson("{$this->base}/admin/empresa", ['datos' => ['razon_social' => 'Courier Demo SRL', 'nit' => '1020304050']])->assertOk();
        $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            DB::table('branches')->where('id', $scz->id)->update(['location' => DB::raw("ST_GeogFromText('POINT(-63.18 -17.78)')")]);
            DB::table('zona_reparto')->insert(['sucursal_id' => $scz->id, 'codigo' => 'Z1', 'nombre' => 'Centro', 'created_at' => now(), 'updated_at' => now(),
                'area' => DB::raw("ST_GeogFromText('MULTIPOLYGON(((-63.2 -17.8, -63.1 -17.8, -63.1 -17.7, -63.2 -17.7, -63.2 -17.8)))')")]);
            $s = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL']);
            $tf = Tarifario::create(['nombre' => 'General', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $tf->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'importe_base' => 20]);
        });
        tenancy()->end();
        $r = $this->como($t)->getJson($u)->assertOk()->assertJsonPath('data.resumen.puede_operar', true);
        foreach (['empresa', 'sucursales', 'zonas', 'servicios', 'tarifas', 'red'] as $clave) {
            $this->assertSame('OK', $estado($r, $clave)['estado'], $clave);
        }
        $this->assertSame(['PENDIENTE', true], [$estado($r, 'seguro')['estado'], $estado($r, 'seguro')['se_puede_aplicar']]);

        // Valores por defecto: reglas de excepción y tarifas de seguro base (una sola vez, sin pisar).
        $this->como($t)->postJson("{$u}/aplicar")->assertOk()->assertJsonPath('data.creados.reglas_excepcion', 9)->assertJsonPath('data.creados.seguro', 3);
        $r = $this->como($t)->postJson("{$u}/aplicar", ['items' => ['seguro']])->assertOk()->assertJsonPath('data.creados', ['seguro' => 0]);
        $this->assertSame('OK', $estado($r, 'reglas_excepcion')['estado']);
        $this->assertSame('OK', $estado($r, 'seguro')['estado']);
        $this->tenant->run(fn () => $this->assertSame(9, ReglaExcepcion::count()));
        tenancy()->end();
        $this->como($t)->postJson("{$u}/aplicar", ['items' => ['tarifas']])->assertUnprocessable();

        // Tarifas de seguro: ver y cambiar (una por categoría).
        $s = "{$this->base}/admin/tarifas-seguro";
        $this->como($t)->getJson($s)->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.categoria', 'ELECTRONICO')->assertJsonPath('data.0.tasa_pct', 1.5);
        $this->como($t)->putJson("{$s}/FRAGIL", ['tasa' => 0.03, 'prima_minima' => 15, 'aseguradora' => 'Seguros Illimani'])->assertOk()
            ->assertJsonPath('data.tasa_pct', 3)->assertJsonPath('data.aseguradora', 'Seguros Illimani');
        $this->como($t)->putJson("{$s}/OTRA", ['tasa' => 0.01])->assertNotFound();
        $this->tenant->run(fn () => $this->assertEquals(0.03, DB::table('tarifa_seguro')->where('categoria', 'FRAGIL')->value('tasa')));
        tenancy()->end();

        // Sin empresa.configurar (el operador) no se ve la puesta en marcha.
        $this->como($this->token('ope@pm.test'))->getJson($u)->assertForbidden();
    }
}
