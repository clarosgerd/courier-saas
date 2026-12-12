<?php

namespace Tests\Feature\StageCli;

use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Pago;

/** StageCLI · CLI-15 Pagos, facturas y estado de cuenta. */
class CuentaTest extends StageCliTestCase
{
    use PreparaEnvios;

    /** Volver a entrar (la sesión dura 12 horas) con carnet y celular. */
    private function ingresar(string $carnet = '6543210', string $celular = '71234567'): string
    {
        $s = $this->postJson("{$this->base}/cli/acceso/codigo", ['tipo' => 'PERSONA', 'carnet' => $carnet, 'celular' => $celular])->assertOk()->json('solicitud');

        return $this->postJson("{$this->base}/cli/acceso", ['solicitud' => $s, 'codigo' => $this->ultimoCodigo()])->assertOk()->json('token');
    }

    public function test_pagos_y_facturas_de_un_cliente_de_contado(): void
    {
        $this->preparar('test-cli-pagos');
        $guia = $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio())->assertCreated();
        $this->como($this->token)->postJson("{$this->base}/cli/pagos-qr/{$guia->json('data.qr.codigo')}/simular-pago")->assertOk();

        $this->como($this->token)->getJson("{$this->base}/cli/pagos")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.concepto', 'FLETE')->assertJsonPath('data.0.medio', 'QR')->assertJsonPath('data.0.importe', 40)
            ->assertJsonPath('data.0.guia.id', $guia->json('data.guia.id'));
        $factura = $this->como($this->token)->getJson("{$this->base}/cli/facturas")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.importe', 40)->assertJsonPath('data.0.guias', 1)->json('data.0.id');

        // PDF: el que arma la plataforma (enlace firmado, se abre sin token); el del facturador si dio uno.
        $this->tenant->run(fn () => Factura::query()->update(['erp_url_pdf' => null]));
        tenancy()->end();
        $this->como($this->token)->getJson("{$this->base}/cli/facturas")->assertJsonPath('data.0.tiene_pdf', true);
        $url = $this->como($this->token)->getJson("{$this->base}/cli/facturas/{$factura}/pdf")->assertOk()->json('data.url');
        $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->tenant->run(fn () => Factura::query()->update(['estado' => 'PENDIENTE']));
        tenancy()->end();
        $this->como($this->token)->getJson("{$this->base}/cli/facturas/{$factura}/pdf")->assertNotFound();
        $this->tenant->run(fn () => Factura::query()->update(['estado' => 'EMITIDA']));
        tenancy()->end();
        $this->tenant->run(fn () => Factura::query()->update(['erp_url_pdf' => 'https://erp.example/f/1.pdf']));
        tenancy()->end();
        $this->como($this->token)->get("{$this->base}/cli/facturas/{$factura}/pdf")->assertRedirect('https://erp.example/f/1.pdf');
        // La app lo pide como JSON y lo abre en otra pestaña.
        $this->como($this->token)->getJson("{$this->base}/cli/facturas/{$factura}/pdf")->assertOk()->assertJsonPath('data.url', 'https://erp.example/f/1.pdf');

        // Verificar el NIT antes de pagar: sin ERPbo activo no se puede (se sigue igual); mal escrito, inválido.
        $this->como($this->token)->postJson("{$this->base}/cli/facturas/verificar-nit", ['nit' => '1020304050'])->assertOk()->assertJsonPath('data.estado', 'NO_DISPONIBLE');
        $this->como($this->token)->postJson("{$this->base}/cli/facturas/verificar-nit", ['nit' => 'ABC'])->assertOk()->assertJsonPath('data.estado', 'INVALIDO');

