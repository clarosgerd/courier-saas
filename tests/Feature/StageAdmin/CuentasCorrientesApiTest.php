<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\LiquidacionCod;

/** StageADMIN · ADM-12 Cuentas corrientes y cortes. */
class CuentasCorrientesApiTest extends StageAdminTestCase
{
    public function test_estado_abonos_ajustes_corte_mensual_y_compensacion(): void
    {
        $this->aMediodiaEnBolivia();
        $this->empresa('test-sa-cuentas');
        $this->usuario('admin@sa-cc.test');
        $this->usuario('caja@sa-cc.test', 'cajero');
        $this->usuario('ope@sa-cc.test', 'operador');

        [$cliente, $liquidacion, $ajena] = $this->tenant->run(function () {
            $cliente = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Importadora Sol', 'razon_social' => 'Importadora Sol SRL',
                'nit' => '7788', 'canal_alta' => 'ADMIN', 'modalidad_pago' => 'CREDITO', 'limite_credito' => 2000, 'dias_credito' => 30]);
            $otro = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Otro', 'canal_alta' => 'ADMIN']);

            $cargo = function (float $importe, $fecha, $vence) use ($cliente) {
                $guia = (new CreateGuiaAction)->handle([
                    'cliente_id' => $cliente->id, 'sender_name' => 'S', 'sender_phone' => '7', 'sender_address' => 'x',
                    'recipient_name' => 'D', 'recipient_phone' => '7', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                ]);
                CuentaCorrienteMov::create(['cliente_id' => $cliente->id, 'tipo' => 'CARGO', 'guia_id' => $guia->id, 'importe' => $importe,
                    'fecha' => $fecha, 'vence_en' => $vence->toDateString(), 'descripcion' => "Guía {$guia->numero}"]);
            };
            $cargo(80, now()->subDays(60), now()->subDays(30));   // mes anterior, vencido hace 30 días
            $cargo(100, now(), now()->addDays(30));
            $cargo(150, now(), now()->addDays(30));

            return [
                $cliente->id,
                LiquidacionCod::create(['cliente_id' => $cliente->id, 'desde' => now()->subWeek(), 'hasta' => now(), 'total_cobrado' => 100, 'comision' => 0, 'estado' => 'APROBADA'])->id,
                LiquidacionCod::create(['cliente_id' => $otro->id, 'desde' => now()->subWeek(), 'hasta' => now(), 'total_cobrado' => 10, 'estado' => 'APROBADA'])->id,
            ];
        });
        tenancy()->end();
        $caja = $this->token('caja@sa-cc.test');
        $cc = "{$this->base}/cuentas-corrientes";

        $this->como($caja)->getJson("{$cc}?con_deuda=1")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.saldo', 330)
            ->assertJsonPath('data.0.vencido', 80)
            ->assertJsonPath('data.0.dias_mora', 30)
            ->assertJsonPath('data.0.disponible', 1670)
            ->assertJsonPath('meta.clientes_en_mora', 1);

        // Abono de 50 (cubre parte de lo vencido); la referencia no se repite.
        $this->como($caja)->postJson("{$cc}/{$cliente}/abonos", ['importe' => 50, 'medio' => 'TRANSFERENCIA', 'referencia' => 'TR-1'])->assertCreated()
            ->assertJsonPath('data.saldo', 280)->assertJsonPath('data.vencido', 30)->assertJsonPath('data.dias_mora', 30)
            ->assertJsonPath('data.ultimo_pago', fn ($v) => $v !== null);
        $this->como($caja)->postJson("{$cc}/{$cliente}/abonos", ['importe' => 10, 'medio' => 'TRANSFERENCIA', 'referencia' => 'TR-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('referencia');

        $this->como($caja)->postJson("{$cc}/{$cliente}/ajustes", ['importe' => 0, 'descripcion' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('importe');
        $this->como($caja)->postJson("{$cc}/{$cliente}/ajustes", ['importe' => -10])->assertUnprocessable()->assertJsonValidationErrors('descripcion');
        $this->como($caja)->postJson("{$cc}/{$cliente}/ajustes", ['importe' => -10, 'descripcion' => 'Descuento por demora'])->assertCreated()
            ->assertJsonPath('data.saldo', 270);

        // Detalle con saldo acumulado; desde hoy arranca del saldo anterior (los 80 del mes pasado).
        $this->como($caja)->getJson("{$cc}/{$cliente}")->assertOk()
            ->assertJsonCount(5, 'data.movimientos')->assertJsonPath('data.movimientos.4.saldo', 270)->assertJsonPath('data.movimientos.0.cargo', 80);
        $this->como($caja)->getJson("{$cc}/{$cliente}?desde=".now()->toDateString())->assertOk()
            ->assertJsonPath('data.saldo_inicial', 80)->assertJsonCount(4, 'data.movimientos')->assertJsonPath('data.movimientos.3.saldo', 270);

        // Corte del mes: una factura agrupada con las 2 guías del mes (no la del mes anterior).
        $periodo = now()->format('Y-m');
        $this->como($caja)->getJson("{$cc}/cortes/previsualizar?periodo={$periodo}")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonCount(2, 'data.0.guias')->assertJsonPath('data.0.total', 250);
        $this->como($caja)->postJson("{$cc}/cortes", ['periodo' => now()->addMonth()->format('Y-m')])->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->como($caja)->postJson("{$cc}/cortes", ['periodo' => $periodo])->assertCreated()
            ->assertJsonPath('data.0.importe', 250)->assertJsonPath('data.0.guias', 2)->assertJsonPath('data.0.estado', 'EMITIDA');
        $this->como($caja)->postJson("{$cc}/cortes", ['periodo' => $periodo])->assertUnprocessable();
        $this->como($caja)->getJson("{$cc}/cortes?periodo={$periodo}")->assertOk()->assertJsonCount(1, 'data');

        $venceCorte = now()->endOfMonth()->addDays(30)->toDateString();
        $this->assertSame(2, $this->tenant->run(fn () => CuentaCorrienteMov::where('cliente_id', $cliente)->whereNotNull('factura_id')
            ->whereDate('vence_en', $venceCorte)->count()));
        tenancy()->end();

        // Compensar la liquidación COD aprobada: abona 100 y la deja pagada.
        $this->como($caja)->postJson("{$cc}/{$cliente}/compensaciones", ['liquidacion_id' => $ajena])->assertUnprocessable()->assertJsonValidationErrors('liquidacion_id');
        $this->como($caja)->postJson("{$cc}/{$cliente}/compensaciones", ['liquidacion_id' => $liquidacion])->assertCreated()->assertJsonPath('data.saldo', 170);
        $this->como($caja)->postJson("{$cc}/{$cliente}/compensaciones", ['liquidacion_id' => $liquidacion])->assertUnprocessable();
        $this->como($caja)->getJson("{$this->base}/liquidaciones-cod/{$liquidacion}")->assertOk()
            ->assertJsonPath('data.estado', 'PAGADA')->assertJsonPath('data.medio_pago', 'COMPENSACION');

        $this->como($this->token('ope@sa-cc.test'))->getJson($cc)->assertForbidden();
    }
}
