<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Mail\ReporteAdjunto;
use App\Models\Pago;
use App\Models\ReporteProgramado;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use OpenSpout\Reader\XLSX\Reader;

/** StageADMIN · ADM-17 Reportes: catálogo, vista previa, Excel/PDF y envíos programados. */
class ReportesApiTest extends StageAdminTestCase
{
    public function test_catalogo_vista_previa_exportar_y_programados(): void
    {
        $this->aMediodiaEnBolivia();
        $this->empresa('test-sa-reportes');
        $this->usuario('admin@sa-rep.test');
        $this->usuario('caja@sa-rep.test', 'cajero');

        $this->tenant->run(function () {
            $guia = function (string $remitente, string $tel, float $importe, string $modalidad) {
                $g = (new CreateGuiaAction)->handle([
                    'sender_name' => $remitente, 'sender_phone' => $tel, 'sender_address' => 'x', 'recipient_name' => 'D', 'recipient_phone' => '7',
                    'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                ]);
                DB::table('guia')->where('id', $g->id)->update(['importe_total' => $importe, 'modalidad_pago' => $modalidad, 'created_at' => now()->subDays(2)]);

                return $g;
            };
            $a = $guia('Tienda Sur', '70000001', 100, 'PREPAGO');
            $guia('Tienda Sur', '70000001', 60, 'CREDITO');
            $guia('Bazar Norte', '70000002', 40, 'COLLECT');

            Pago::create(['cliente_id' => $a->cliente_id, 'guia_id' => $a->id, 'concepto' => 'FLETE', 'medio' => 'EFECTIVO', 'importe' => 100, 'estado' => 'CONFIRMADO', 'pagado_en' => now()->subDays(2)]);
            Pago::create(['cliente_id' => $a->cliente_id, 'concepto' => 'ABONO_CC', 'medio' => 'QR', 'importe' => 60, 'estado' => 'CONFIRMADO', 'referencia_externa' => 'QR-9', 'pagado_en' => now()->subDay()]);
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-rep.test');
        $r = "{$this->base}/admin/reportes";

        $catalogo = $this->como($admin)->getJson($r)->assertOk()->assertJsonCount(6, 'data')->json('data');

        // Todos los reportes responden la vista previa.
        foreach ($catalogo as $item) {
            $this->como($admin)->getJson("{$r}/{$item['clave']}")->assertOk()->assertJsonPath('data.reporte', $item['nombre']);
        }

        $this->como($admin)->getJson("{$r}/envios-periodo")->assertOk()
            ->assertJsonCount(3, 'data.filas')->assertJsonPath('data.resumen.envios', 3)->assertJsonPath('data.resumen.total', 200);
        $this->como($admin)->getJson("{$r}/ventas-por-cliente")->assertOk()
            ->assertJsonPath('data.filas.0.cliente', 'Tienda Sur')->assertJsonPath('data.filas.0.contado', 100)
            ->assertJsonPath('data.filas.0.credito', 60)->assertJsonPath('data.filas.0.total', 160)->assertJsonPath('data.filas.1.por_cobrar', 40);
        $this->como($admin)->getJson("{$r}/cobros-por-medio")->assertOk()
            ->assertJsonCount(2, 'data.filas')->assertJsonPath('data.resumen.por_medio.0.medio', 'EFECTIVO')->assertJsonPath('data.filas.1.conciliado', 'No');
        $this->como($admin)->getJson("{$r}/envios-periodo?desde=2020-01-01&hasta=2020-01-31")->assertOk()->assertJsonCount(0, 'data.filas');
        $this->como($admin)->getJson("{$r}/inventado")->assertNotFound();

        // Excel: encabezado + 3 filas, leído de vuelta con OpenSpout.
        $xlsx = $this->como($admin)->get("{$r}/envios-periodo/exportar?formato=xlsx")->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $lector = new Reader;
        $lector->open($xlsx->baseResponse->getFile()->getPathname());
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
        }
        $lector->close();
        $this->assertCount(4, $filas);
        $this->assertSame('Guía', $filas[0][0]);

        $pdf = $this->como($admin)->get("{$r}/productividad-mensajero/exportar?formato=pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', file_get_contents($pdf->baseResponse->getFile()->getPathname()));

        // Programados: validaciones, enviar ahora y el comando diario.
        $p = "{$r}/programados";
        $this->como($admin)->postJson($p, ['reporte' => 'ventas-por-cliente', 'frecuencia' => 'SEMANAL', 'destinatarios' => ['gerencia@x.test']])
            ->assertUnprocessable()->assertJsonValidationErrors('dia');
        $this->como($admin)->postJson($p, ['reporte' => 'ventas-por-cliente', 'frecuencia' => 'DIARIA', 'dia' => 3, 'destinatarios' => ['gerencia@x.test']])
            ->assertUnprocessable()->assertJsonValidationErrors('dia');
        $this->como($admin)->postJson($p, ['reporte' => 'nada', 'frecuencia' => 'DIARIA', 'destinatarios' => ['no-es-correo']])
            ->assertUnprocessable()->assertJsonValidationErrors(['reporte', 'destinatarios.0']);

        $mensual = $this->como($admin)->postJson($p, ['reporte' => 'ventas-por-cliente', 'frecuencia' => 'MENSUAL', 'dia' => 5, 'destinatarios' => ['gerencia@x.test'], 'filtros' => ['desde' => '2000-01-01']])
            ->assertCreated()
            ->assertJsonPath('data.periodo_proximo_envio.desde', now()->subMonthNoOverflow()->startOfMonth()->toDateString())
            ->assertJsonPath('data.filtros', [])
            ->json('data.id');
        $this->como($admin)->postJson("{$p}/{$mensual}/enviar")->assertOk()->assertJsonPath('data.enviado', true)
            ->assertJsonPath('data.ultimo_envio_en', fn ($v) => $v !== null);
        Mail::assertSent(ReporteAdjunto::class, fn ($m) => $m->hasTo('gerencia@x.test') && $m->reporte === 'Ventas por cliente');

        $this->como($admin)->postJson($p, ['reporte' => 'cobros-por-medio', 'formato' => 'pdf', 'frecuencia' => 'DIARIA', 'destinatarios' => ['caja@x.test']])->assertCreated();
        $this->tenant->run(fn () => Artisan::call('reportes:enviar-programados'));
        tenancy()->end();
        Mail::assertSent(ReporteAdjunto::class, fn ($m) => $m->hasTo('caja@x.test') && $m->periodo['desde'] === now()->subDay()->toDateString());
        // Mandarlo de nuevo hoy no repite (ya se envió hoy).
        $this->assertFalse($this->tenant->run(fn () => ReporteProgramado::where('reporte', 'cobros-por-medio')->first()->corresponde(today())));
        tenancy()->end();

        $this->como($admin)->deleteJson("{$p}/{$mensual}")->assertOk();
        $this->como($admin)->getJson($p)->assertOk()->assertJsonCount(1, 'data');

        $this->como($this->token('caja@sa-rep.test'))->getJson($r)->assertForbidden();
    }
}
