<?php

namespace Tests\Feature\StageCli;

use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Guia;
use Illuminate\Support\Facades\DB;

/** StageCLI · CLI-08 pagar el envío con un cupón y CLI-15 "Mis cupones" (flujo P de la especificación). */
class CuponesClienteTest extends StageCliTestCase
{
    use PreparaEnvios;

    public function test_pagar_con_cupon_y_mis_cupones(): void
    {
        $this->preparar('test-cli-cupones');
        $this->tenant->run(function () {
            $cliente = Cliente::first();
            $fila = fn (array $d) => DB::table('cupon')->insert($d + ['vigente_desde' => '2026-11-01', 'created_at' => now(), 'monto_minimo' => 0]);
            $fila(['codigo' => 'KANTUTA-100', 'tipo' => 'SALDO', 'valor' => 100, 'cliente_id' => $cliente->id, 'modo_facturacion' => 'VENTA']);
            $fila(['codigo' => 'SALDO-30', 'tipo' => 'SALDO', 'valor' => 30, 'modo_facturacion' => 'VENTA']);
            $fila(['codigo' => 'VENCIDO-1', 'tipo' => 'SALDO', 'valor' => 30, 'modo_facturacion' => 'VENTA', 'vigente_hasta' => '2026-11-30']);
            $fila(['codigo' => 'AJENO-50', 'tipo' => 'SALDO', 'valor' => 50, 'nit' => '999999', 'modo_facturacion' => 'VENTA']);
        });
        tenancy()->end();
        $c = "{$this->base}/cli";

        // Validar: lo que cubre y el saldo que le queda (sin usarlo); el paso de validar del envío también lo muestra.
        $this->como($this->token)->postJson("{$c}/cupones/validar", ['codigo' => 'kantuta-100', 'importe' => 40])->assertOk()
            ->assertJsonPath('data.cubre', 40)->assertJsonPath('data.resto', 0)->assertJsonPath('data.saldo_despues', 60);
        $this->como($this->token)->postJson("{$c}/envios/validar", $this->envio(['pago' => ['cupon' => 'SALDO-30']]))->assertOk()
            ->assertJsonPath('data.cupon.cubre', 30)->assertJsonPath('data.cupon.resto', 10);
        $this->como($this->token)->postJson("{$c}/cupones/validar", ['codigo' => 'VENCIDO-1', 'importe' => 40])->assertUnprocessable()
            ->assertJsonPath('errors.cupon.0', 'El cupón VENCIDO-1 está vencido.');
        $this->como($this->token)->postJson("{$c}/cupones/validar", ['codigo' => 'AJENO-50', 'importe' => 40])->assertUnprocessable()
            ->assertJsonPath('errors.cupon.0', 'El cupón AJENO-50 es de otro cliente.');

        // Por cobrar con cupón: no; un cupón que no sirve no deja la guía creada.
        $this->como($this->token)->postJson("{$c}/envios", $this->envio(['pago' => ['medio' => 'POR_COBRAR', 'cupon' => 'KANTUTA-100']]))
            ->assertUnprocessable()->assertJsonValidationErrors('pago.cupon');
        $this->como($this->token)->postJson("{$c}/envios", $this->envio(['pago' => ['cupon' => 'VENCIDO-1']]))->assertUnprocessable()->assertJsonValidationErrors('cupon');
        $this->assertSame(0, $this->tenant->run(fn () => Guia::count()));
        tenancy()->end();

        // Cubre todo (Bs 40 de 100): sin QR y sin factura del envío (el cupón se vendió).
        $this->como($this->token)->postJson("{$c}/envios", $this->envio(['pago' => ['cupon' => 'KANTUTA-100']]))->assertCreated()
            ->assertJsonPath('data.qr', null)->assertJsonPath('data.guia.pagado_cupon', 40)->assertJsonPath('data.guia.por_pagar', 0);
        // Cubre una parte (Bs 30): el QR es por los Bs 10 que faltan.
        $g2 = $this->como($this->token)->postJson("{$c}/envios", $this->envio(['pago' => ['cupon' => 'SALDO-30']]))->assertCreated()
            ->assertJsonPath('data.qr.monto', 10)->assertJsonPath('data.guia.por_pagar', 10)->json('data');
        $this->como($this->token)->postJson("{$c}/pagos-qr/{$g2['qr']['codigo']}/simular-pago")->assertOk()->assertJsonPath('data.estado', 'PAGADO');
        $this->assertSame([10.0], $this->tenant->run(fn () => Factura::pluck('importe_total')->map(fn ($v) => (float) $v)->all()));
        tenancy()->end();
        $this->como($this->token)->postJson("{$c}/envios/{$g2['guia']['id']}/qr")->assertUnprocessable()->assertJsonValidationErrors('guia');

        // Mis cupones: el suyo (con saldo y uso) y el que usó; no los ajenos ni los que no usó.
        $mios = $this->como($this->token)->getJson("{$c}/cupones")->assertOk()->assertJsonCount(2, 'data')->json('data');
        $kantuta = collect($mios)->firstWhere('codigo', 'KANTUTA-100');
        $this->assertSame(60.0, (float) $kantuta['saldo']);
        $this->assertSame(40.0, (float) $kantuta['usos_detalle'][0]['monto']);
        $this->assertArrayNotHasKey('precio_venta', $kantuta);
        $this->assertSame('AGOTADO', collect($mios)->firstWhere('codigo', 'SALDO-30')['estado']);

        // Saldo a favor (p. ej. de una guía dividida que pagó de más): lo ve y paga parte del envío con él.
        $this->tenant->run(fn () => CuentaCorrienteMov::create(['cliente_id' => Cliente::first()->id, 'tipo' => 'AJUSTE', 'importe' => -15,
            'descripcion' => 'Saldo a favor por división de la guía 1', 'fecha' => now()]));
        tenancy()->end();
        $this->como($this->token)->getJson("{$c}/saldo-a-favor")->assertOk()->assertJsonPath('data.saldo_a_favor', 15);
        $this->como($this->token)->postJson("{$c}/envios", $this->envio(['pago' => ['medio' => 'POR_COBRAR', 'saldo_favor' => true]]))
            ->assertUnprocessable()->assertJsonValidationErrors('pago.saldo_favor');
        $this->como($this->token)->postJson("{$c}/envios", $this->envio(['pago' => ['medio' => 'QR', 'saldo_favor' => true]]))->assertCreated()
            ->assertJsonPath('data.guia.pagado_saldo_favor', 15)->assertJsonPath('data.guia.por_pagar', 25)->assertJsonPath('data.qr.monto', 25);
        $this->como($this->token)->getJson("{$c}/saldo-a-favor")->assertOk()->assertJsonPath('data.saldo_a_favor', 0);
    }
}
