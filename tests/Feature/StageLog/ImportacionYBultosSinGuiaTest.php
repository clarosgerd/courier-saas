<?php

namespace Tests\Feature\StageLog;

use App\Actions\Mostrador\EntregarEnVentanillaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Excepcion;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Pieza;
use App\Models\RangoNumeracion;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * StageLOG · LOG-20 Importación de manifiestos y LOG-21 Bultos sin guía (flujo R): el Excel de Sucre
 * crea 3 guías (una de talonario); en La Paz llega un bulto sin guía, se retiene con SG-000001,
 * Sucre lo regulariza y se libera; el indicador de registro en origen lo descuenta.
 */
class ImportacionYBultosSinGuiaTest extends StageAdminTestCase
{
    public function test_importacion_de_excel_y_bulto_sin_guia_regularizado(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-importacion');
        $this->usuario('admin@imp.test');
        $this->usuario('desp@imp.test', 'despachador');
        $f = $this->tenant->run(function () {
            $sre = Ciudad::where('codigo', 'SRE')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $suc = Branch::create(['abreviatura' => 'SRE', 'name' => 'Sucre', 'city' => 'Sucre', 'ciudad_id' => $sre->id, 'address' => 'Calle Junín 1', 'tipo' => 'AGENCIA']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $sre->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 30, 'importe_kg_adicional' => 0]);
            RangoNumeracion::create(['tipo' => 'GUIA', 'talonario' => true, 'sucursal_id' => $suc->id, 'desde' => 500, 'hasta' => 549, 'siguiente' => 500, 'activo' => true]);

            return ['sre' => $suc->id, 'lpz' => $lpz->id];
        });
        tenancy()->end();
        $t = $this->token('desp@imp.test');
        $base = "{$this->base}/log";

