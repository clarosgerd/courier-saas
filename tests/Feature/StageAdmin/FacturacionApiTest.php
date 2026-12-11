<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\EnviarFacturaErp;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorNoDisponible;
use App\Support\Facturacion\FacturadorSimulado;
use App\Support\Facturacion\ResultadoFacturacion;

/** StageADMIN · ADM-13 Facturación: se factura el flete cobrado, cola con reintentos, rechazo, anulación. */
class FacturacionApiTest extends StageAdminTestCase
{
    public function test_facturas_del_mostrador_errores_de_erpbo_rechazo_y_anulacion(): void
    {
        $this->empresa('test-sa-facturas');
        $ope = $this->usuario('ope@sa-fac.test', 'operador');
        $this->usuario('caja@sa-fac.test', 'cajero');
        [$cliente, $servicio, $destino] = $this->tenant->run(function () use ($ope) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            User::find($ope)->sucursales()->sync([$scz->id]);
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'G', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 50, 'importe_kg_adicional' => 0]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Lucía Rojas', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '4455667', 'canal_alta' => 'ADMIN']);

            return [$cliente->id, $servicio->id, $lpb->id];
        });
        tenancy()->end();
        $tOpe = $this->token('ope@sa-fac.test');
        $tCaja = $this->token('caja@sa-fac.test');

        $admitir = fn (array $extra = []) => $this->como($tOpe)->postJson("{$this->base}/mostrador/admisiones", array_merge([
            'cliente_id' => $cliente, 'servicio_id' => $servicio, 'ciudad_destino_id' => $destino,
            'destinatario' => ['nombre' => 'Pedro', 'celular' => '7654321', 'direccion' => 'Calle 1'],
            'pieza' => ['peso_kg' => 1], 'modalidad_pago' => 'PREPAGO', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50],
        ], $extra))->assertCreated();

        // Contado: el flete se factura solo, con los datos indicados o los del cliente.
        $admitir(['factura' => ['nit_ci' => '1020304', 'razon_social' => 'Rojas SRL']])
            ->assertJsonPath('data.factura.estado', 'EMITIDA')
            ->assertJsonPath('data.factura.numero', 'SIM-1')
            ->assertJsonPath('data.factura.razon_social', 'Rojas SRL')
            ->assertJsonPath('data.factura.importe', 50);
        $admitir()->assertJsonPath('data.factura.nit_ci', '4455667')->assertJsonPath('data.factura.razon_social', 'Lucía Rojas');
        // Por cobrar: no se cobra ni se factura al admitir.
        $admitir(['modalidad_pago' => 'COLLECT', 'cobro' => null])->assertJsonPath('data.factura', null);

        $f = "{$this->base}/facturas";
        $this->como($tCaja)->getJson($f)->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.facturador', 'simulado')
            ->assertJsonPath('meta.erp_con_problemas', false);

        // ERPbo caído: queda PENDIENTE con el error a la vista (la cola reintenta).
        $caida = $this->facturaPendiente($cliente);
        $this->enviarCon($caida, new class extends FacturadorSimulado
        {
            public function emitir(Factura $factura): ResultadoFacturacion
            {
                throw new FacturadorNoDisponible('timeout');
            }
        });
        $this->como($tCaja)->getJson("{$f}?estado=PENDIENTE")->assertOk()
            ->assertJsonPath('data.0.ultimo_error', 'ERPbo no responde: timeout')
            ->assertJsonPath('data.0.intentos', 1)
            ->assertJsonPath('meta.erp_con_problemas', true);

        // Rechazada por NIT inválido: se corrige y se reintenta (con ERPbo de vuelta).
        $this->enviarCon($caida, new class extends FacturadorSimulado
        {
            public function emitir(Factura $factura): ResultadoFacturacion
            {
                return ResultadoFacturacion::rechazada('NIT inexistente', ['codigo' => 'NIT_INVALIDO']);
            }
        });
        $this->como($tCaja)->getJson("{$f}/{$caida}")->assertOk()
            ->assertJsonPath('data.estado', 'RECHAZADA')->assertJsonPath('data.erp_respuesta.codigo', 'NIT_INVALIDO');
        $this->como($tCaja)->patchJson("{$f}/{$caida}", ['nit_ci' => '1020304'])->assertOk();
        $this->como($tCaja)->postJson("{$f}/{$caida}/reintentar")->assertStatus(202);
        $this->como($tCaja)->getJson("{$f}/{$caida}")->assertOk()
            ->assertJsonPath('data.estado', 'EMITIDA')->assertJsonPath('data.nit_ci', '1020304')->assertJsonPath('data.ultimo_error', null);
        $this->como($tCaja)->postJson("{$f}/{$caida}/reintentar")->assertUnprocessable();
        $this->como($tCaja)->patchJson("{$f}/{$caida}", ['nit_ci' => '9'])->assertUnprocessable();

        // Anular: exige motivo; una vez anulada no se vuelve a anular. El PDF sigue disponible (con el sello ANULADA).
        $this->como($tCaja)->postJson("{$f}/{$caida}/anular")->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($tCaja)->postJson("{$f}/{$caida}/anular", ['motivo' => 'Error en el monto'])->assertOk()
            ->assertJsonPath('data.estado', 'ANULADA')->assertJsonPath('data.motivo_anulacion', 'Error en el monto');
        $this->como($tCaja)->postJson("{$f}/{$caida}/anular", ['motivo' => 'otra vez'])->assertUnprocessable();
        $this->como($tCaja)->get("{$f}/{$caida}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('/documentos/facturas/', $this->como($tCaja)->getJson("{$f}/{$caida}")->assertOk()->json('data.url_pdf'));
        // Si el facturador dio su propio PDF, el detalle trae esa URL para que el panel la abra directo.
        $this->tenant->run(fn () => Factura::whereKey($caida)->update(['erp_url_pdf' => 'https://erp.test/f/1.pdf']));
        tenancy()->end();
        $this->como($tCaja)->getJson("{$f}/{$caida}")->assertOk()->assertJsonPath('data.url_pdf', 'https://erp.test/f/1.pdf');

        $this->como($tOpe)->getJson($f)->assertForbidden();
    }

    private function facturaPendiente(int $cliente): int
    {
        $id = $this->tenant->run(fn () => Factura::create(['cliente_id' => $cliente, 'nit_ci' => '0', 'razon_social' => 'S/N',
            'tipo' => 'INDIVIDUAL', 'importe_total' => 30])->id);
        tenancy()->end();

        return $id;
    }

    /** Corre el job con un facturador dado (la cola real reintentaría; acá se ve el estado que deja). */
    private function enviarCon(int $facturaId, FacturadorElectronico $facturador): void
    {
        $this->tenant->run(function () use ($facturaId, $facturador) {
            try {
                (new EnviarFacturaErp($facturaId))->handle($facturador);
            } catch (FacturadorNoDisponible) {
                // esperado: la cola lo reintentaría
            }
        });
        tenancy()->end();
    }
}
