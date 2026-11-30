<?php

namespace Tests\Feature\StageAir;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\Vuelo;
use App\Support\Air\CierreVuelo;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageAIR · AIR-05 Armado de ULD, AIR-06 Manifiesto, cierre y despegue. */
class UldCierreTest extends StageAdminTestCase
{
    public function test_uld_manifiesto_cierre_y_despegue(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $this->empresa('test-air-uld');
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
            $vuelo = Vuelo::create(['numero_vuelo' => 'BX301', 'fecha' => '2026-12-01', 'origen_id' => $viru->id, 'destino_id' => $alto->id,
                'salida_prog' => '2026-12-02 00:00:00', 'llegada_prog' => '2026-12-02 01:05:00', 'capacidad_kg' => 1000, 'cierre_carga' => '2026-12-01 22:00:00']);
            $conocido = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Laboratorio Andino', 'nit' => '102030', 'canal_alta' => 'ADMIN',
                'expedidor_conocido' => true, 'expedidor_conocido_vence' => '2027-06-30']);

            return ['viru' => $viru->id, 'alto' => $alto->id, 'servicio' => $s->id, 'vuelo' => $vuelo->id, 'conocido' => $conocido->id];
        });
        tenancy()->end();
        $t = $this->token('agente@air.test');
        $a = "{$this->base}/air";
        $v = $f['vuelo'];

        $awb = fn (array $extra) => $this->como($t)->postJson("{$a}/aceptaciones", $extra + ['sucursal_id' => $f['viru'], 'destino_id' => $f['alto'], 'servicio_id' => $f['servicio'],
            'consignatario' => ['nombre' => 'Beto Flores', 'documento' => '7788990', 'celular' => '71122334'], 'tipo_carga' => 'PAQ', 'naturaleza' => 'Cajas'])->assertCreated()->json('data');
        $g1 = $awb(['cliente_id' => $f['conocido'], 'modalidad_pago' => 'COLLECT', 'piezas' => [['peso_kg' => 40], ['peso_kg' => 30]]]);
        $g2 = $awb(['expedidor' => ['nombre' => 'Ana Rojas', 'documento' => '4455667'], 'modalidad_pago' => 'PREPAGO', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 100],
            'piezas' => [['peso_kg' => 20]]]);
        $g3 = $awb(['cliente_id' => $f['conocido'], 'modalidad_pago' => 'COLLECT', 'piezas' => [['peso_kg' => 10]]]);
        $this->como($t)->postJson("{$a}/vuelos/{$v}/planificacion/asignar", ['guia_ids' => [$g1['id'], $g3['id']], 'confirmar' => true])->assertOk();
        $this->como($t)->postJson("{$a}/vuelos/{$v}/planificacion/asignar", ['guia_ids' => [$g2['id']]])->assertOk();
        $piezas = $this->tenant->run(fn () => Pieza::orderBy('nro_pieza')->get()->groupBy('guia_id')->map(fn ($ps) => $ps->pluck('codigo')->all())->all());
        tenancy()->end();

        // AIR-05: ULD con tara y peso máximo; solo piezas de AWB confirmadas, sin pasar el máximo.
        $u = $this->como($t)->postJson("{$a}/vuelos/{$v}/uld", ['codigo' => 'pmc 12345 bx', 'uld_tipo' => 'PALLET', 'tara_kg' => 100, 'peso_max_kg' => 170])->assertCreated()
            ->assertJsonPath('data.codigo', 'PMC12345BX')->assertJsonPath('data.peso_bruto_kg', 100)->assertJsonPath('data.disponible_kg', 70)->json('data.id');
        $this->como($t)->postJson("{$a}/vuelos/{$v}/uld", ['uld_tipo' => 'CONTENEDOR', 'tara_kg' => 80, 'peso_max_kg' => 50])->assertUnprocessable()->assertJsonValidationErrors('peso_max_kg');
        $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => $piezas[$g2['id']][0]])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', "{$g2['awb']} no está confirmada en el vuelo BX301.");
        $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => 'NO-EXISTE'])->assertUnprocessable()->assertJsonPath('errors.codigo.0', 'Código desconocido.');
        $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => $piezas[$g1['id']][0]])->assertOk()->assertJsonPath('data.resultado', 'OK')
            ->assertJsonPath('data.uld.peso_bruto_kg', 140);
        $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => $piezas[$g1['id']][0]])->assertOk()->assertJsonPath('data.resultado', 'DUPLICADA');
        $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => $piezas[$g1['id']][1]])->assertOk()
            ->assertJsonPath('data.uld.disponible_kg', 0)->assertJsonPath('data.uld.ocupacion_pct', 100)->assertJsonPath('data.uld.awb.0.awb', $g1['awb']);
        $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => $piezas[$g3['id']][0]])->assertUnprocessable()
            ->assertJsonPath('errors.codigo.0', 'Supera el peso máximo de PMC12345BX: quedan 0 kg y la pieza pesa 10 kg.');
        $this->como($t)->postJson("{$a}/vuelos/{$v}/planificacion/desembarcar", ['guia_id' => $g1['id'], 'motivo' => 'x'])->assertUnprocessable()
            ->assertJsonPath('errors.guia_id.0', 'Tiene piezas armadas en un ULD de este vuelo: quitalas primero.');

        // AIR-06: no se cierra con el ULD abierto; el ULD se cierra con precinto.
        $this->como($t)->postJson("{$a}/vuelos/{$v}/cerrar")->assertUnprocessable()->assertJsonPath('errors.vuelo.0', 'Hay ULD abiertos: PMC12345BX. Cerralos (o vacialos) antes.');
        $this->como($t)->postJson("{$a}/uld/{$u}/cerrar")->assertUnprocessable()->assertJsonValidationErrors('precinto');
        $this->como($t)->postJson("{$a}/uld/{$u}/cerrar", ['precinto' => 'P-778899'])->assertOk()->assertJsonPath('data.estado', 'CERRADO');
        $this->como($t)->postJson("{$a}/uld/{$u}/lecturas", ['codigo' => $piezas[$g3['id']][0]])->assertUnprocessable()->assertJsonValidationErrors('uld');

        $m = "{$a}/vuelos/{$v}/manifiesto";
        $this->como($t)->getJson($m)->assertOk()->assertJsonCount(2, 'data.awb')->assertJsonPath('data.awb.0.uld', ['PMC12345BX'])
            ->assertJsonPath('data.awb.1.uld', ['Granel'])->assertJsonPath('data.totales.piezas', 3)->assertJsonPath('data.totales.peso_kg', 80)
            ->assertJsonPath('data.ulds.0.peso_bruto_kg', 170)->assertJsonPath('data.sin_confirmar', 1);
        $this->como($t)->get("{$m}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->como($t)->postJson("{$a}/vuelos/{$v}/despegue")->assertUnprocessable()->assertJsonPath('errors.vuelo.0', 'Primero cerrá el vuelo.');
        $this->como($t)->postJson("{$a}/vuelos/{$v}/cerrar")->assertOk()->assertJsonPath('data.embarcadas', 2)->assertJsonPath('data.bajadas_sin_confirmar', 1)
            ->assertJsonPath('data.vuelo.estado', 'CERRADO')->assertJsonPath('data.awb.0.estado', 'EMBARCADA');
        $this->como($t)->postJson("{$a}/vuelos/{$v}/planificacion/asignar", ['guia_ids' => [$g2['id']]])->assertUnprocessable()->assertJsonValidationErrors('vuelo');
        $this->como($t)->postJson("{$a}/vuelos/{$v}/reabrir")->assertOk()->assertJsonPath('data.vuelo.estado', 'PROGRAMADO')->assertJsonPath('data.awb.0.estado', 'CONFIRMADA');
        $this->como($t)->postJson("{$a}/vuelos/{$v}/cerrar")->assertOk()->assertJsonPath('data.embarcadas', 2)->assertJsonPath('data.bajadas_sin_confirmar', 0);

        // Despegue: VUE para las 3 piezas embarcadas; el ULD queda despachado.
        $this->como($t)->postJson("{$a}/vuelos/{$v}/despegue", ['salida_real' => '2026-12-01 20:10'])->assertOk()
            ->assertJsonPath('data.awb', 2)->assertJsonPath('data.piezas', 3)->assertJsonPath('data.vuelo.estado', 'DESPEGADO')
            ->assertJsonPath('data.vuelo.salida_real', '2026-12-02T00:10:00Z');
        $this->tenant->run(function () use ($g1, $g2, $g3, $u, $v) {
            $this->assertSame('VUE', Guia::find($g1['id'])->estado);
            $this->assertSame('VUE', Guia::find($g3['id'])->estado);
            $this->assertNotSame('VUE', Guia::find($g2['id'])->estado);
            $this->assertDatabaseHas('contenedor', ['id' => $u, 'estado' => 'DESPACHADO', 'precinto' => 'P-778899']);
            $this->assertDatabaseHas('vuelo_reserva', ['vuelo_id' => $v, 'guia_id' => $g2['id'], 'estado' => 'DESCARGADA', 'motivo_descarga' => CierreVuelo::SIN_CONFIRMAR]);
            $this->assertSame(3, \DB::table('evento_tracking')->where('estado', 'VUE')->where('descripcion', 'Vuelo BX301 VVI → LPB')->count());
        });
        tenancy()->end();
        $this->como($t)->postJson("{$a}/vuelos/{$v}/reabrir")->assertUnprocessable();

        $this->como($this->token('caja@air.test'))->getJson($m)->assertForbidden()->assertJsonPath('permiso', 'aire.cerrar');
    }
}
