<?php

namespace Tests\Feature\StageBox;

use App\Models\BoxPaquete;
use App\Models\BoxTarifa;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\PlantillaNotificacion;
use App\Models\Prealerta;
use App\Support\Box\Casilleros;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageBOX · bloque 3: embarques internacionales (documentos, avance de estados, eventos y avisos). */
class EmbarquesTest extends StageAdminTestCase
{
    public function test_embarque_documentos_y_recorrido_hasta_bolivia(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-box-embarques');
        $this->usuario('box@ubb.test', 'operador_box');
        $this->usuario('caja@ubb.test', 'cajero');
        $f = $this->tenant->run(function () {
            $ciudad = fn ($c) => Ciudad::where('codigo', $c)->first();
            $wh = Branch::create(['abreviatura' => 'MIA', 'name' => 'Warehouse Miami', 'city' => 'Miami', 'ciudad_id' => $ciudad('MIA')->id, 'address' => 'Doral, FL', 'tipo' => 'WAREHOUSE']);
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $ciudad('VVI')->id, 'address' => 'x', 'tipo' => 'OFICINA']);
            $cbb = Branch::create(['abreviatura' => 'CBB', 'name' => 'Cochabamba', 'city' => 'Cochabamba', 'ciudad_id' => $ciudad('CBB')->id, 'address' => 'y', 'tipo' => 'OFICINA']);
            BoxTarifa::create(['nombre' => 'Miami estándar', 'modalidad' => 'AEREO_CARGA', 'usd_kg' => 30, 'predeterminada' => true]);
            DB::table('tipo_cambio')->insert(['fecha' => '2026-12-01', 'compra' => 6.86, 'venta' => 6.96]);
            $c = fn ($nombre, $doc, $cel, $cod) => app(Casilleros::class)->abrir(Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => $nombre, 'nro_documento' => $doc,
                'celular' => $cel, 'canal_alta' => 'ADMIN']), $cod);
            [$c1, $c2] = [$c('Ximena Paz', '4455667', '70011122', $cbb->id), $c('Mario Pérez', '5566778', '70022233', $scz->id)];
            Prealerta::create(['casillero_id' => $c1->id, 'tienda' => 'Amazon', 'tracking' => 'TRK-0001', 'contenido' => 'Tablet', 'valor_usd' => 179.99, 'factura_url' => 'box/f.pdf']);
            Prealerta::create(['casillero_id' => $c2->id, 'tienda' => 'Nike', 'tracking' => 'TRK-0002', 'contenido' => 'Zapatillas', 'valor_usd' => 120]);
            Prealerta::create(['casillero_id' => $c2->id, 'tienda' => 'HomeDepot', 'tracking' => 'TRK-0003', 'contenido' => 'Aerosoles', 'valor_usd' => 30, 'categoria' => 'PELIGROSO']);
            PlantillaNotificacion::create(['evento' => 'BOX_EMBARQUE', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'box_embarque', 'idioma' => 'es',
                'cuerpo' => 'Hola {nombre}, tu paquete: {detalle}.', 'estado_meta' => 'APROBADA', 'activa' => true]);

            return ['wh' => $wh->id, 'scz' => $scz->id];
        });
        tenancy()->end();
        $t = $this->token('box@ubb.test');
        $b = "{$this->base}/box";
        $recibir = fn (array $d) => $this->como($t)->post("{$b}/recepcion", $d + ['sucursal_id' => $f['wh'], 'peso_kg' => 1,
            'foto_paquete' => UploadedFile::fake()->image('p.jpg'), 'foto_etiqueta' => UploadedFile::fake()->image('e.jpg')], ['Accept' => 'application/json'])->assertCreated()->json('data');
        [$p1, $p2, $sin, $pel] = [$recibir(['tracking' => 'TRK-0001']), $recibir(['tracking' => 'TRK-0002']), $recibir(['tracking' => 'SIN-DUENO-1']), $recibir(['tracking' => 'TRK-0003'])];

        // Armar el embarque leyendo los stickers.
        $this->como($t)->postJson("{$b}/embarques", ['sucursal_id' => $f['wh'], 'destino_id' => $f['wh'], 'modalidad' => 'EQUIPAJE'])->assertUnprocessable()
            ->assertJsonValidationErrors('destino_id');
        $e = $this->como($t)->postJson("{$b}/embarques", ['sucursal_id' => $f['wh'], 'destino_id' => $f['scz'], 'modalidad' => 'EQUIPAJE', 'agencia_despachante' => 'Agencia Despachante Oriente'])
            ->assertCreated()->assertJsonPath('data.codigo', 'TES-EMB-0001')->assertJsonPath('data.estado', 'ABIERTO')->json('data.id');
        $u = "{$b}/embarques/{$e}";
        $this->como($t)->postJson("{$u}/paquetes", ['codigo' => $sin['codigo']])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', "{$sin['codigo']} está sin identificar: asignalo a un casillero antes.");
        $this->como($t)->postJson("{$u}/paquetes", ['codigo' => $p1['codigo']])->assertOk();
        $this->como($t)->postJson("{$u}/paquetes", ['codigo' => strtolower($p2['codigo'])])->assertOk()->assertJsonPath('data.paquetes', 2);
        $this->como($t)->postJson("{$u}/paquetes", ['codigo' => $p1['codigo']])->assertUnprocessable();
        $this->como($t)->getJson($u)->assertOk()->assertJsonPath('data.documentos.1.detalle', '1 de 2')->assertJsonPath('data.documentos.0.estado', 'PENDIENTE')
            ->assertJsonPath('data.documentos.3.estado', 'GENERADO')->assertJsonPath('data.documentos_pendientes', 3)->assertJsonPath('data.siguiente', 'CERRADO')
            ->assertJsonPath('data.valor_usd', 299.99);
        $this->como($t)->post("{$b}/embarques/paquetes/{$p2['id']}/documentos", ['tipo' => 'FACTURA_COMPRA', 'archivo' => UploadedFile::fake()->create('f.pdf', 20, 'application/pdf')],
            ['Accept' => 'application/json'])->assertCreated();
        $this->como($t)->getJson($u)->assertJsonPath('data.documentos.1.detalle', '2 de 2')->assertJsonPath('data.documentos.1.estado', 'COMPLETO');

        // Cerrar (no entran más) y salir de Miami: exige el documento de transporte; evento DES y aviso a cada cliente.
        $this->como($t)->postJson("{$u}/avanzar")->assertOk()->assertJsonPath('data.estado', 'CERRADO');
        $this->como($t)->postJson("{$u}/avanzar")->assertUnprocessable()
            ->assertJsonPath('errors.estado.0', 'Falta el documento de transporte (guía aérea, BL o vuelo y pasajero) para que salga de Miami.');
        $this->como($t)->patchJson($u, ['documento_transporte' => 'EQ-778899', 'transportista' => 'BoA'])->assertOk()->assertJsonPath('data.documentos.0.estado', 'CARGADO');
        $this->como($t)->postJson("{$u}/avanzar")->assertOk()->assertJsonPath('data.estado', 'EN_TRANSITO')->assertJsonPath('data.recorrido.2.en', '2026-12-01T14:00:00Z');
        $this->como($t)->postJson("{$u}/paquetes", ['codigo' => $sin['codigo']])->assertUnprocessable()->assertJsonValidationErrors('embarque');
        $this->tenant->run(function () use ($p1) {
            $this->assertSame('DES', Guia::find($p1['guia_id'])->estado);
            $this->assertSame('EMBARCADO', BoxPaquete::find($p1['id'])->estado);
            $this->assertSame(['Hola Ximena Paz, tu paquete: Salió de Miami hacia Bolivia.', 'Hola Mario Pérez, tu paquete: Salió de Miami hacia Bolivia.'],
                DB::table('notificacion')->where('evento', 'BOX_EMBARQUE')->orderBy('id')->pluck('contenido')->all());
        });
        tenancy()->end();

        // En aduana → liberado (exige el DUI) → recibido en Bolivia.
        $this->como($t)->postJson("{$u}/avanzar")->assertOk()->assertJsonPath('data.estado', 'EN_ADUANA');
        $this->como($t)->postJson("{$u}/avanzar")->assertUnprocessable()->assertJsonPath('errors.estado.0', 'Falta la DUI de importación para liberarlo.');
        $this->como($t)->post("{$u}/documentos", ['tipo' => 'DUI', 'numero' => 'DUI-2026-0042', 'archivo' => UploadedFile::fake()->create('dui.pdf', 30, 'application/pdf')],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.documentos.2.estado', 'CARGADO')->assertJsonPath('data.dui_numero', 'DUI-2026-0042');
        $this->como($t)->postJson("{$u}/avanzar")->assertOk()->assertJsonPath('data.estado', 'LIBERADO');
        $this->como($t)->postJson("{$u}/avanzar")->assertOk()->assertJsonPath('data.estado', 'RECIBIDO')->assertJsonPath('data.siguiente', null);
        $this->como($t)->postJson("{$u}/avanzar")->assertUnprocessable();
        $this->tenant->run(function () use ($p1, $p2) {
            $this->assertSame(['ARR', 'ARR'], [Guia::find($p1['guia_id'])->estado, Guia::find($p2['guia_id'])->estado]);
            $this->assertSame(2, BoxPaquete::where('estado', 'EN_BOLIVIA')->count());
            $this->assertSame(8, DB::table('notificacion')->where('evento', 'BOX_EMBARQUE')->count());
        });
        tenancy()->end();

        $this->como($t)->get("{$u}/manifiesto")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($t)->getJson("{$b}/embarques?sucursal_id={$f['wh']}")->assertOk()->assertJsonCount(0, 'data');

        // Carga aérea con un paquete peligroso: aviso; anulado, el paquete queda libre.
        $e2 = $this->como($t)->postJson("{$b}/embarques", ['sucursal_id' => $f['wh'], 'destino_id' => $f['scz'], 'modalidad' => 'AEREO_CARGA'])->assertCreated()->json('data.id');
        $this->como($t)->postJson("{$b}/embarques/{$e2}/paquetes", ['codigo' => $pel['codigo']])->assertOk()
            ->assertJsonPath('data.avisos.0', "{$pel['codigo']}: Peligrosos no va en carga aérea.");
        $this->como($t)->postJson("{$b}/embarques/{$e2}/anular")->assertOk()->assertJsonPath('data.estado', 'ANULADO')->assertJsonPath('data.paquetes', 0);
        $this->como($t)->postJson("{$b}/embarques/{$e2}/avanzar")->assertUnprocessable()->assertJsonPath('errors.estado.0', 'El embarque está anulado.');
        $this->tenant->run(fn () => $this->assertNull(BoxPaquete::find($pel['id'])->embarque_id));
        tenancy()->end();
        $this->como($t)->getJson("{$b}/embarques?estado=RECIBIDO")->assertJsonCount(1, 'data')->assertJsonPath('data.0.peso_kg', 2);
        $this->como($this->token('caja@ubb.test'))->getJson("{$b}/embarques")->assertForbidden()->assertJsonPath('permiso', 'box.embarcar');
    }
}
