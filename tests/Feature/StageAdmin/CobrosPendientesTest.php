<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Jobs\GenerateGuiaLabel;
use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Jornada;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use App\Support\Facturacion\NotasCredito;
use App\Support\Mensajero\EntregasMensajero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Cobros pendientes: la venta de un cupón entra a la caja del mostrador; al dividir una guía pagada
 * la plata se traspasa, lo que falta se cobra al entregar y lo que sobra queda a favor del cliente; y
 * el mensajero cobra con cupón.
 */
class CobrosPendientesTest extends StageAdminTestCase
{
    public function test_venta_de_cupon_division_pagada_y_cupon_del_mensajero(): void
    {
        Bus::fake([SendWhatsAppPlantilla::class, GenerateGuiaLabel::class]);
        $this->travelTo(Carbon::parse('2026-12-03 14:00:00'));
        $this->empresa('test-sa-cobros-pendientes');
        $admin = $this->usuario('admin@cobros.test');
        $caja = $this->usuario('caja@cobros.test', 'cajero');
        $this->usuario('desp@cobros.test', 'despachador');
        $moto = $this->usuario('moto@cobros.test', 'mensajero');
        $f = $this->tenant->run(function () use ($caja, $moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $vvi->id, 'address' => 'x']);
            Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => $lpb->id, 'address' => 'y']);
            User::find($caja)->sucursales()->sync([$scz->id]);
            $s = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 40, 'importe_kg_adicional' => 0]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN', 'celular' => '70011122', 'nro_documento' => '5544332']);
            $guia = fn (string $modalidad, int $n) => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                'servicio_id' => $s->id, 'sender_name' => 'Kantuta', 'sender_phone' => '70011122', 'sender_address' => 'x', 'recipient_name' => 'Ana', 'recipient_phone' => '71111111',
                'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'modalidad_pago' => $modalidad,
                'piezas' => array_fill(0, $n, ['peso_kg' => 1, 'tipo_envio' => 'CAJA_TERRESTRE'])]);
            // Prepagada de 40 que se pagó en dos partes (70 + 30: el cliente dejó 60 de más).
            $g = $guia('PREPAGO', 2);
            foreach ([70, 30] as $m) {
                Pago::create(['cliente_id' => $cliente->id, 'guia_id' => $g->id, 'concepto' => 'FLETE', 'medio' => 'EFECTIVO', 'importe' => $m, 'estado' => 'CONFIRMADO',
                    'sucursal_id' => $scz->id, 'pagado_en' => now()]);
            }
            // Lo que pagó por esa guía se facturó (la nota de crédito de una devolución va contra esta factura).
            $factura = Factura::create(['cliente_id' => $cliente->id, 'nit_ci' => '5544332', 'razon_social' => 'Tienda Kantuta', 'tipo' => 'INDIVIDUAL',
                'importe_total' => 100, 'estado' => 'EMITIDA', 'erp_numero' => 'SIM-900']);
            DB::table('factura_guia')->insert(['factura_id' => $factura->id, 'guia_id' => $g->id, 'importe' => 100]);
            // Prepagada de 40 pagada justo.
            $g2 = $guia('PREPAGO', 2);
            Pago::create(['cliente_id' => $cliente->id, 'guia_id' => $g2->id, 'concepto' => 'FLETE', 'medio' => 'QR', 'importe' => 40, 'estado' => 'CONFIRMADO',
                'sucursal_id' => $scz->id, 'pagado_en' => now()]);
            $collect = $guia('COLLECT', 1);
            Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-03', 'inicio' => now(), 'estado' => 'ABIERTA']);
            $piezas = fn (Guia $x) => Pieza::where('guia_id', $x->id)->orderBy('nro_pieza')->pluck('codigo')->all();

            return ['factura' => $factura->id, 'cliente' => $cliente->id, 'g' => $g->id, 'g2' => $g2->id, 'collect' => $collect->id, 'p' => $piezas($g), 'p2' => $piezas($g2)];
        });
        tenancy()->end();

        // ADM-24: la venta de un cupón entra a la caja del mostrador.
        $ta = $this->token('admin@cobros.test');
        $cupon = $this->como($ta)->postJson("{$this->base}/admin/cupones", ['codigo' => 'PREPAGO-100', 'tipo' => 'SALDO', 'valor' => 100,
            'modo_facturacion' => 'VENTA', 'precio_venta' => 100, 'vigente_desde' => '2026-12-01'])->assertCreated()->json('data');
        $this->como($ta)->postJson("{$this->base}/admin/cupones", ['codigo' => 'BIENVENIDA10', 'tipo' => 'DESCUENTO', 'porcentaje' => 10,
            'modo_facturacion' => 'DESCUENTO', 'vigente_desde' => '2026-12-01'])->assertCreated();
        $tc = $this->token('caja@cobros.test');
        $m = "{$this->base}/mostrador";
        $this->como($tc)->postJson("{$m}/cupones/venta", ['codigo' => 'BIENVENIDA10', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 100]])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($tc)->postJson("{$m}/cupones/venta", ['codigo' => 'PREPAGO-100', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50]])
            ->assertUnprocessable()->assertJsonValidationErrors('cobro.recibido');
        $this->como($tc)->postJson("{$m}/cupones/venta", ['codigo' => 'prepago-100', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 150],
            'factura' => ['nit_ci' => '1020304', 'razon_social' => 'Juana Pérez']])->assertCreated()
            ->assertJsonPath('data.cobro.cambio', 50)->assertJsonPath('data.cupon.venta.medio', 'EFECTIVO')->assertJsonPath('data.cupon.factura_id', fn ($id) => $id !== null);
        $this->como($tc)->postJson("{$m}/cupones/venta", ['codigo' => 'PREPAGO-100', 'cobro' => ['medio' => 'QR', 'referencia' => 'QR-1']])
            ->assertUnprocessable()->assertJsonPath('errors.codigo.0', 'El cupón PREPAGO-100 ya se vendió.');
        $this->como($tc)->getJson("{$m}/caja")->assertOk()->assertJsonPath('data.efectivo', 100)->assertJsonPath('data.cantidad_cobros', 1);
        $this->tenant->run(fn () => $this->assertSame('Juana Pérez', Factura::find(DB::table('cupon')->where('id', $cupon['id'])->value('factura_id'))->razon_social));
        tenancy()->end();

        // LOG-17: dividir guías pagadas.
        $td = $this->token('desp@cobros.test');
        $l = "{$this->base}/log/observaciones";
        $obs = fn (string $codigo) => $this->como($td)->postJson($l, ['codigo' => $codigo, 'tipo' => 'PESO_O_MEDIDAS', 'detalle' => 'Dos bultos distintos'])->assertCreated()->json('data');
        $o1 = $obs($f['p'][0]);
        $pieza = fn (string $guia, int $i) => $this->tenant->run(fn () => Pieza::where('guia_id', $guia)->orderBy('nro_pieza')->skip($i)->value('id'));
        $p2 = $pieza($f['g'], 1);
        tenancy()->end();
        // Pagó 100 por 40: la nueva (40) queda pagada con un traspaso y 20 quedan a favor.
        $r = $this->como($td)->postJson("{$l}/{$o1['id']}/dividir", ['piezas' => [$p2], 'motivo' => 'Van separadas'])->assertCreated()
            ->assertJsonPath('data.cobros.traspasado', 40)->assertJsonPath('data.cobros.saldo_a_favor', 20)->assertJsonPath('data.cobros.a_cobrar', 0)->json('data');
        $this->tenant->run(function () use ($f, $r) {
            $this->assertSame(60.0, (float) Pago::where('guia_id', $f['g'])->sum('importe'));
            $this->assertSame(40.0, (float) Pago::where('guia_id', $r['nueva']['id'])->sum('importe'));
            $this->assertSame(3, Pago::where('guia_id', $f['g'])->count() + Pago::where('guia_id', $r['nueva']['id'])->count());
            $this->assertSame(-20.0, (float) CuentaCorrienteMov::where('cliente_id', $f['cliente'])->sum('importe'));
            $this->assertSame([], app(EntregarEnVentanillaAction::class)->pendienteDeCobro(Guia::find($r['nueva']['id'])));
        });
        tenancy()->end();
        // Pagó 40 justo: la nueva queda con 40 por cobrar al entregar.
        $o2 = $obs($f['p2'][0]);
        $p22 = $pieza($f['g2'], 1);
        tenancy()->end();
        $r2 = $this->como($td)->postJson("{$l}/{$o2['id']}/dividir", ['piezas' => [$p22], 'motivo' => 'Van separadas'])->assertCreated()
            ->assertJsonPath('data.cobros.traspasado', 0)->assertJsonPath('data.cobros.a_cobrar', 40)->json('data');
        $this->tenant->run(function () use ($r2, $f) {
            $this->assertSame(['FLETE' => 40.0], app(EntregarEnVentanillaAction::class)->pendienteDeCobro(Guia::find($r2['nueva']['id'])));
            $this->assertSame([], app(EntregarEnVentanillaAction::class)->pendienteDeCobro(Guia::find($f['g2'])));
        });
        tenancy()->end();

        // Saldo a favor (los 20 de la división): se ve en el mostrador y paga parte de un envío nuevo.
        $this->como($tc)->getJson("{$m}/clientes?documento=5544332")->assertOk()->assertJsonPath('data.0.saldo_a_favor', 20);
        $this->como($tc)->getJson("{$m}/clientes/{$f['cliente']}/saldo-a-favor")->assertOk()->assertJsonPath('data.saldo_a_favor', 20);
        $lpb = $this->tenant->run(fn () => Ciudad::where('codigo', 'LPB')->value('id'));
        $servicio = $this->tenant->run(fn () => Servicio::where('codigo', 'STD')->value('id'));
        tenancy()->end();
        $envio = ['cliente_id' => $f['cliente'], 'servicio_id' => $servicio, 'ciudad_destino_id' => $lpb, 'modalidad_pago' => 'PREPAGO',
            'destinatario' => ['nombre' => 'Ana', 'celular' => '71111111', 'direccion' => 'Calle 1'], 'piezas' => [['peso_kg' => 1]]];
        $this->como($tc)->postJson("{$m}/admisiones", $envio + ['cobro' => ['saldo_favor' => true, 'medio' => 'EFECTIVO', 'recibido' => 10]])
            ->assertUnprocessable()->assertJsonValidationErrors('cobro.recibido');
        $this->como($tc)->postJson("{$m}/admisiones", $envio + ['cobro' => ['saldo_favor' => true, 'medio' => 'EFECTIVO', 'recibido' => 20]])->assertCreated()
            ->assertJsonPath('data.saldo_favor.importe', 20)->assertJsonPath('data.saldo_favor.queda', 0)->assertJsonPath('data.cobro.importe', 20)
            ->assertJsonPath('data.cobro.cambio', 0);
        $this->como($tc)->postJson("{$m}/admisiones", $envio + ['cobro' => ['saldo_favor' => true, 'medio' => 'EFECTIVO', 'recibido' => 40]])
            ->assertUnprocessable()->assertJsonValidationErrors(['cobro.saldo_favor' => 'El cliente no tiene saldo a favor.']);
        // Devolución en efectivo: sale de la caja.
        $this->tenant->run(fn () => CuentaCorrienteMov::create(['cliente_id' => $f['cliente'], 'tipo' => 'AJUSTE', 'importe' => -15, 'descripcion' => 'Saldo a favor', 'fecha' => now()]));
        tenancy()->end();
        $this->como($tc)->postJson("{$m}/clientes/{$f['cliente']}/saldo-a-favor/devolucion", ['importe' => 20, 'motivo' => 'Lo pide en efectivo'])
            ->assertUnprocessable()->assertJsonValidationErrors('importe');
        $this->como($tc)->postJson("{$m}/clientes/{$f['cliente']}/saldo-a-favor/devolucion", ['importe' => 10, 'motivo' => 'Lo pide en efectivo'])
            ->assertCreated()->assertJsonPath('data.devuelto', 10)->assertJsonPath('data.saldo_a_favor', 5)
            // Nota de crédito contra la factura de la guía que generó el saldo, emitida como la factura.
            ->assertJsonCount(1, 'data.notas_credito')->assertJsonPath('data.notas_credito.0.importe', 10)
            ->assertJsonPath('data.notas_credito.0.tipo', 'NOTA_CREDITO')->assertJsonPath('data.notas_credito.0.factura_origen.id', $f['factura'])
            ->assertJsonPath('data.notas_credito.0.estado', 'EMITIDA');
        $this->tenant->run(fn () => $this->assertSame(90.0, app(NotasCredito::class)->disponible(Factura::find($f['factura']))));
        tenancy()->end();
        // Caja: 100 (venta del cupón) + 20 (envío) - 10 (devolución).
        $this->como($tc)->getJson("{$m}/caja")->assertOk()->assertJsonPath('data.efectivo', 110);
        $this->tenant->run(fn () => $this->assertSame(0, Factura::whereHas('guias', fn ($q) => $q->whereIn('guia.id', Pago::where('medio', 'SALDO_FAVOR')->pluck('guia_id')))
            ->where('importe_total', 40)->count()));
        tenancy()->end();

        // El mensajero cobra el flete por cobrar con un cupón (de descuento) y el resto en efectivo.
        $this->tenant->run(function () use ($f, $moto) {
            $g = Guia::find($f['collect']);
            $e = app(EntregasMensajero::class);
            $r = $e->cobrarItem($g, User::find($moto), ['concepto' => 'FLETE', 'importe' => 40.0], 'CUPON', null, 'BIENVENIDA10');
            $this->assertSame([4.0, 36.0], [$r['importe'], $r['resta']]);
            $e->cobrarItem($g, User::find($moto), ['concepto' => 'FLETE', 'importe' => 36.0], 'EFECTIVO', 50.0);
            $this->assertSame(40.0, (float) Pago::where('guia_id', $g->id)->sum('importe'));
            $this->assertNotNull(Pago::where('guia_id', $g->id)->where('medio', 'CUPON')->value('jornada_id'));
        });
    }
}
