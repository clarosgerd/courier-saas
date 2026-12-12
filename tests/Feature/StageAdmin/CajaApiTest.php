<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Arqueo;
use App\Models\Branch;
use App\Models\Jornada;
use App\Models\Pago;

/** StageADMIN · ADM-11 Caja y arqueos: vista del día, arquear, confirmar/registrar diferencia y conciliar QR. */
class CajaApiTest extends StageAdminTestCase
{
    public function test_vista_del_dia_arqueos_y_conciliacion_qr(): void
    {
        $this->aMediodiaEnBolivia();
        $this->empresa('test-sa-caja');
        $this->usuario('caja@sa-caja.test', 'cajero');
        $this->usuario('ope@sa-caja.test', 'operador');
        $ana = $this->usuario('ana@sa-caja.test', 'mensajero');
        $beto = $this->usuario('beto@sa-caja.test', 'mensajero');

        [$sucursal, $jAna, $arqueoBeto, $arqueoMostrador, $qr] = $this->tenant->run(function () use ($ana, $beto) {
            $s = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x']);
            $hoy = now()->toDateString();
            $cobro = fn (int $jornada, float $monto, int $user) => Pago::create(['concepto' => 'COD', 'medio' => 'EFECTIVO', 'importe' => $monto,
                'estado' => 'CONFIRMADO', 'cobrado_por' => $user, 'jornada_id' => $jornada, 'sucursal_id' => $s->id, 'pagado_en' => now()]);

            // Ana: jornada abierta con Bs 300 cobrados en efectivo, todavía sin cerrar.
            $jAna = Jornada::create(['user_id' => $ana, 'sucursal_id' => $s->id, 'fecha' => $hoy, 'estado' => 'ABIERTA']);
            $cobro($jAna->id, 200, $ana);
            $cobro($jAna->id, 100, $ana);

            // Beto: declaró desde la app Bs 140 de 150.
            $jBeto = Jornada::create(['user_id' => $beto, 'sucursal_id' => $s->id, 'fecha' => $hoy, 'estado' => 'CERRADA']);
            $cobro($jBeto->id, 150, $beto);
            $aBeto = Arqueo::create(['sucursal_id' => $s->id, 'jornada_id' => $jBeto->id, 'responsable_id' => $beto,
                'importe_esperado' => 150, 'importe_entregado' => 140, 'estado' => 'DECLARADO', 'declarado_en' => now()]);

            // Cierre de mostrador declarado y un pago QR sin conciliar.
            $aMostrador = Arqueo::create(['sucursal_id' => $s->id, 'responsable_id' => $ana, 'importe_esperado' => 80,
                'importe_entregado' => 80, 'estado' => 'DECLARADO', 'declarado_en' => now(), 'realizado_en' => now()]);
            $qr = Pago::create(['concepto' => 'FLETE', 'medio' => 'QR', 'importe' => 45, 'estado' => 'CONFIRMADO',
                'referencia_externa' => 'BNB-7788', 'sucursal_id' => $s->id, 'pagado_en' => now()]);

            return [$s->id, $jAna->id, $aBeto->id, $aMostrador->id, $qr->id];
        });
        tenancy()->end();
        $caja = $this->token('caja@sa-caja.test');
        $c = "{$this->base}/caja";

        $this->como($caja)->getJson("{$c}/dia?sucursal_id={$sucursal}")->assertOk()
            ->assertJsonCount(2, 'data.jornadas')
            ->assertJsonPath('data.jornadas.0.mensajero', 'Ana')
            ->assertJsonPath('data.jornadas.0.esperado', 300)
            ->assertJsonPath('data.jornadas.0.arqueo', null)
            ->assertJsonPath('data.jornadas.1.diferencia', -10)
            ->assertJsonCount(1, 'data.cierres_mostrador')
            ->assertJsonPath('data.pagos_qr.0.referencia', 'BNB-7788')
            ->assertJsonPath('data.pagos_qr.0.conciliado', false)
            ->assertJsonPath('data.pendientes_de_confirmar', 2)
            ->assertJsonPath('data.totales.qr_sin_conciliar', 1);
        $this->como($caja)->getJson("{$c}/bandeja")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.origen', 'MENSAJERO')->assertJsonPath('data.1.origen', 'MOSTRADOR');

        // Arquear a Ana en caja: el conteo por denominación tiene que sumar el monto.
        $this->como($caja)->postJson("{$c}/jornadas/{$jAna}/arquear", ['importe_entregado' => 300, 'denominaciones' => ['200' => 1, '50' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('denominaciones');
        $this->como($caja)->postJson("{$c}/jornadas/{$jAna}/arquear", ['importe_entregado' => 300, 'denominaciones' => ['3' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors('denominaciones');
        $this->como($caja)->postJson("{$c}/jornadas/{$jAna}/arquear", ['importe_entregado' => 300, 'denominaciones' => ['200' => 1, '50' => 1, '20' => 2, '10' => 1]])
            ->assertCreated()->assertJsonPath('data.estado', 'CONFIRMADO')->assertJsonPath('data.diferencia', 0);
        $this->assertSame('CUADRADA', $this->tenant->run(fn () => Jornada::find($jAna)->estado));
        tenancy()->end();

        // Beto: el cajero cuenta Bs 150 (no 140) → queda la diferencia corregida y anotada.
        $this->como($caja)->postJson("{$c}/arqueos/{$arqueoBeto}/confirmar", ['importe_contado' => 150, 'observaciones' => 'Faltaba un billete en otro sobre'])
            ->assertOk()->assertJsonPath('data.estado', 'CONFIRMADO')->assertJsonPath('data.diferencia', 0)
            ->assertJsonPath('data.observaciones', fn ($o) => str_contains($o, 'Declarado Bs 140,00'));
        $this->como($caja)->postJson("{$c}/arqueos/{$arqueoMostrador}/confirmar")->assertOk()->assertJsonPath('data.estado', 'CONFIRMADO');
        $this->como($caja)->postJson("{$c}/arqueos/{$arqueoMostrador}/confirmar")->assertUnprocessable();

        // QR: rechazar exige motivo; conciliar deja quién y cuándo; no se concilia dos veces.
        $this->como($caja)->postJson("{$c}/pagos/{$qr}/conciliar", ['resultado' => 'RECHAZADO'])->assertUnprocessable()->assertJsonValidationErrors('observaciones');
        $this->como($caja)->postJson("{$c}/pagos/{$qr}/conciliar", ['resultado' => 'CONCILIADO'])->assertOk()->assertJsonPath('data.conciliado_por', 'Caja');
        $this->como($caja)->postJson("{$c}/pagos/{$qr}/conciliar", ['resultado' => 'CONCILIADO'])->assertUnprocessable();

        $this->como($caja)->getJson("{$c}/dia?sucursal_id={$sucursal}")->assertOk()
            ->assertJsonPath('data.pendientes_de_confirmar', 0)
            ->assertJsonPath('data.totales.diferencia', 0)
            ->assertJsonPath('data.totales.efectivo_entregado', 530)
            ->assertJsonPath('data.totales.qr_sin_conciliar', 0);

        $this->como($this->token('ope@sa-caja.test'))->getJson("{$c}/dia?sucursal_id={$sucursal}")->assertForbidden();
    }
}
