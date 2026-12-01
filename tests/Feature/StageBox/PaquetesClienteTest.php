<?php

namespace Tests\Feature\StageBox;

use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Ciudad;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageCli\StageCliTestCase;

/** StageCLI · CLI-19/21 los paquetes del casillero: pestañas, detalle con rastreo, calculadora y pago con QR. */
class PaquetesClienteTest extends StageCliTestCase
{
    public function test_paquetes_detalle_calculadora_y_pago_con_qr(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-box-cli-paquetes');
        $this->usuario('box@ubb.test', 'operador_box');
        $f = $this->tenant->run(function () {
            $ciudad = fn ($c) => Ciudad::where('codigo', $c)->value('id');
            $wh = Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => $ciudad('MIA'), 'address' => 'Doral', 'tipo' => 'WAREHOUSE']);
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $ciudad('VVI'), 'address' => 'x', 'tipo' => 'OFICINA']);
            BoxTarifa::create(['nombre' => 'Miami', 'modalidad' => 'AEREO_CARGA', 'usd_kg' => 30, 'predeterminada' => true]);
            DB::table('tipo_cambio')->insert(['fecha' => '2026-12-01', 'compra' => 6.86, 'venta' => 6.96]);

            return ['wh' => $wh->id, 'scz' => $scz->id];
        });
        tenancy()->end();

        // El cliente abre su casillero y le llegan dos compras al warehouse.
        $tc = $this->registrarPersona();
        $cli = "{$this->base}/cli/casillero";
        $casillero = $this->como($tc)->postJson($cli, ['sucursal_destino_id' => $f['scz']])->assertCreated()->json('data.codigo');
        $tb = $this->token('box@ubb.test');
        $recibir = fn ($tracking) => $this->como($tb)->post("{$this->base}/box/recepcion", ['sucursal_id' => $f['wh'], 'tracking' => $tracking, 'casillero' => $casillero,
            'tienda' => 'Amazon', 'contenido' => 'Tablet', 'peso_kg' => 2, 'foto_paquete' => UploadedFile::fake()->image('p.jpg'), 'foto_etiqueta' => UploadedFile::fake()->image('e.jpg')],
            ['Accept' => 'application/json'])->assertCreated()->json('data');
        [$p1, $p2] = [$recibir('TRK-CLI-1'), $recibir('TRK-CLI-2')];

        // Pestañas y tarjeta (importe en Bs con la venta de hoy).
        $this->como($tc)->getJson("{$cli}/paquetes?estado=EN_MIAMI")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.importe_usd', 60)->assertJsonPath('data.0.importe_bs_hoy', 417.6)->assertJsonPath('data.0.pagado', false)
            ->assertJsonPath('data.0.estado_publico', 'En Miami');
        $this->como($tc)->getJson("{$cli}/paquetes?estado=LISTO")->assertOk()->assertJsonCount(0, 'data');

        // CLI-21: detalle con el rastreo (tramo del casillero) y la foto de recepción.
        $this->como($tc)->getJson("{$cli}/paquetes/{$p1['id']}")->assertOk()->assertJsonPath('data.tracking', 'TRK-CLI-1')->assertJsonPath('data.peso_real_kg', 2)
            ->assertJsonPath('data.rastreo.0.eventos.0.estado', 'MIA')->assertJsonPath('data.rastreo.0.eventos.0.nombre', 'En Miami')->assertJsonPath('data.embarque', null);
        $this->como($tc)->get("{$cli}/paquetes/{$p1['id']}/foto")->assertOk();
        $this->como($tc)->postJson("{$cli}/cotizar", ['peso_kg' => 0.8, 'largo_cm' => 30, 'ancho_cm' => 25, 'alto_cm' => 10])->assertOk()->assertJsonPath('data.importe_usd', 45);

        // Pagar con QR: Bs con la venta del día, pago recibido y factura para descargar.
        $qr = $this->como($tc)->postJson("{$cli}/paquetes/{$p1['id']}/pagar")->assertCreated()->assertJsonPath('data.estado', 'ESPERANDO')
            ->assertJsonPath('data.monto', 417.6)->json('data.codigo');
        $this->como($tc)->postJson("{$this->base}/cli/pagos-qr/{$qr}/simular-pago")->assertOk()->assertJsonPath('data.estado', 'PAGADO');
        $this->como($tc)->getJson("{$cli}/paquetes/{$p1['id']}/qr")->assertOk()->assertJsonPath('data.estado', 'PAGADO');
        $det = $this->como($tc)->getJson("{$cli}/paquetes/{$p1['id']}")->assertJsonPath('data.pagado', true)->json('data');
        $this->assertNotNull($det['factura_id']);
        $this->como($tc)->postJson("{$cli}/paquetes/{$p1['id']}/pagar")->assertUnprocessable()->assertJsonValidationErrors('paquete');

        // Enviar a otra ciudad: sin convenios no hay courier; el operador también puede mostrar un QR para pagar.
        $this->como($tc)->getJson("{$cli}/interior")->assertOk()->assertJsonCount(0, 'data');
        $this->como($tc)->postJson("{$cli}/paquetes/{$p1['id']}/interior", ['empresa_id' => 'no-existe', 'ciudad_destino' => 'CBB', 'direccion' => 'x'])->assertUnprocessable();
        $this->como($tb)->postJson("{$this->base}/box/entregas/{$p2['id']}/qr")->assertCreated()->assertJsonPath('data.monto', 417.6);
        $this->como($tb)->getJson("{$this->base}/box/entregas/{$p2['id']}/qr")->assertOk()->assertJsonPath('data.estado', 'ESPERANDO');

        // Otro cliente no ve mis paquetes.
        $otro = $this->registrarPersona('7766554', '76655443');
        $this->como($otro)->getJson("{$cli}/paquetes/{$p1['id']}")->assertNotFound();
    }
}