        // Sin crédito no hay estado de cuenta. Otro cliente no ve nada ajeno.
        $this->como($this->token)->getJson("{$this->base}/cli/estado-cuenta")->assertForbidden()->assertJsonPath('codigo', 'SIN_CREDITO');
        $this->travel(46)->seconds();
        $otro = $this->registrarPersona('7777777', '70000001');
        $this->como($otro)->getJson("{$this->base}/cli/pagos")->assertJsonCount(0, 'data');
        $this->como($otro)->getJson("{$this->base}/cli/facturas/{$factura}/pdf")->assertNotFound();
    }

    public function test_estado_de_cuenta_vencido_y_pago_de_saldo_con_qr(): void
    {
        $this->preparar('test-cli-estado-cuenta');
        $this->tenant->run(fn () => Cliente::query()->update(['modalidad_pago' => 'CREDITO', 'limite_credito' => 500, 'dias_credito' => 30]));
        tenancy()->end();
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['pago' => ['medio' => 'CREDITO']]))->assertCreated();
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['pago' => ['medio' => 'CREDITO']]))->assertCreated();

        $e = "{$this->base}/cli/estado-cuenta";
        $this->como($this->token)->getJson($e)->assertOk()->assertJsonPath('data.saldo', 80)->assertJsonPath('data.vencido', 0)
            ->assertJsonPath('data.linea', 500)->assertJsonPath('data.disponible', 420)
            ->assertJsonCount(2, 'data.movimientos')->assertJsonPath('data.movimientos.1.saldo', 80);

        // A los 35 días los cargos vencieron: el inicio avisa y el estado de cuenta lo muestra.
        $this->travel(35)->days();
        $t = $this->ingresar();
        $this->como($t)->getJson($e)->assertJsonPath('data.vencido', 80)->assertJsonPath('data.dias_mora', fn ($d) => $d >= 4);
        $this->como($t)->getJson("{$this->base}/cli/inicio")->assertJsonPath('data.credito.bloqueado', true)->assertJsonPath('data.credito.vencido', 80);

        // Pagar una parte del saldo con QR: al confirmarse, abona la cuenta corriente.
        $this->como($t)->postJson("{$e}/qr", ['importe' => 500])->assertUnprocessable()->assertJsonValidationErrors('importe');
        $qr = $this->como($t)->postJson("{$e}/qr", ['importe' => 50])->assertCreated()->assertJsonPath('data.monto', 50)->json('data.codigo');
        $this->como($t)->getJson($e)->assertJsonPath('data.qr_pendiente.codigo', $qr);
        $this->como($t)->postJson("{$this->base}/cli/pagos-qr/{$qr}/simular-pago")->assertOk()->assertJsonPath('data.estado', 'PAGADO');
        $this->como($t)->getJson("{$e}/qr")->assertJsonPath('data.estado', 'PAGADO');
        $this->como($t)->getJson($e)->assertJsonPath('data.saldo', 30)->assertJsonPath('data.vencido', 30)
            ->assertJsonPath('data.movimientos.2.abono', 50)->assertJsonPath('data.qr_pendiente', null);
        $this->tenant->run(function () {
            $this->assertSame('ABONO_CC', Pago::where('concepto', 'ABONO_CC')->value('concepto'));
            $this->assertSame(1, CuentaCorrienteMov::where('tipo', 'ABONO')->whereNotNull('pago_id')->count());
        });
        tenancy()->end();

        // El resto (por defecto, todo el saldo).
        $qr2 = $this->como($t)->postJson("{$e}/qr")->assertCreated()->assertJsonPath('data.monto', 30)->json('data.codigo');
        $this->como($t)->postJson("{$this->base}/cli/pagos-qr/{$qr2}/simular-pago")->assertOk();
        $this->como($t)->getJson($e)->assertJsonPath('data.saldo', 0)->assertJsonPath('data.vencido', 0);
        $this->como($t)->postJson("{$e}/qr")->assertUnprocessable();
        $this->como($t)->getJson("{$this->base}/cli/pagos")->assertJsonCount(2, 'data')->assertJsonPath('data.0.concepto', 'ABONO_CC');
    }
}
