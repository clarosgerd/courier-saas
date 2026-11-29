<?php

namespace Tests\Feature\StageCli;

use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Servicio;
use App\Models\TarifaSeguro;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** StageCLI · mejoras: tope de peso por pieza del servicio, seguro y pago QR en la carga masiva. */
class MejorasTest extends StageCliTestCase
{
    use PreparaEnvios;

    private const TITULOS = ['Destinatario *', 'Celular *', 'CI destinatario', 'Ciudad destino *', 'Dirección', 'Zona o barrio', 'Referencia', 'Latitud', 'Longitud',
        'Retira en sucursal', 'Servicio', 'Embalaje', 'Piezas', 'Peso por pieza (kg) *', 'Largo (cm)', 'Ancho (cm)', 'Alto (cm)', 'Contenido', 'Contra entrega (Bs)', 'Nº de pedido',
        'Valor asegurado (Bs)', 'Seguro: categoría'];

    private function excel(array $filas): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'carga').'.xlsx';
        $w = new Writer;
        $w->openToFile($ruta);
        $w->addRow(Row::fromValues(self::TITULOS));
        foreach ($filas as $f) {
            $w->addRow(Row::fromValues($f));
        }
        $w->close();

        return new UploadedFile($ruta, 'pedidos.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_mas_de_70_kg_pide_otro_servicio(): void
    {
        $this->preparar('test-cli-tope-peso');
        $this->tenant->run(fn () => Servicio::whereKey($this->exp)->update(['peso_max_pieza_kg' => 70]));
        tenancy()->end();
        $pesada = ['piezas' => [['tipo_embalaje' => 'CAJA', 'peso_kg' => 80, 'largo_cm' => 60, 'ancho_cm' => 40, 'alto_cm' => 40]]];

        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio($pesada))->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'Más de 70 kg: elige el servicio Estándar.');
        $this->como($this->token)->postJson("{$this->base}/cli/envios", $this->envio(['servicio_id' => $this->std] + $pesada))->assertCreated();
    }

    public function test_carga_masiva_con_seguro_y_un_solo_qr(): void
    {
        $this->preparar('test-cli-carga-qr');
        $this->tenant->run(fn () => TarifaSeguro::create(['categoria' => 'FRAGIL', 'tasa' => 0.02, 'prima_minima' => 5]));
        tenancy()->end();
        $c = "{$this->base}/cli/cargas-masivas";
        $fila = fn ($n, $ci = '', $valor = '', $cat = '', $contenido = '') => [$n, '76543298', $ci, 'La Paz', 'Av. Arce', '', 'Torre Sol', -16.51, -68.12, '', 'EXP', '', 1, 1, '', '', '',
            $contenido, '', '', $valor, $cat];

        $id = $this->como($this->token)->post($c, ['archivo' => $this->excel([
            $fila('Asegurada', '7845123', 500, 'FRAGIL', 'Vajilla'),
            $fila('SinCI', '', 500, 'FRAGIL', 'Vajilla'),
            $fila('Electronico', '7845123', 900, 'ELECTRONICO', 'Celular'),
            $fila('Normal'),
        ]), 'sucursal_origen_id' => $this->scz], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.filas.0.estado', 'VALIDA')->assertJsonPath('data.filas.0.total', 50) // Bs 40 + seguro 2 % de 500
            ->assertJsonPath('data.filas.1.mensajes.0.campo', 'ci')->assertJsonPath('data.filas.2.mensajes.0.campo', 'seguro_categoria')
            ->assertJsonPath('data.resumen.aseguradas', 1)->json('data.id');
        foreach ($this->como($this->token)->getJson("{$c}/{$id}?solo_errores=1")->json('data.filas') as $f) {
            $this->como($this->token)->deleteJson("{$c}/{$id}/filas/{$f['id']}")->assertOk();
        }

        // Con filas aseguradas hace falta la declaración; pago QR de toda la carga.
        $this->como($this->token)->postJson("{$c}/{$id}/confirmar", ['pago' => 'QR'])->assertUnprocessable()->assertJsonValidationErrors('declaracion_seguro');
        $this->como($this->token)->postJson("{$c}/{$id}/confirmar", ['pago' => 'QR', 'declaracion_seguro' => true, 'factura' => ['nit_ci' => '6543210', 'razon_social' => 'QUISPE']])
            ->assertStatus(202);
        $this->como($this->token)->getJson("{$c}/{$id}")->assertJsonPath('data.progreso.creadas', 2);
        $qr = $this->como($this->token)->postJson("{$c}/{$id}/qr")->assertCreated()->assertJsonPath('data.monto', 90)->assertJsonPath('data.guias', 2)
            ->assertJsonPath('data.estado', 'ESPERANDO')->json('data.codigo');
        $this->como($this->token)->postJson("{$this->base}/cli/pagos-qr/{$qr}/simular-pago")->assertOk()->assertJsonPath('data.estado', 'PAGADO');
        $this->como($this->token)->getJson("{$c}/{$id}/qr")->assertOk()->assertJsonPath('data.estado', 'PAGADO')->assertJsonPath('data.pendiente', 0);
        $this->como($this->token)->postJson("{$c}/{$id}/qr")->assertUnprocessable();

        $this->tenant->run(function () {
            $this->assertSame(2, Pago::where('concepto', 'FLETE')->where('medio', 'QR')->where('estado', 'CONFIRMADO')->count());
            $f = Factura::where('tipo', 'AGRUPADA')->first();
            $this->assertSame(['6543210', 90.0, 2], [$f->nit_ci, (float) $f->importe_total, $f->guias()->count()]);
            $this->assertTrue(Guia::where('asegurado', true)->exists());
        });
        tenancy()->end();
    }
}
