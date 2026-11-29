<?php

namespace Tests\Feature\StageAir;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\Vuelo;
use App\Models\VueloReserva;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageAIR · AIR-01 Aceptación y AWB, AIR-02 Inspección de seguridad. */
class AceptacionTest extends StageAdminTestCase
{
    public function test_aceptacion_awb_reserva_e_inspeccion(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $this->empresa('test-air-aceptacion');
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
            $vuelo = Vuelo::create(['numero_vuelo' => 'BX101', 'fecha' => '2026-12-01', 'origen_id' => $viru->id, 'destino_id' => $alto->id,
                'salida_prog' => '2026-12-01 20:00:00', 'llegada_prog' => '2026-12-01 21:00:00', 'capacidad_kg' => 500, 'cierre_carga' => '2026-12-01 18:00:00']);
            $conocido = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Laboratorio Andino', 'nit' => '102030', 'canal_alta' => 'ADMIN',
                'expedidor_conocido' => true, 'expedidor_conocido_vence' => '2027-06-30']);

            return ['viru' => $viru->id, 'alto' => $alto->id, 'servicio' => $s->id, 'vuelo' => $vuelo->id, 'conocido' => $conocido->id];
        });
        tenancy()->end();
        $t = $this->token('agente@air.test');
        $base = ['sucursal_id' => $f['viru'], 'destino_id' => $f['alto'], 'servicio_id' => $f['servicio'], 'piezas' => [['peso_kg' => 12, 'largo_cm' => 40, 'ancho_cm' => 30, 'alto_cm' => 30]]];
        $awb = $base + ['expedidor' => ['nombre' => 'Ana Rojas', 'documento' => '4455667', 'celular' => '70011122'],
            'consignatario' => ['nombre' => 'Beto Flores', 'documento' => '7788990', 'celular' => '71122334'],
            'tipo_carga' => 'PAQ', 'naturaleza' => '2 cajas de repuestos', 'instrucciones' => ['FRAGIL', 'ESTE_LADO_ARRIBA'], 'modalidad_pago' => 'PREPAGO', 'vuelo_id' => $f['vuelo']];
        $a = "{$this->base}/air";

        // Resumen y vuelo sugerido con capacidad libre.
        $this->como($t)->postJson("{$a}/aceptaciones/cotizar", $base)->assertOk()->assertJsonPath('data.total', 100)->assertJsonPath('data.peso_real_kg', 12);
        $this->como($t)->getJson("{$a}/vuelos/sugeridos?origen_id={$f['viru']}&destino_id={$f['alto']}&peso_kg=12")->assertOk()
            ->assertJsonPath('data.0.numero_vuelo', 'BX101')->assertJsonPath('data.0.disponible_kg', 500)->assertJsonPath('data.0.ruta', 'VVI → LPB');

        // Mercancía peligrosa: no; sin capacidad en el vuelo: no; contado sin cobro: no.
        $this->como($t)->postJson("{$a}/aceptaciones", ['tipo_carga' => 'PELIG'] + $awb)->assertUnprocessable()
            ->assertJsonPath('errors.tipo_carga.0', 'Mercancía peligrosa: no se acepta en esta versión.');
        $this->como($t)->postJson("{$a}/aceptaciones", ['piezas' => [['peso_kg' => 600]]] + $awb)->assertUnprocessable()->assertJsonValidationErrors('vuelo_id');
        $this->como($t)->postJson("{$a}/aceptaciones", $awb)->assertUnprocessable()->assertJsonValidationErrors('cobro.medio');

        // Emitir AWB: alta rápida del expedidor, cobro en efectivo y reserva en el vuelo; queda para inspección.
        $r = $this->como($t)->postJson("{$a}/aceptaciones", $awb + ['cobro' => ['medio' => 'EFECTIVO', 'recibido' => 150]])->assertCreated()
            ->assertJsonPath('data.awb', fn ($n) => (bool) preg_match('/^930-\d{8}$/', $n))->assertJsonPath('data.expedidor', 'Ana Rojas')
            ->assertJsonPath('data.destino', 'LPB')->assertJsonPath('data.instrucciones', ['FRAGIL', 'ESTE_LADO_ARRIBA'])
            ->assertJsonPath('data.reserva.estado', 'RESERVADA')->assertJsonPath('data.cambio', 50)->assertJsonPath('data.requiere_inspeccion', true)
            ->json('data');
        $this->como($t)->getJson("{$a}/vuelos/sugeridos?origen_id={$f['viru']}&destino_id={$f['alto']}")->assertJsonPath('data.0.disponible_kg', 488);
        $this->como($t)->get("{$a}/awb/{$r['id']}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Sin inspección no se confirma en el vuelo (la base lo impide).
        $this->tenant->run(function () use ($r) {
            $this->expectsDatabaseError(fn () => VueloReserva::where('guia_id', $r['id'])->update(['estado' => 'CONFIRMADA']));
        });
        tenancy()->end();

        // AIR-02: cola, inspección rechazada sin observaciones no, aprobada habilita.
        $cola = "{$a}/inspecciones?sucursal_id={$f['viru']}";
        $this->como($t)->getJson($cola)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.awb', $r['awb']);
        $this->como($t)->postJson("{$a}/inspecciones", ['guia_id' => $r['id'], 'metodo' => 'RAYOS_X', 'resultado' => 'RECHAZADA'])->assertUnprocessable()
            ->assertJsonValidationErrors('observaciones');
        $this->como($t)->post("{$a}/inspecciones", ['guia_id' => $r['id'], 'metodo' => 'RAYOS_X', 'resultado' => 'APROBADA', 'fotos' => [UploadedFile::fake()->image('rx.jpg')]],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.habilitada_para_vuelo', true)->assertJsonPath('data.fotos', 1);
        $this->como($t)->getJson($cola)->assertJsonCount(0, 'data');
        $this->tenant->run(fn () => $this->assertSame(1, VueloReserva::where('guia_id', $r['id'])->update(['estado' => 'CONFIRMADA'])));
        tenancy()->end();

        // Expedidor conocido vigente: no necesita inspección; por cobrar.
        $this->como($t)->postJson("{$a}/aceptaciones", ['cliente_id' => $f['conocido'], 'modalidad_pago' => 'COLLECT', 'vuelo_id' => null, 'expedidor' => null] + $awb)
            ->assertCreated()->assertJsonPath('data.requiere_inspeccion', false)->assertJsonPath('data.habilitada_para_vuelo', true);

        $this->como($this->token('caja@air.test'))->postJson("{$a}/aceptaciones/cotizar", $base)->assertForbidden()->assertJsonPath('permiso', 'aire.aceptar');
    }

    private function expectsDatabaseError(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Se esperaba que la base rechazara la confirmación.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('inspección de seguridad', $e->getMessage());
        }
    }
}
