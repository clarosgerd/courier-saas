<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-07 Re-peso y ajuste. */
class RePesoTest extends StageAdminTestCase
{
    public function test_repeso_con_ajuste_cargo_a_credito_nota_de_debito_y_sin_ajuste(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-10 14:00:00'));
        $this->empresa('test-log-repeso');
        $this->usuario('desp@log.test', 'despachador');
        $this->usuario('caja@log.test', 'cajero');
        $f = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $servicio = Servicio::create(['codigo' => 'EST', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL']);
            $tarifario = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'peso_desde' => 0, 'peso_hasta' => 5, 'importe_base' => 45]);
            TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'peso_desde' => 5, 'importe_base' => 60]);
            $contado = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $credito = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Kantuta', 'canal_alta' => 'ADMIN', 'modalidad_pago' => 'CREDITO', 'limite_credito' => 5000, 'dias_credito' => 30]);
            $guia = fn ($cliente, $modalidad) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                'servicio_id' => $servicio->id, 'sender_name' => 'R', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'D', 'recipient_phone' => '71111111',
                'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'modalidad_pago' => $modalidad, 'piezas' => [['peso_kg' => 2]]]);
            [$g1, $g2, $g3, $g4] = [$guia($contado, 'PREPAGO'), $guia($credito, 'CREDITO'), $guia($contado, 'PREPAGO'), $guia($contado, 'PREPAGO')];
            // g3 ya facturada.
            $fac = Factura::create(['cliente_id' => $contado->id, 'sucursal_id' => $scz->id, 'nit_ci' => '1234567', 'razon_social' => 'Ana', 'tipo' => 'INDIVIDUAL',
                'importe_total' => 45, 'estado' => 'EMITIDA']);
            $fac->guias()->attach($g3->id, ['importe' => 45]);
            $c = fn ($g) => Pieza::where('guia_id', $g->id)->value('codigo');

            return ['scz' => $scz->id, 'g1' => $g1->id, 'g2' => $g2->id, 'g3' => $g3->id, 'g4' => $g4->id, 'fac' => $fac->id,
                'p1' => $c($g1), 'p2' => $c($g2), 'p3' => $c($g3), 'p4' => $c($g4), 'credito' => $credito->id];
        });
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $u = "{$this->base}/log/repeso";
        $ajustar = fn ($codigo, $extra) => $this->como($t)->post("{$u}/ajustes", ['codigo' => $codigo, 'peso_kg' => 8, 'sucursal_id' => $f['scz']] + $extra, ['Accept' => 'application/json']);

        // Lectura y cálculo sin guardar.
        $this->como($t)->postJson("{$u}/lectura", ['codigo' => $f['p1']])->assertOk()->assertJsonPath('data.pieza.peso_kg', 2)
            ->assertJsonPath('data.guia.importe_total', 45)->assertJsonPath('data.guia.facturada', false);
        $this->como($t)->postJson("{$u}/calcular", ['codigo' => $f['p1'], 'peso_kg' => 8, 'largo_cm' => 40, 'ancho_cm' => 30, 'alto_cm' => 20])->assertOk()
            ->assertJsonPath('data.antes', 45)->assertJsonPath('data.ahora', 60)->assertJsonPath('data.texto', '+ Bs 15,00');
        $this->tenant->run(fn () => $this->assertEquals(2, Pieza::where('codigo', $f['p1'])->value('peso_kg')));
        tenancy()->end();

        // Al contado sin facturar: la guía queda con el total nuevo.
        $ajustar($f['p1'], ['decision' => 'AJUSTAR', 'foto' => UploadedFile::fake()->image('balanza.jpg')])->assertCreated()
            ->assertJsonPath('data.ajuste.estado', 'REGISTRADO')->assertJsonPath('data.ajuste.diferencia', 15)
            ->assertJsonPath('data.guia.importe_total', 60)->assertJsonPath('data.pieza.peso_kg', 8)->assertJsonCount(1, 'data.ajustes');
        // A crédito: cargo en la cuenta corriente.
        $ajustar($f['p2'], ['decision' => 'AJUSTAR'])->assertCreated()->assertJsonPath('data.ajuste.estado', 'REGISTRADO');
        // Ya facturada: nota de débito por la diferencia.
        $nota = $ajustar($f['p3'], ['decision' => 'AJUSTAR'])->assertCreated()->assertJsonPath('data.ajuste.estado', 'FACTURADO')->json('data.ajuste.nota_debito_id');
        // Sin ajuste: con motivo; la guía no cambia.
        $ajustar($f['p4'], ['decision' => 'SIN_AJUSTE'])->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $ajustar($f['p4'], ['decision' => 'SIN_AJUSTE', 'motivo' => 'Cliente frecuente'])->assertCreated()
            ->assertJsonPath('data.ajuste.estado', 'ANULADO')->assertJsonPath('data.guia.importe_total', 45)->assertJsonPath('data.pieza.peso_kg', 2);

        $this->tenant->run(function () use ($f, $nota) {
            $this->assertEquals(15, DB::table('cuenta_corriente_mov')->where('cliente_id', $f['credito'])->where('guia_id', $f['g2'])->value('importe'));
            $n = Factura::find($nota);
            $this->assertSame(['NOTA_DEBITO', $f['fac']], [$n->tipo, $n->factura_origen_id]);
            $this->assertEquals(15, $n->importe_total);
            $this->assertSame(60.0, (float) Guia::find($f['g3'])->importe_total);
            $this->assertNotNull(DB::table('ajuste_guia')->where('guia_id', $f['g1'])->value('foto_url'));
        });
        tenancy()->end();

        $this->como($this->token('caja@log.test'))->postJson("{$u}/lectura", ['codigo' => $f['p1']])->assertForbidden()->assertJsonPath('permiso', 'almacen.operar');
    }
}
