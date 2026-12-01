<?php

namespace Tests\Feature\StageBox;

use App\Models\Branch;
use App\Models\Ciudad;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageCli\StageCliTestCase;

/** StageBOX · BOX-06 tarifas, tipo de cambio y casilleros; CLI-19/20 mi casillero y prealertas desde StageCLI. */
class CasillerosTest extends StageCliTestCase
{
    public function test_tarifas_cambio_casilleros_y_prealertas(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-box-casilleros');
        $this->usuario('box@ubb.test', 'operador_box');
        $this->usuario('caja@ubb.test', 'cajero');
        $f = $this->tenant->run(function () {
            $c = fn ($cod) => Ciudad::where('codigo', $cod)->value('id');
            $wh = Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => $c('MIA'), 'address' => 'Doral, FL', 'tipo' => 'WAREHOUSE']);
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Oficina Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $c('VVI'), 'address' => 'x', 'tipo' => 'OFICINA']);
            $cbb = Branch::create(['abreviatura' => 'CBB', 'name' => 'Oficina Cochabamba', 'city' => 'Cochabamba', 'ciudad_id' => $c('CBB'), 'address' => 'y', 'tipo' => 'OFICINA']);

            return ['wh' => $wh->id, 'scz' => $scz->id, 'cbb' => $cbb->id];
        });
        tenancy()->end();
        $t = $this->token('box@ubb.test');
        $b = "{$this->base}/box";

        // Tarifas: el ejemplo de la especificación (0,8 kg, 30 × 25 × 10 cm → cobrable 1,5 kg → USD 45 → Bs 313,20).
        $aereo = $this->como($t)->postJson("{$b}/tarifas", ['nombre' => 'Miami estándar', 'modalidad' => 'AEREO_CARGA', 'usd_kg' => 30, 'predeterminada' => true])
            ->assertCreated()->assertJsonPath('data.cobrable', 'MAYOR_REAL_VOL')->assertJsonPath('data.factor_volumetrico', 6000)->assertJsonPath('data.minimo_kg', 1)
            ->assertJsonPath('data.predeterminada', true)->assertJsonPath('data.vigente_desde', '2026-12-01')->json('data.id');
        $maritimo = $this->como($t)->postJson("{$b}/tarifas", ['nombre' => 'Miami marítimo', 'modalidad' => 'MARITIMO', 'usd_kg' => 12, 'cobrable' => 'REAL', 'minimo_kg' => 3])
            ->assertCreated()->json('data.id');
        $paquete = ['peso_kg' => 0.8, 'largo_cm' => 30, 'ancho_cm' => 25, 'alto_cm' => 10, 'tarifa_id' => $aereo];
        $this->como($t)->postJson("{$b}/cotizar", $paquete)->assertOk()->assertJsonPath('data.importe_usd', 45)->assertJsonPath('data.importe_bs', null);

        // Tipo de cambio: aviso si hoy no se cargó; se cobra con la venta.
        $this->como($t)->getJson("{$b}/tipo-cambio")->assertOk()->assertJsonPath('data.hoy_cargado', false);
        $this->como($t)->postJson("{$b}/tipo-cambio", ['compra' => 6.97, 'venta' => 6.96])->assertUnprocessable()->assertJsonValidationErrors('venta');
        $this->como($t)->postJson("{$b}/tipo-cambio", ['compra' => 6.86, 'venta' => 6.96])->assertCreated()->assertJsonPath('data.vigente', 6.96);
        $this->como($t)->getJson("{$b}/tipo-cambio")->assertJsonPath('data.hoy_cargado', true)->assertJsonPath('data.historial.0.compra', 6.86);
        $this->como($t)->postJson("{$b}/cotizar", $paquete)->assertOk()->assertJsonPath('data.peso_volumetrico_kg', 1.25)
            ->assertJsonPath('data.peso_cobrable_kg', 1.5)->assertJsonPath('data.importe_usd', 45)->assertJsonPath('data.importe_bs', 313.2);
        // Mínimo en kg: 2,2 kg reales con mínimo 3 kg → 3 kg × USD 12.
        $this->como($t)->postJson("{$b}/cotizar", ['peso_kg' => 2.2, 'tarifa_id' => $maritimo])->assertJsonPath('data.peso_cobrable_kg', 3)->assertJsonPath('data.importe_usd', 36);

        // Casillero abierto por el operador: cliente nuevo, BOX1000, warehouse y tarifa predeterminada.
        $this->como($t)->postJson("{$b}/casilleros", ['cliente' => ['nombre' => 'Ximena Paz', 'documento' => '4455667', 'celular' => '70011122'], 'sucursal_destino_id' => $f['wh']])
            ->assertUnprocessable()->assertJsonValidationErrors('sucursal_destino_id');
        $this->como($t)->postJson("{$b}/casilleros", ['cliente' => ['nombre' => 'Ximena Paz', 'documento' => '4455667', 'celular' => '70011122'], 'sucursal_destino_id' => $f['cbb']])
            ->assertCreated()->assertJsonPath('data.codigo', 'BOX1000')->assertJsonPath('data.tarifa.id', $aereo)->assertJsonPath('data.warehouse.id', $f['wh'])
            ->assertJsonPath('data.sucursal_destino.ciudad', 'Cochabamba')->assertJsonPath('data.direccion_de_compra.nombre', 'Ximena Paz BOX1000');
        $this->como($t)->getJson("{$b}/casilleros?q=box1000")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cliente.nombre', 'Ximena Paz');

        // StageCLI: el cliente abre su casillero y carga sus prealertas.
        $tc = $this->registrarPersona();
        $cli = "{$this->base}/cli/casillero";
        $this->como($tc)->getJson($cli)->assertOk()->assertJsonPath('data', null);
        $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'Amazon', 'tracking' => '1Z999AA1', 'contenido' => 'x', 'valor_usd' => 1])
            ->assertNotFound()->assertJsonPath('codigo', 'SIN_CASILLERO');
        $this->como($tc)->postJson($cli, ['sucursal_destino_id' => $f['scz']])->assertCreated()->assertJsonPath('data.codigo', 'BOX1001')
            ->assertJsonPath('data.direccion_de_compra.nombre', 'Marco Quispe BOX1001')->assertJsonPath('data.direccion_de_compra.direccion', '8400 NW 25th St, Doral, FL 33122, USA');
        $this->como($tc)->postJson($cli, ['sucursal_destino_id' => $f['scz']])->assertUnprocessable()->assertJsonValidationErrors('cliente_id');
        $this->como($tc)->getJson($cli)->assertJsonPath('data.codigo', 'BOX1001')->assertJsonPath('data.tipo_cambio', 6.96);

        $p = $this->como($tc)->post("{$cli}/prealertas", ['tienda' => 'Amazon', 'transportista_ext' => 'UPS', 'tracking' => '1Z999AA10123456784', 'contenido' => 'Tablet Samsung Galaxy Tab A9',
            'valor_usd' => 179.99, 'categoria' => 'ELECTRONICO', 'factura' => UploadedFile::fake()->create('factura.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.tiene_factura', true)->assertJsonPath('data.transportista_ext', 'UPS')->assertJsonPath('data.estado', 'PENDIENTE')->json('data.id');
        $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'eBay', 'tracking' => 'TRK-1', 'contenido' => 'x', 'valor_usd' => 1, 'categoria' => 'ANIMAL_VIVO'])
            ->assertUnprocessable()->assertJsonValidationErrors('categoria');
        $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'eBay', 'tracking' => '1z999aa10123456784', 'contenido' => 'Otro', 'valor_usd' => 10])
            ->assertUnprocessable()->assertJsonPath('errors.tracking.0', 'Ya hay una prealerta con ese tracking.');
        $p2 = $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'Shein', 'tracking' => 'TBA325814701', 'contenido' => 'Ropa', 'valor_usd' => 35])->assertCreated()
            ->assertJsonPath('data.categoria', 'NORMAL')->json('data.id');
        $this->como($tc)->postJson("{$cli}/prealertas/{$p2}", ['valor_usd' => 42.5])->assertOk()->assertJsonPath('data.valor_usd', 42.5);
        $this->como($tc)->deleteJson("{$cli}/prealertas/{$p2}")->assertOk()->assertJsonPath('data.estado', 'CANCELADA');
        $this->como($tc)->getJson("{$cli}/prealertas")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $p);

        // El operador ve el casillero con sus prealertas; suspendido, el cliente no puede prealertar.
        $c2 = $this->como($t)->getJson("{$b}/casilleros?q=BOX1001")->json('data.0');
        $this->como($t)->getJson("{$b}/casilleros/{$c2['id']}")->assertOk()->assertJsonPath('data.prealertas_pendientes', 1)->assertJsonCount(2, 'data.prealertas');
        $this->como($t)->patchJson("{$b}/casilleros/{$c2['id']}", ['estado' => 'SUSPENDIDO'])->assertOk()->assertJsonPath('data.estado', 'SUSPENDIDO');
        $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'Amazon', 'tracking' => 'NUEVO123456', 'contenido' => 'Libro', 'valor_usd' => 20])
            ->assertUnprocessable()->assertJsonValidationErrors('casillero');

        $this->como($this->token('caja@ubb.test'))->getJson("{$b}/casilleros")->assertForbidden()->assertJsonPath('permiso', 'box.casilleros');
    }
}