        // Plantilla y el Excel de Sucre: dos filas bien (una con número de talonario) y una con errores.
        $this->como($t)->get("{$base}/importaciones/plantilla")->assertOk()->assertDownload('plantilla-manifiesto.xlsx');
        $titulos = ['Nº guía (talonario)', 'CI o NIT remitente *', 'Remitente *', 'Celular remitente', 'Destinatario *', 'Celular destinatario *',
            'Dirección', 'Ciudad destino *', 'Servicio', 'Piezas *', 'Peso total (kg) *', 'Tipo de envío', 'Categoría', 'Modalidad de pago',
            'Cobrado en origen (Bs)', 'Medio de cobro'];
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $w = new Writer;
        $w->openToFile($ruta);
        foreach ([$titulos,
            ['', '4455667', 'Rosa Quispe', '72223333', 'Hugo Rojas', '76665555', 'Calle 2', 'LPB', 'STD', 2, 3, 'CAJA_TERRESTRE', '', 'PREPAGO', '30', 'EFECTIVO'],
            ['500', '4455667', 'Rosa Quispe', '72223333', 'Ana Paz', '71110000', '', 'La Paz', '', 1, 1.5, '', '', ''],
            ['', '9988776', 'Luis Mena', '', 'Carla Vaca', 'abc', 'Av. 6', 'XXX', '', 1, 2, '', '', '', '20', ''],
        ] as $fila) {
            $w->addRow(Row::fromValues($fila));
        }
        $w->close();
        $imp = $this->como($t)->post("{$base}/importaciones", ['sucursal_id' => $f['sre'], 'archivo' => new UploadedFile($ruta, 'sucre.xlsx', null, null, true)],
            ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.estado', 'CON_ERRORES')->assertJsonPath('data.filas_validas', 2)->assertJsonPath('data.filas_error', 1)
            ->assertJsonPath('data.resumen', '2 guías válidas, 1 con número de talonario')
            ->assertJsonPath('data.filas.2.errores', ['Celular del destinatario inválido', 'Ciudad destino desconocida: XXX', 'Falta el medio de cobro (EFECTIVO o QR)'])->json('data');
        // Edición en línea de la fila con errores.
        $this->como($t)->patchJson("{$base}/importaciones/{$imp['id']}/filas/4", ['datos' => ['destinatario_celular' => '70001111', 'ciudad_destino' => 'LPB', 'medio_cobro' => 'QR']])
            ->assertOk()->assertJsonPath('data.estado', 'VALIDADO')->assertJsonPath('data.filas.2.estado', 'VALIDA');
        $creadas = $this->como($t)->postJson("{$base}/importaciones/{$imp['id']}/confirmar")->assertOk()
            ->assertJsonPath('data.estado', 'CONFIRMADO')->assertJsonPath('data.guias_creadas', 3)->assertJsonPath('data.cobrado_en_origen', 50)->assertJsonCount(3, 'data.creadas')
            ->assertJsonPath('data.creadas.1.numero', 500)->assertJsonPath('data.creadas.1.canal', 'TALONARIO')
            ->assertJsonPath('data.creadas.0.canal', 'IMPORTACION')->json('data.creadas');
        $this->como($t)->postJson("{$base}/importaciones/{$imp['id']}/confirmar")->assertUnprocessable();
        $this->como($t)->getJson("{$base}/importaciones?sucursal_id={$f['sre']}")->assertOk()->assertJsonPath('data.0.guias_creadas', 3)
            ->assertJsonPath('data.0.confirmado_por', fn ($n) => $n !== null);
        $this->tenant->run(function () use ($creadas, $f) {
            $g = Guia::find($creadas[0]['id']);
            $this->assertSame(['REC', $f['sre'], 2], [$g->estado, $g->sucursal_origen_id, $g->piezas()->count()]);
            $this->assertSame(1.5, (float) $g->piezas()->first()->peso_kg);
            // Lo cobrado en origen: pagos del flete facturados; la de 20 (de 30) deja 10 por cobrar al entregar.
            $this->assertSame(30.0, (float) Pago::where('guia_id', $g->id)->sum('importe'));
            $tercera = Guia::find($creadas[2]['id']);
            $this->assertSame(['FLETE' => 10.0], app(EntregarEnVentanillaAction::class)->pendienteDeCobro($tercera));
            $this->assertSame(2, Factura::count());
        });
        tenancy()->end();

        // LOG-21: en La Paz llega un bulto de Sucre sin guía.
        $nuevo = fn (array $extra = []) => ['sucursal_recepcion_id' => $f['lpz'], 'sucursal_origen_id' => $f['sre'], 'datos_visibles' => 'LPZ · Hugo 76665555',
            'descripcion' => 'Caja mediana', 'foto' => UploadedFile::fake()->image('bulto.jpg'), ...$extra];
        $this->como($t)->post("{$base}/bultos-sin-guia", $nuevo(['sucursal_origen_id' => $f['lpz']]), ['Accept' => 'application/json'])->assertUnprocessable();
        $b = $this->como($t)->post("{$base}/bultos-sin-guia", $nuevo(), ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.codigo', 'SG-000001')->assertJsonPath('data.estado', 'RETENIDO')->assertJsonPath('data.origen', 'SRE')->json('data');
        $this->como($t)->get("{$base}/bultos-sin-guia/{$b['id']}/etiqueta")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->travel(3)->days();
        $this->como($t)->getJson("{$base}/bultos-sin-guia?sucursal_origen_id={$f['sre']}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.dias_retenido', 3)->assertJsonPath('data.0.alerta', true)->assertJsonPath('meta.en_rojo', 1);

        // Sucre lo regulariza con la guía que registró: se libera en La Paz.
        $this->como($t)->postJson("{$base}/bultos-sin-guia/{$b['id']}/regularizar", ['guia' => '999999'])->assertUnprocessable();
        $this->como($t)->postJson("{$base}/bultos-sin-guia/{$b['id']}/regularizar", ['guia' => (string) $creadas[0]['numero']])->assertOk()
            ->assertJsonPath('data.estado', 'REGISTRADO')->assertJsonPath('data.guia', $creadas[0]['numero']);
        $this->como($t)->postJson("{$base}/bultos-sin-guia/{$b['id']}/devolver", ['motivo' => 'x'])->assertUnprocessable();
        $this->como($t)->getJson("{$base}/bultos-sin-guia")->assertOk()->assertJsonCount(0, 'data');
        $this->tenant->run(function () use ($creadas) {
            $this->assertSame(['ALD'], Pieza::where('guia_id', $creadas[0]['id'])->pluck('estado')->unique()->values()->all());
            $this->assertSame('CERRADA', Excepcion::where('tipo', 'BULTO_SIN_GUIA')->value('estado'));
        });
        tenancy()->end();

        // ADM-26: registro en origen de Sucre: 2 guías registradas antes de despachar y 1 bulto sin guía.
        $a = $this->token('admin@imp.test');
        $this->como($a)->getJson("{$this->base}/admin/talonarios/indicador?mes=2026-12")->assertOk()
            ->assertJsonPath('data.sucursales.0.abreviatura', 'SRE')->assertJsonPath('data.sucursales.0.guias', 2)
            ->assertJsonPath('data.sucursales.0.bultos_sin_guia', 1)->assertJsonPath('data.sucursales.0.registro_en_origen_pct', 66.7)
            ->assertJsonPath('data.sucursales.0.por_canal.importacion', 1);
        $this->como($a)->getJson("{$this->base}/admin/agencias/reporte?mes=2026-12")->assertOk()->assertJsonPath('data.agencias.0.guias', 2);
    }
}
