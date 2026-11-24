<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\Cliente;
use App\Models\Pago;

/** StageADMIN · ADM-14 Liquidaciones COD: pendientes, comisión, período, lote, aprobar y pagar. */
class LiquidacionesCodApiTest extends StageAdminTestCase
{
    public function test_ciclo_completo_de_liquidaciones_cod(): void
    {
        $this->empresa('test-sa-liquidaciones');
        $this->usuario('admin@sa-liq.test');
        $this->usuario('caja@sa-liq.test', 'cajero');
        $this->usuario('ope@sa-liq.test', 'operador');

        [$tienda, $otra] = $this->tenant->run(function () {
            $tienda = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Tienda Sur', 'razon_social' => 'Tienda Sur SRL', 'nit' => '111', 'canal_alta' => 'ADMIN']);
            $otra = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Bazar Norte', 'razon_social' => 'Bazar Norte SA', 'nit' => '222', 'canal_alta' => 'ADMIN']);

            // Guía COD entregada y cobrada (o no) hace N días.
            $cod = function (Cliente $c, float $monto, int $hace, string $estadoPago = 'CONFIRMADO') {
                $guia = (new CreateGuiaAction)->handle([
                    'cliente_id' => $c->id, 'sender_name' => $c->nombre, 'sender_phone' => '7', 'sender_address' => 'x',
                    'recipient_name' => 'D', 'recipient_phone' => '7', 'recipient_address' => 'y',
                    'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'payment_type' => 'cod', 'cod_amount' => $monto,
                ]);
                $guia->update(['estado' => 'ENT']);
                Pago::create(['cliente_id' => $c->id, 'guia_id' => $guia->id, 'concepto' => 'COD', 'medio' => 'EFECTIVO', 'importe' => $monto,
                    'estado' => $estadoPago, 'pagado_en' => now()->subDays($hace)]);
            };
            $cod($tienda, 200, 2);
            $cod($tienda, 300, 1);
            $cod($tienda, 150, 40);                 // fuera del período de la semana
            $cod($tienda, 999, 1, 'RECHAZADO');     // cobro no confirmado: no se liquida
            $cod($otra, 100, 3);

            return [$tienda->id, $otra->id];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-liq.test');
        $caja = $this->token('caja@sa-liq.test');
        $l = "{$this->base}/liquidaciones-cod";
        $semana = ['desde' => now()->subDays(7)->toDateString(), 'hasta' => now()->toDateString()];

        // Comisión 5 % con mínimo de Bs 8 por guía (ADM-02).
        $this->como($admin)->patchJson("{$this->base}/admin/empresa", ['cod' => ['comision_pct' => 5, 'comision_minima' => 8]])
            ->assertOk()->assertJsonPath('data.cod.comision_pct', 5);

        $this->como($caja)->getJson("{$l}/pendientes")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.cliente.nombre', 'Tienda Sur')
            ->assertJsonPath('data.1.guias', 3)
            ->assertJsonPath('data.1.total_cobrado', 650);

        // Tienda Sur, última semana: 200 (comisión 10) + 300 (15) → neto 475.
        $borrador = $this->como($caja)->postJson($l, ['cliente_id' => $tienda] + $semana)->assertCreated()
            ->assertJsonPath('data.estado', 'BORRADOR')
            ->assertJsonPath('data.guias', 2)
            ->assertJsonPath('data.total_cobrado', 500)
            ->assertJsonPath('data.comision', 25)
            ->assertJsonPath('data.neto', 475)
            ->assertJsonPath('data.generada_por', 'Caja')
            ->json('data.id');
        $this->como($caja)->postJson($l, ['cliente_id' => $tienda] + $semana)->assertUnprocessable()->assertJsonValidationErrors('cliente_id');

        // Descartar libera las guías; se vuelve a generar.
        $this->como($caja)->deleteJson("{$l}/{$borrador}")->assertOk();
        $borrador = $this->como($caja)->postJson($l, ['cliente_id' => $tienda] + $semana)->assertCreated()->json('data.id');

        // Lote: solo queda Bazar Norte en el período (100 → mínimo 8 → neto 92).
        $this->como($admin)->postJson("{$l}/lote", $semana)->assertCreated()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.cliente.nombre', 'Bazar Norte')->assertJsonPath('data.0.neto', 92);

        // Aprobar → pagar con comprobante.
        $this->como($caja)->postJson("{$l}/{$borrador}/pagar", ['medio' => 'TRANSFERENCIA', 'comprobante' => 'X'])->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->como($admin)->postJson("{$l}/{$borrador}/aprobar")->assertOk()->assertJsonPath('data.estado', 'APROBADA')->assertJsonPath('data.aprobada_por', 'Admin');
        $this->como($admin)->deleteJson("{$l}/{$borrador}")->assertUnprocessable();
        $this->como($caja)->postJson("{$l}/{$borrador}/pagar", ['medio' => 'TRANSFERENCIA'])->assertUnprocessable()->assertJsonValidationErrors('comprobante');
        $this->como($caja)->postJson("{$l}/{$borrador}/pagar", ['medio' => 'TRANSFERENCIA', 'comprobante' => 'BNB-55021'])->assertOk()
            ->assertJsonPath('data.estado', 'PAGADA')->assertJsonPath('data.comprobante', 'BNB-55021')->assertJsonPath('data.pagada_por', 'Caja')
            ->assertJsonCount(2, 'data.detalle_guias')->assertJsonPath('data.detalle_guias.0.comision', fn ($c) => in_array($c, [10, 15], true));

        // Pendiente queda solo la guía vieja de Tienda Sur.
        $this->como($caja)->getJson("{$l}/pendientes")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.total_cobrado', 150);
        $this->como($caja)->getJson("{$l}?estado=PAGADA")->assertOk()->assertJsonPath('meta.total', 1);
        $this->como($caja)->getJson("{$l}?cliente_id={$otra}")->assertOk()->assertJsonPath('data.0.estado', 'BORRADOR');

        $this->como($this->token('ope@sa-liq.test'))->getJson($l)->assertForbidden();
    }
}
