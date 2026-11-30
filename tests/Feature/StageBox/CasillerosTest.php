<?php

namespace Tests\Feature\StageBox;

use App\Models\Ciudad;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageCli\StageCliTestCase;

/** StageBOX · bloque 1: tarifas en USD y tipo de cambio, casilleros y prealertas desde StageCLI. */
class CasillerosTest extends StageCliTestCase
{
    public function test_tarifas_cambio_casilleros_y_prealertas(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-box-casilleros');
        $this->usuario('box@ubb.test', 'operador_box');
        $this->usuario('caja@ubb.test', 'cajero');
        [$cbb, $scz] = $this->tenant->run(fn () => [Ciudad::where('codigo', 'CBB')->value('id'), Ciudad::where('codigo', 'VVI')->value('id')]);
        tenancy()->end();
        $t = $this->token('box@ubb.test');
        $b = "{$this->base}/box";

        // Tarifas y cambio: el cotizador del Figma (0,8 kg, 30 × 25 × 10 cm → 1,5 kg → USD 45 → Bs 313,20).
        $aereo = $this->como($t)->postJson("{$b}/tarifas", ['nombre' => 'Miami estándar', 'modalidad' => 'AEREO', 'usd_kg' => 30, 'minimo_usd' => 15])
            ->assertCreated()->assertJsonPath('data.cobrable', 'MAYOR_REAL_VOL')->json('data.id');
        $maritimo = $this->como($t)->postJson("{$b}/tarifas", ['nombre' => 'Miami marítimo', 'modalidad' => 'MARITIMO', 'usd_kg' => 12, 'cobrable' => 'REAL', 'minimo_usd' => 40])
            ->assertCreated()->json('data.id');
        $paquete = ['peso_kg' => 0.8, 'largo_cm' => 30, 'ancho_cm' => 25, 'alto_cm' => 10, 'tarifa_id' => $aereo];
        $this->como($t)->postJson("{$b}/cotizar", $paquete)->assertOk()->assertJsonPath('data.importe_usd', 45)->assertJsonPath('data.importe_bs', null);
        $this->como($t)->postJson("{$b}/tipo-cambio", ['usd_bs' => 6.96])->assertCreated()->assertJsonPath('data.vigente', 6.96);
        $this->como($t)->postJson("{$b}/cotizar", $paquete)->assertOk()->assertJsonPath('data.peso_volumetrico_kg', 1.5)
            ->assertJsonPath('data.peso_cobrable_kg', 1.5)->assertJsonPath('data.importe_usd', 45)->assertJsonPath('data.importe_bs', 313.2);
        $this->como($t)->postJson("{$b}/cotizar", ['peso_kg' => 2.2, 'largo_cm' => 80, 'ancho_cm' => 60, 'alto_cm' => 50, 'tarifa_id' => $maritimo])
            ->assertJsonPath('data.peso_cobrable_kg', 2.5)->assertJsonPath('data.importe_usd', 40);
        $this->como($t)->getJson("{$b}/tipo-cambio")->assertOk()->assertJsonPath('data.historial.0.fecha', '2026-12-01');

        // Casillero abierto por el operador: cliente nuevo, código correlativo y la tarifa aérea por defecto.
        $c1 = $this->como($t)->postJson("{$b}/casilleros", ['cliente' => ['nombre' => 'Ximena Paz', 'documento' => '4455667', 'celular' => '70011122'], 'ciudad_id' => $cbb])
            ->assertCreated()->assertJsonPath('data.codigo', 'BOX0001')->assertJsonPath('data.tarifa.id', $aereo)
            ->assertJsonPath('data.direccion_de_compra.nombre', 'Ximena Paz BOX0001')->json('data');
        $this->como($t)->getJson("{$b}/casilleros?q=box0001")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cliente.nombre', 'Ximena Paz');

        // StageCLI: el cliente abre su casillero y carga sus prealertas.
        $tc = $this->registrarPersona();
        $cli = "{$this->base}/cli/casillero";
        $this->como($tc)->getJson($cli)->assertOk()->assertJsonPath('data', null);
        $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'Amazon', 'tracking' => '1Z999AA1', 'contenido' => 'x', 'valor_usd' => 1])
            ->assertNotFound()->assertJsonPath('codigo', 'SIN_CASILLERO');
        $this->como($tc)->postJson($cli, ['ciudad_id' => $scz])->assertCreated()->assertJsonPath('data.codigo', 'BOX0002')
            ->assertJsonPath('data.direccion_de_compra.nombre', 'Marco Quispe BOX0002')->assertJsonPath('data.direccion_de_compra.direccion', '8400 NW 25th St, Doral, FL 33122, USA');
        $this->como($tc)->postJson($cli, ['ciudad_id' => $scz])->assertUnprocessable()->assertJsonValidationErrors('cliente_id');
        $this->como($tc)->getJson($cli)->assertJsonPath('data.codigo', 'BOX0002')->assertJsonPath('data.tipo_cambio', 6.96);

        $p = $this->como($tc)->post("{$cli}/prealertas", ['tienda' => 'Amazon', 'tracking' => '1Z999AA10123456784', 'contenido' => 'Tablet Samsung Galaxy Tab A9',
            'valor_usd' => 179.99, 'categoria' => 'ELECTRONICOS', 'factura' => UploadedFile::fake()->create('factura.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.tiene_factura', true)->assertJsonPath('data.estado', 'PENDIENTE')->json('data.id');
        $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'eBay', 'tracking' => '1z999aa10123456784', 'contenido' => 'Otro', 'valor_usd' => 10])
            ->assertUnprocessable()->assertJsonPath('errors.tracking.0', 'Ya hay una prealerta con ese tracking.');
        $p2 = $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'Shein', 'tracking' => 'TBA325814701', 'contenido' => 'Ropa', 'valor_usd' => 35])->assertCreated()->json('data.id');
        $this->como($tc)->postJson("{$cli}/prealertas/{$p2}", ['valor_usd' => 42.5])->assertOk()->assertJsonPath('data.valor_usd', 42.5);
        $this->como($tc)->deleteJson("{$cli}/prealertas/{$p2}")->assertOk()->assertJsonPath('data.estado', 'ANULADA');
        $this->como($tc)->getJson("{$cli}/prealertas")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $p);

        // El operador ve el casillero con sus prealertas; suspendido, el cliente no puede prealertar.
        $c2 = $this->como($t)->getJson("{$b}/casilleros?q=BOX0002")->json('data.0');
        $this->como($t)->getJson("{$b}/casilleros/{$c2['id']}")->assertOk()->assertJsonPath('data.prealertas_pendientes', 1)->assertJsonCount(2, 'data.prealertas');
        $this->como($t)->patchJson("{$b}/casilleros/{$c2['id']}", ['estado' => 'SUSPENDIDO'])->assertOk()->assertJsonPath('data.estado', 'SUSPENDIDO');
        $this->como($tc)->postJson("{$cli}/prealertas", ['tienda' => 'Amazon', 'tracking' => 'NUEVO123456', 'contenido' => 'Libro', 'valor_usd' => 20])
            ->assertUnprocessable()->assertJsonValidationErrors('casillero');
        $this->assertNotEquals($c1['id'], $c2['id']);

        $this->como($this->token('caja@ubb.test'))->getJson("{$b}/casilleros")->assertForbidden()->assertJsonPath('permiso', 'box.casilleros');
    }
}
