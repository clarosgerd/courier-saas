<?php

namespace Tests\Feature\StageBox;

use App\Models\BoxPaquete;
use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\PlantillaNotificacion;
use App\Support\Box\Casilleros;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageBOX · BOX-04 llegada a Bolivia (teórica o física con faltantes), cobro con el cambio del día y entrega. */
class LlegadaEntregaTest extends StageAdminTestCase
{
    public function test_llegada_cobro_en_bs_o_usd_y_entrega(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-box-llegada');
        $this->usuario('box@ubb.test', 'operador_box');
        $this->usuario('caja@ubb.test', 'cajero');
        $f = $this->tenant->run(function () {
            $ciudad = fn ($c) => Ciudad::where('codigo', $c)->value('id');
            $wh = Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => $ciudad('MIA'), 'address' => 'Doral, FL', 'tipo' => 'WAREHOUSE']);
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $ciudad('VVI'), 'address' => 'x', 'tipo' => 'OFICINA']);
            $cbb = Branch::create(['abreviatura' => 'CBB', 'name' => 'Cochabamba', 'city' => 'Cochabamba', 'ciudad_id' => $ciudad('CBB'), 'address' => 'y', 'tipo' => 'OFICINA']);
            BoxTarifa::create(['nombre' => 'Miami estándar', 'modalidad' => 'AEREO_CARGA', 'usd_kg' => 30, 'predeterminada' => true]);
            DB::table('tipo_cambio')->insert(['fecha' => '2026-12-01', 'compra' => 6.86, 'venta' => 6.96]);
            $c = fn ($nombre, $doc, $cel, $suc) => app(Casilleros::class)->abrir(Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => $nombre, 'nro_documento' => $doc,
                'celular' => $cel, 'canal_alta' => 'ADMIN']), $suc)->codigo;
            PlantillaNotificacion::create(['evento' => 'BOX_LISTO', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'box_listo', 'idioma' => 'es',
                'cuerpo' => 'Hola {nombre}, tu paquete está listo: {detalle}.', 'estado_meta' => 'APROBADA', 'activa' => true]);

            return ['wh' => $wh->id, 'scz' => $scz->id, 'c1' => $c('Ximena Paz', '4455667', '70011122', $scz->id), 'c2' => $c('Mario Pérez', '5566778', '70022233', $scz->id),
                'c3' => $c('Ana Rojas', '6677889', '70033344', $cbb->id)];
        });
        tenancy()->end();
        $t = $this->token('box@ubb.test');
        $b = "{$this->base}/box";
        $recibir = fn ($casillero, $tracking) => $this->como($t)->post("{$b}/recepcion", ['sucursal_id' => $f['wh'], 'tracking' => $tracking, 'casillero' => $casillero,
            'peso_kg' => 1.5, 'foto_paquete' => UploadedFile::fake()->image('p.jpg'), 'foto_etiqueta' => UploadedFile::fake()->image('e.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->json('data');
        [$p1, $p2, $p3, $p4] = [$recibir($f['c1'], 'TRK-1'), $recibir($f['c2'], 'TRK-2'), $recibir($f['c3'], 'TRK-3'), $recibir($f['c2'], 'TRK-4')];

        // Embarque hasta liberado de aduana.
        $e = $this->como($t)->postJson("{$b}/embarques", ['sucursal_id' => $f['wh'], 'destino_id' => $f['scz'], 'modalidad' => 'AEREO_CARGA', 'documento_transporte' => '930-1234567'])
            ->assertCreated()->json('data.id');
        foreach ([$p1, $p2, $p3, $p4] as $p) {
            $this->como($t)->postJson("{$b}/embarques/{$e}/paquetes", ['codigo' => $p['codigo']])->assertOk();
        }
        $this->como($t)->patchJson("{$b}/embarques/{$e}", ['dui_numero' => 'DUI-77'])->assertOk();
        foreach (['CERRADO', 'EN_TRANSITO', 'EN_ADUANA', 'LIBERADO'] as $estado) {
            $this->como($t)->postJson("{$b}/embarques/{$e}/avanzar")->assertOk()->assertJsonPath('data.estado', $estado);
        }

        // Llegada física: los de Santa Cruz quedan listos (con aviso y monto); el de Cochabamba sigue en camino; falta uno.
        $l = "{$b}/llegadas/{$e}";
        $this->como($t)->getJson("{$b}/llegadas?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.recepcion.esperados', 4);
        $this->como($t)->postJson("{$l}/lecturas", ['codigo' => $p1['codigo']])->assertOk()->assertJsonPath('data.resultado', 'OK')->assertJsonPath('data.estado', 'LISTO');
        $this->como($t)->postJson("{$l}/lecturas", ['codigo' => $p1['codigo']])->assertOk()->assertJsonPath('data.resultado', 'DUPLICADA');
        $this->como($t)->postJson("{$l}/lecturas", ['codigo' => $p3['codigo']])->assertOk()->assertJsonPath('data.estado', 'EN_CAMINO');
        $this->como($t)->postJson("{$l}/lecturas", ['codigo' => $p4['codigo']])->assertOk()->assertJsonPath('data.totales.faltan', 1);
        $this->como($t)->getJson($l)->assertOk()->assertJsonPath('data.estado', 'RECIBIDO')->assertJsonPath('data.paquetes_recepcion.2.se_queda', false);
        $this->como($t)->postJson("{$l}/cerrar")->assertOk()->assertJsonPath('data.faltantes', [$p2['codigo']]);
        $this->como($t)->postJson("{$l}/lecturas", ['codigo' => $p2['codigo']])->assertUnprocessable()->assertJsonValidationErrors('embarque');
        $this->tenant->run(function () use ($p1, $p2) {
            $this->assertSame('ALD', Guia::find($p1['guia_id'])->estado);
            $this->assertSame('Hola Ximena Paz, tu paquete está listo: USD 45,00 · Bs 313,20 en Santa Cruz.', DB::table('notificacion')->where('evento', 'BOX_LISTO')->value('contenido'));
            $this->assertDatabaseHas('excepcion', ['guia_id' => $p2['guia_id'], 'tipo' => 'FALTANTE_MANIFIESTO']);
        });
        tenancy()->end();

        // Entregas: los listos; búsqueda por casillero o tracking.
        $en = "{$b}/entregas";
        $this->como($t)->getJson("{$en}?sucursal_id={$f['scz']}")->assertOk()->assertJsonCount(2, 'data');
        $this->como($t)->getJson("{$en}?sucursal_id={$f['scz']}&q=".strtolower($f['c1']))->assertJsonCount(1, 'data')->assertJsonPath('data.0.codigo', $p1['codigo']);
        $this->como($t)->getJson("{$en}?sucursal_id={$f['scz']}&q=TRK-4")->assertJsonCount(1, 'data');
        $this->como($t)->get("{$en}/{$p1['id']}/fotos/paquete")->assertOk();

        // Al día siguiente el cambio sube: se cobra con la venta del día (USD 45 × 7,00 = Bs 315), pagando en dólares.
        $this->travelTo(Carbon::parse('2026-12-02 14:00:00'));
        $this->tenant->run(fn () => DB::table('tipo_cambio')->insert(['fecha' => '2026-12-02', 'compra' => 6.90, 'venta' => 7.00]));
        tenancy()->end();
        $t = $this->token('box@ubb.test');
        $this->como($t)->getJson("{$en}/{$p1['id']}")->assertOk()->assertJsonPath('data.importe_bs_hoy', 315)->assertJsonPath('data.tipo_cambio_hoy', 7);
        $entrega = ['receptor_nombre' => 'Ximena Paz', 'receptor_doc' => '4455667', 'cobro' => ['medio' => 'EFECTIVO', 'moneda' => 'USD', 'recibido' => 50]];
        $this->como($t)->post("{$en}/{$p1['id']}", $entrega, ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('firma');
        $this->como($t)->post("{$en}/{$p1['id']}", $entrega + ['firma' => UploadedFile::fake()->image('firma.png')], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.estado', 'ENTREGADO')->assertJsonPath('data.pagos.0.importe', 315)->assertJsonPath('data.cambio', 35);
        $this->como($t)->post("{$en}/{$p1['id']}", $entrega + ['firma' => UploadedFile::fake()->image('firma.png')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->tenant->run(function () use ($p1) {
            $this->assertSame('ENT', Guia::find($p1['guia_id'])->estado);
            $this->assertStringContainsString('USD 50.00', (string) DB::table('pago')->where('guia_id', $p1['guia_id'])->value('referencia_externa'));
        });
        tenancy()->end();

        // A domicilio en la misma ciudad: pasa a reparto con el importe del día.
        $this->como($t)->postJson("{$en}/{$p4['id']}/domicilio", ['direccion' => 'Av. Busch 123', 'lat' => -17.78, 'lng' => -63.18])->assertOk()->assertJsonPath('data.estado', 'EN_REPARTO');
        $this->tenant->run(function () use ($p4) {
            $g = Guia::find($p4['guia_id']);
            $this->assertSame([null, 315.0, 'Av. Busch 123'], [$g->sucursal_retiro_id, (float) $g->importe_total, $g->destinatario['direccion']]);
            $this->assertSame('EN_REPARTO', BoxPaquete::find($p4['id'])->estado);
        });
        tenancy()->end();

        $this->como($this->token('caja@ubb.test'))->getJson("{$b}/llegadas?sucursal_id={$f['scz']}")->assertForbidden()->assertJsonPath('permiso', 'box.entregar');
    }
}
