<?php

namespace Tests\Feature\StageAir;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\PlantillaNotificacion;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\Vuelo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageAIR · AIR-07 Llegada (arribo, recepción, faltantes, WhatsApp) y entrega con almacenaje. */
class LlegadaEntregaTest extends StageAdminTestCase
{
    public function test_llegada_recepcion_y_entrega_con_almacenaje(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $this->empresa('test-air-llegada');
        $this->usuario('agente@air.test', 'agente_aereo');
        $this->usuario('caja@air.test', 'cajero');
        $f = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $a = fn ($c, $abr, $nombre) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $c->nombre, 'ciudad_id' => $c->id, 'address' => 'Aeropuerto', 'tipo' => 'AEROPUERTO']);
            [$viru, $alto] = [$a($vvi, 'VVI', 'Aeropuerto Viru Viru'), $a($lpb, 'LPB', 'Aeropuerto El Alto')];
            $s = Servicio::create(['codigo' => 'AER', 'nombre' => 'Aéreo', 'ambito' => 'AEREO']);
            $t = Tarifario::create(['nombre' => 'Aéreo', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'importe_base' => 100]);
            $vuelo = Vuelo::create(['numero_vuelo' => 'BX401', 'fecha' => '2026-12-01', 'origen_id' => $viru->id, 'destino_id' => $alto->id,
                'salida_prog' => '2026-12-02 00:00:00', 'llegada_prog' => '2026-12-02 01:05:00', 'capacidad_kg' => 1000, 'cierre_carga' => '2026-12-01 22:00:00']);
            $conocido = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Laboratorio Andino', 'nit' => '102030', 'canal_alta' => 'ADMIN',
                'expedidor_conocido' => true, 'expedidor_conocido_vence' => '2027-06-30']);
            PlantillaNotificacion::create(['evento' => 'LLEGADA_AEROPUERTO', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'llegada_aeropuerto', 'idioma' => 'es',
                'cuerpo' => 'Hola {nombre}, tu carga {guia} llegó al aeropuerto.', 'estado_meta' => 'APROBADA', 'activa' => true]);

            return ['viru' => $viru->id, 'alto' => $alto->id, 'servicio' => $s->id, 'vuelo' => $vuelo->id, 'conocido' => $conocido->id];
        });
        tenancy()->end();
        $t = $this->token('agente@air.test');
        $a = "{$this->base}/air";
        $v = $f['vuelo'];

        // Origen: dos AWB al mismo consignatario, la primera en un ULD; cierre y despegue.
        $awb = fn (array $extra) => $this->como($t)->postJson("{$a}/aceptaciones", $extra + ['sucursal_id' => $f['viru'], 'destino_id' => $f['alto'], 'servicio_id' => $f['servicio'],
            'cliente_id' => $f['conocido'], 'consignatario' => ['nombre' => 'Beto Flores', 'documento' => '7788990', 'celular' => '71122334'],
            'tipo_carga' => 'PAQ', 'naturaleza' => 'Cajas'])->assertCreated()->json('data');
        $g1 = $awb(['modalidad_pago' => 'COLLECT', 'piezas' => [['peso_kg' => 20], ['peso_kg' => 30]]]);
        $g2 = $awb(['modalidad_pago' => 'PREPAGO', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 100], 'piezas' => [['peso_kg' => 10]]]);
        $this->como($t)->postJson("{$a}/vuelos/{$v}/planificacion/asignar", ['guia_ids' => [$g1['id'], $g2['id']], 'confirmar' => true])->assertOk();
        $piezas = $this->tenant->run(fn () => Pieza::orderBy('nro_pieza')->get()->groupBy('guia_id')->map(fn ($ps) => $ps->pluck('codigo')->all())->all());
        tenancy()->end();
        $u = $this->como($t)->postJson("{$a}/vuelos/{$v}/uld", ['codigo' => 'AKE10001BX', 'uld_tipo' => 'CONTENEDOR', 'tara_kg' => 80, 'peso_max_kg' => 1500])->json('data.id');
        foreach ($piezas[$g1['id']] as $c) {
            $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => $c])->assertOk();
        }
        $this->como($t)->postJson("{$a}/uld/{$u}/cerrar", ['precinto' => 'P-1'])->assertOk();
        $this->como($t)->postJson("{$a}/vuelos/{$v}/cerrar")->assertOk();
        $this->como($t)->postJson("{$a}/vuelos/{$v}/despegue")->assertOk();

        // Llegadas: el vuelo en el aire; sin arribo no se recibe.
        $this->como($t)->getJson("{$a}/llegadas?sucursal_id={$f['alto']}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.estado', 'DESPEGADO')->assertJsonPath('data.0.recepcion.esperadas', 3);
        $r = "{$a}/vuelos/{$v}/recepcion";
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => 'AKE10001BX'])->assertUnprocessable()->assertJsonPath('errors.vuelo.0', 'Primero marcá el arribo del vuelo.');
        $this->como($t)->postJson("{$a}/vuelos/{$v}/arribo", ['llegada_real' => '2026-12-01 21:05'])->assertOk()
            ->assertJsonPath('data.vuelo.estado', 'ARRIBADO')->assertJsonPath('data.vuelo.llegada_real', '2026-12-02T01:05:00Z')->assertJsonPath('data.totales.faltan', 3);

        // Leer el ULD recibe sus 2 piezas: la AWB 1 queda completa y sale el WhatsApp.
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => 'ake10001bx'])->assertOk()->assertJsonPath('data.awb_completas', [$g1['awb']])
            ->assertJsonPath('data.totales.recibidas', 2);
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $piezas[$g1['id']][0]])->assertOk()->assertJsonPath('data.resultado', 'DUPLICADA');
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => 'NO-EXISTE'])->assertUnprocessable();
        $this->tenant->run(fn () => $this->assertSame(1, DB::table('notificacion')->where('evento', 'LLEGADA_AEROPUERTO')->where('guia_id', $g1['id'])->where('destino', '71122334')->count()));
        tenancy()->end();

        // Cerrar la recepción: la pieza de la AWB 2 queda faltante.
        $this->como($t)->postJson("{$r}/cerrar")->assertOk()->assertJsonPath('data.faltantes', [$piezas[$g2['id']][0]])->assertJsonPath('data.awb.0.recibidas', 2);
        $this->como($t)->postJson("{$r}/lecturas", ['codigo' => $piezas[$g2['id']][0]])->assertUnprocessable()->assertJsonPath('errors.vuelo.0', 'La recepción del vuelo ya se cerró.');
        $this->tenant->run(fn () => $this->assertDatabaseHas('excepcion', ['guia_id' => $g2['id'], 'tipo' => 'FALTANTE_MANIFIESTO', 'sucursal_id' => $f['alto']]));
        tenancy()->end();

        // Entregas: lista lo disponible; busca por AWB o por CI del consignatario.
        $e = "{$a}/entregas?sucursal_id={$f['alto']}";
        $this->como($t)->getJson($e)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.awb', $g1['awb'])
            ->assertJsonPath('data.0.almacenaje.dias_en_almacen', 1)->assertJsonPath('data.0.almacenaje.cargo', 0)->assertJsonPath('data.0.total_por_cobrar', 100);
        $this->como($t)->getJson("{$e}&q={$g1['awb']}")->assertJsonCount(1, 'data');
        $this->como($t)->getJson("{$e}&q=7788990")->assertJsonCount(2, 'data');

        // Tres días después: 4 días en almacén, 2 gratis → 2 × 50 kg × 0,5 = Bs 50 de almacenaje.
        $this->travelTo(Carbon::parse('2026-12-04 15:00:00'));
        $t = $this->token('agente@air.test');
        $this->como($t)->getJson("{$a}/entregas/{$g1['id']}")->assertOk()->assertJsonPath('data.almacenaje.dias_en_almacen', 4)
            ->assertJsonPath('data.almacenaje.dias_cobrables', 2)->assertJsonPath('data.almacenaje.cargo', 50)
            ->assertJsonPath('data.por_cobrar', ['FLETE' => 100, 'ALMACENAJE' => 50])->assertJsonPath('data.total_por_cobrar', 150);

        $img = fn ($n) => UploadedFile::fake()->image($n);
        $base = ['receptor_nombre' => 'Beto Flores', 'receptor_doc' => '7788990', 'piezas' => $piezas[$g1['id']], 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 200]];
        $this->como($t)->post("{$a}/entregas/{$g1['id']}", $base + ['documento_foto' => $img('ci.jpg'), 'foto' => $img('foto.jpg')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('firma');
        $this->como($t)->post("{$a}/entregas/{$g1['id']}", $base + ['documento_foto' => $img('ci.jpg'), 'foto' => $img('foto.jpg'), 'firma' => $img('firma.png')],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.estado', 'ENT')->assertJsonPath('data.cambio', 50)
            ->assertJsonPath('data.pagos.1.concepto', 'ALMACENAJE')->assertJsonPath('data.pagos.1.importe', 50);
        $this->tenant->run(function () use ($g1) {
            $this->assertSame('ENT', Guia::find($g1['id'])->estado);
            $ref = json_decode((string) DB::table('evento_tracking')->where('guia_id', $g1['id'])->where('estado', 'ENT')->value('referencia'), true);
            $this->assertArrayHasKey('documento_url', $ref);
            Storage::disk('local')->assertExists($ref['documento_url']);
        });
        tenancy()->end();
        $this->como($t)->post("{$a}/entregas/{$g2['id']}", ['receptor_nombre' => 'Beto Flores', 'receptor_doc' => '7788990', 'piezas' => $piezas[$g2['id']],
            'documento_foto' => $img('ci.jpg'), 'foto' => $img('foto.jpg'), 'firma' => $img('firma.png')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('guia');

        $this->como($this->token('caja@air.test'))->getJson("{$a}/llegadas?sucursal_id={$f['alto']}")->assertForbidden()->assertJsonPath('permiso', 'aire.llegadas');
    }
}
