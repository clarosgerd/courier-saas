<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Ciudad;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Support\Publico\CotizacionPublicaResolver;

/** StageADMIN · ADM-07 Servicios y ADM-08 Tarifarios por API. */
class ServiciosTarifariosApiTest extends StageAdminTestCase
{
    public function test_servicios_crear_editar_filtrar_y_solo_admin(): void
    {
        $this->empresa('test-sa-servicios');
        $this->usuario('admin@sa-srv.test');
        $this->usuario('ope@sa-srv.test', 'operador');
        $admin = $this->token('admin@sa-srv.test');

        $this->como($admin)->getJson("{$this->base}/admin/catalogos")->assertOk()
            ->assertJsonPath('data.ambitos', ['LOCAL', 'NACIONAL', 'AEREO'])
            ->assertJsonPath('data.ciudades', fn ($c) => count($c) > 0);

        $creado = $this->como($admin)->postJson("{$this->base}/admin/servicios", [
            'codigo' => 'exp-24', 'nombre' => 'Express 24h', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24,
            'factor_volumetrico' => 6000, 'max_dias_reprogramar' => 3,
        ])->assertCreated()
            ->assertJsonPath('data.codigo', 'EXP-24')
            ->assertJsonPath('data.admite_seguro', true) // default de la tabla
            ->assertJsonPath('data.factor_volumetrico', 6000)
            ->assertJsonPath('data.ultimo_cambio.por', 'Admin')
            ->assertJsonPath('data.requiere_habilitacion', false) // la app lo edita: tiene que volver
            ->assertJsonPath('data.habilitacion', 'MANUAL')
            ->json('data');

        $this->como($admin)->postJson("{$this->base}/admin/servicios", [
            'codigo' => 'EXP 24!', 'nombre' => '', 'ambito' => 'LUNAR', 'factor_volumetrico' => 0, 'max_dias_reprogramar' => 3,
        ])->assertUnprocessable()->assertJsonValidationErrors(['codigo', 'nombre', 'ambito', 'factor_volumetrico']);

        $this->como($admin)->postJson("{$this->base}/admin/servicios", [
            'codigo' => 'EXP-24', 'nombre' => 'Repetido', 'ambito' => 'LOCAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors('codigo');

        // Parcial: solo cambia lo enviado; el mismo código no choca consigo mismo.
        $this->como($admin)->patchJson("{$this->base}/admin/servicios/{$creado['id']}", ['codigo' => 'EXP-24', 'activo' => false])
            ->assertOk()->assertJsonPath('data.activo', false)->assertJsonPath('data.nombre', 'Express 24h');

        $this->como($admin)->getJson("{$this->base}/admin/servicios?activo=0&q=express")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $creado['id']);

        $this->como($admin)->patchJson("{$this->base}/admin/servicios/{$creado['id']}", ['requiere_habilitacion' => true, 'habilitacion' => 'AUTOMATICA'])
            ->assertOk()->assertJsonPath('data.requiere_habilitacion', true)->assertJsonPath('data.habilitacion', 'AUTOMATICA');

        $this->como($this->token('ope@sa-srv.test'))->getJson("{$this->base}/admin/servicios")->assertForbidden();

        // Quien solo edita tarifas necesita los catálogos (ciudades de la matriz), no la configuración de la empresa.
        $this->como($admin)->postJson("{$this->base}/admin/roles", ['codigo' => 'tarifista', 'nombre' => 'Tarifas', 'permisos' => ['tarifa.editar']])->assertCreated();
        $this->usuario('tar@sa-srv.test', 'tarifista');
        $tarifas = $this->token('tar@sa-srv.test');
        $this->como($tarifas)->getJson("{$this->base}/admin/catalogos")->assertOk();
        $this->como($tarifas)->getJson("{$this->base}/admin/servicios")->assertOk();
        $this->como($tarifas)->getJson("{$this->base}/admin/sucursales")->assertForbidden();
    }

    public function test_tarifario_matriz_rutas_copiar_y_simular_y_distancia_por_tramos(): void
    {
        $this->empresa('test-sa-tarifarios');
        $this->usuario('admin@sa-tar.test');
        [$scz, $lpb] = $this->tenant->run(fn () => [Ciudad::where('codigo', 'VVI')->value('id'), Ciudad::where('codigo', 'LPB')->value('id')]);
        tenancy()->end();
        $admin = $this->token('admin@sa-tar.test');

        $servicio = $this->como($admin)->postJson("{$this->base}/admin/servicios", [
            'codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5,
        ])->assertCreated()->json('data.id');

        $tarifario = $this->como($admin)->postJson("{$this->base}/admin/tarifarios", [
            'nombre' => 'General 2026', 'servicio_id' => $servicio, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.vigente', true)->assertJsonPath('data.rutas', [])->json('data.id');
        $t = "{$this->base}/admin/tarifarios/{$tarifario}";

        // Rangos superpuestos → 422; válidos → se guardan ordenados y avisan el hueco que queda.
        $this->como($admin)->putJson("{$t}/rutas/{$scz}/{$lpb}", ['filas' => [
            ['desde' => 0, 'hasta' => 5, 'base' => 30, 'adicional' => 0],
            ['desde' => 3, 'hasta' => null, 'base' => 30, 'adicional' => 4],
        ]])->assertUnprocessable()->assertJsonValidationErrors('filas');

        $this->como($admin)->putJson("{$t}/rutas/{$scz}/{$lpb}", ['filas' => [
            ['desde' => 5, 'hasta' => 20, 'base' => 30, 'adicional' => 4],
            ['desde' => 0, 'hasta' => 5, 'base' => 25, 'adicional' => 0],
        ]])->assertOk()
            ->assertJsonPath('data.filas.0.base', 25)
            ->assertJsonPath('data.huecos', ['Más de 20 kg no tiene precio.']);

        $this->como($admin)->postJson("{$t}/rutas/{$scz}/{$lpb}/copiar", ['alcance' => 'inversa'])->assertOk()
            ->assertJsonPath('data.rutas_actualizadas', 1)
            ->assertJsonCount(2, 'data.tarifario.rutas');
        $this->como($admin)->getJson("{$t}/rutas/{$lpb}/{$scz}")->assertOk()->assertJsonCount(2, 'data.filas');

        // 7 kg en el rango 5–20: base 30 + 2 kg adicionales × 4 = 38 (mismo cálculo que el cotizador).
        $this->como($admin)->postJson("{$t}/simular", ['origen_id' => $scz, 'destino_id' => $lpb, 'peso' => 7])->assertOk()
            ->assertJsonPath('data.flete', 38)->assertJsonPath('data.sin_precio', false);

        // Con precios no se cambia el método; tramos de km no aplican a una matriz.
        $this->como($admin)->patchJson($t, ['metodo' => 'DISTANCIA'])->assertUnprocessable()->assertJsonValidationErrors('metodo');
        $this->como($admin)->putJson("{$t}/tramos", ['filas' => [['desde' => 0, 'hasta' => null, 'base' => 1, 'por_km' => 1, 'por_kg' => 0, 'peso_minimo' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('metodo');

        $this->como($admin)->deleteJson("{$t}/rutas/{$lpb}/{$scz}")->assertOk()->assertJsonPath('data.filas', []);
        $this->assertSame(2, $this->tenant->run(fn () => TarifaRango::where('tarifario_id', $tarifario)->count()));
        tenancy()->end();

        $this->como($admin)->getJson($t)->assertOk()
            ->assertJsonPath('data.ultimo_cambio.por', 'Admin')
            ->assertJsonPath('data.ultimo_cambio.descripcion', fn ($d) => str_contains($d, 'eliminados'));

        // Copiar "a todas las vacías" no pisa las rutas que ya tienen precio.
        $this->como($admin)->putJson("{$t}/rutas/{$lpb}/{$scz}", ['filas' => [['desde' => 0, 'hasta' => null, 'base' => 40, 'adicional' => 9]]])->assertOk();
        $this->como($admin)->postJson("{$t}/rutas/{$scz}/{$lpb}/copiar", ['alcance' => 'vacias'])->assertOk();
        [$total, $ciudades, $adicionalInversa, $cotizacion, $creadoPor] = $this->tenant->run(fn () => [
            TarifaRango::where('tarifario_id', $tarifario)->count(),
            Ciudad::where('activo', true)->count(),
            (float) TarifaRango::where('tarifario_id', $tarifario)->where('ciudad_origen_id', $lpb)->where('ciudad_destino_id', $scz)->value('importe_kg_adicional'),
            // Lo cargado por la API es lo que cotiza el sitio público (Santa Cruz → Cochabamba quedó con la copia).
            (new CotizacionPublicaResolver)->cotizar(['origin_city' => 'Santa Cruz', 'destination_city' => 'Cochabamba', 'servicio_id' => $servicio, 'weight_kg' => 7]),
            Tarifario::find($tarifario)->created_by,
        ]);
        tenancy()->end();
        $this->assertSame(($ciudades * $ciudades - 1) * 2 + 1, $total);
        $this->assertSame(9.0, $adicionalInversa);
        $this->assertSame(38.0, $cotizacion['price']);
        $this->assertNotNull($creadoPor);

        // DISTANCIA: tramos de km y simulación por km.
        $porKm = $this->como($admin)->postJson("{$this->base}/admin/tarifarios", [
            'nombre' => 'Urbano por km', 'servicio_id' => $servicio, 'metodo' => 'DISTANCIA',
            'vigente_desde' => now()->addMonth()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.vigente', false)->json('data.id');

        $this->como($admin)->putJson("{$this->base}/admin/tarifarios/{$porKm}/tramos", ['filas' => [
            ['desde' => 0, 'hasta' => 10, 'base' => 10, 'por_km' => 1, 'por_kg' => 0, 'peso_minimo' => 1],
            ['desde' => 10, 'hasta' => null, 'base' => 15, 'por_km' => 0.5, 'por_kg' => 0, 'peso_minimo' => 1],
        ]])->assertOk()->assertJsonCount(2, 'data.tramos')->assertJsonPath('data.huecos', []);

        // 4 km en el tramo 0–10: base 10 + 4 km × 1 = 14.
        $this->como($admin)->postJson("{$this->base}/admin/tarifarios/{$porKm}/simular", ['km' => 4, 'peso' => 1])->assertOk()
            ->assertJsonPath('data.flete', 14)->assertJsonPath('data.sin_precio', false);

        $this->como($admin)->getJson("{$this->base}/admin/tarifarios?vigente=0")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.metodo', 'DISTANCIA');
    }
}
