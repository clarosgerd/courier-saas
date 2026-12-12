<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

/** StageADMIN · ADM-20 Mostrador (admisión, cobro, caja) y ADM-21 Entrega en ventanilla. */
class MostradorApiTest extends StageAdminTestCase
{
    public function test_admision_cobro_caja_y_entrega_en_ventanilla(): void
    {
        Bus::fake([SendWhatsAppPlantilla::class]);
        $this->empresa('test-sa-mostrador');
        $ope = $this->usuario('ope@sa-most.test', 'operador');
        $caja = $this->usuario('caja@sa-most.test', 'cajero');
        [$scz, $lpz, $servicio] = $this->tenant->run(function () use ($ope, $caja) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'Av. Cañoto 1']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            User::find($ope)->sucursales()->sync([$scz->id]);
            User::find($caja)->sucursales()->sync([$lpz->id]);

            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $tarifario = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id,
                'peso_desde' => 0, 'importe_base' => 50, 'importe_kg_adicional' => 0]);

            return [$scz->id, $lpz->id, $servicio->id];
        });
        tenancy()->end();
        $tOpe = $this->token('ope@sa-most.test');
        $m = "{$this->base}/mostrador";

        // Catálogo del formulario sin permisos de administración: atiende solo en su sucursal, retira en cualquiera.
        $this->como($tOpe)->getJson("{$m}/catalogo")->assertOk()
            ->assertJsonCount(1, 'data.sucursales')->assertJsonPath('data.sucursales.0.abreviatura', 'SCZ')
            ->assertJsonPath('data.sucursales.0.ciudad', 'Santa Cruz')
            ->assertJsonCount(2, 'data.sucursales_retiro')
            ->assertJsonPath('data.servicios.0.codigo', 'STD');

        // Remitente: no existe → alta en línea, activa al instante.
        $this->como($tOpe)->getJson("{$m}/clientes?documento=4455667")->assertOk()->assertJsonCount(0, 'data');
        $cliente = $this->como($tOpe)->postJson("{$m}/clientes", [
            'tipo_persona' => 'NATURAL', 'nombre' => 'Lucía Rojas', 'celular' => '71112222', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '4455667',
        ])->assertCreated()->assertJsonPath('data.estado', 'ACTIVO')->assertJsonPath('data.puede_enviar', true)->json('data.id');
        $this->como($tOpe)->getJson("{$m}/clientes?documento=4455667")->assertOk()->assertJsonPath('data.0.id', $cliente);

        $envio = fn (array $extra = []) => array_replace_recursive([
            'cliente_id' => $cliente, 'servicio_id' => $servicio,
            'destinatario' => ['nombre' => 'Pedro Mamani', 'celular' => '76543210', 'documento' => '998877', 'direccion' => 'Calle 1, Sopocachi'],
            'ciudad_destino_id' => $this->tenant->run(fn () => Ciudad::where('codigo', 'LPB')->value('id')),
            'pieza' => ['peso_kg' => 2.5],
            'modalidad_pago' => 'PREPAGO',
        ], $extra);
        tenancy()->end();

        $this->como($tOpe)->postJson("{$m}/cotizar", $envio())->assertOk()->assertJsonPath('data.total', 50)->assertJsonPath('data.tiene_tarifa', true);

        // PREPAGO en efectivo: no alcanza → 422 (y no queda guía); alcanza → cambio.
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio(['cobro' => ['medio' => 'EFECTIVO', 'recibido' => 40]]))
            ->assertUnprocessable()->assertJsonValidationErrors('cobro.recibido');
        $this->assertSame(0, $this->tenant->run(fn () => Guia::count()));
        tenancy()->end();
        $prepago = $this->como($tOpe)->postJson("{$m}/admisiones", $envio(['cobro' => ['medio' => 'EFECTIVO', 'recibido' => 100]]))
            ->assertCreated()
            ->assertJsonPath('data.guia.estado', 'REC')
            ->assertJsonPath('data.guia.importe_total', 50)
            ->assertJsonPath('data.cobro.cambio', 50)
            ->assertJsonPath('data.etiqueta_url', fn ($u) => str_contains($u, '/api/shipments/'));

        // COD: el flete se cobra ahora (QR); el monto contra entrega, al destinatario.
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio(['modalidad_pago' => 'COD', 'monto_cod' => 200, 'cobro' => ['medio' => 'QR', 'referencia' => 'QR-001']]))
            ->assertCreated()->assertJsonPath('data.guia.monto_cod', 200)->assertJsonPath('data.cobro.medio', 'QR');
        // Crédito: el cliente no tiene.
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio(['modalidad_pago' => 'CREDITO']))
            ->assertUnprocessable()->assertJsonValidationErrors('modalidad_pago');
        // COLLECT y retira en La Paz: no se cobra nada ahora.
        $collect = $this->como($tOpe)->postJson("{$m}/admisiones", $envio([
            'modalidad_pago' => 'COLLECT', 'retira_en_sucursal_id' => $lpz, 'destinatario' => ['direccion' => null],
        ]))->assertCreated()->assertJsonPath('data.cobro', null)->json('data.guia');

        // Caja del operador: 50 efectivo + 50 QR; cierre con faltante de 5.
        $this->como($tOpe)->getJson("{$m}/caja")->assertOk()
            ->assertJsonPath('data.efectivo', 50)->assertJsonPath('data.qr', 50)->assertJsonPath('data.cantidad_cobros', 2);
        $arqueo = $this->como($tOpe)->postJson("{$m}/caja/cerrar", ['importe_entregado' => 45])->assertCreated()
            ->assertJsonPath('data.diferencia', -5)->json('data.arqueo_id');
        $this->como($tOpe)->getJson("{$m}/caja")->assertOk()->assertJsonPath('data.cantidad_cobros', 0)->assertJsonPath('data.cierres_hoy', 1);
        $this->como($tOpe)->postJson("{$m}/caja/cerrar", ['importe_entregado' => 0])->assertUnprocessable();
        // El cajero confirma el arqueo del mostrador (sin jornada de mensajero).
        $tCaja = $this->token('caja@sa-most.test');
        $this->como($tCaja)->postJson("{$this->base}/arqueos/{$arqueo}/confirmar")->assertOk()->assertJsonPath('data.estado', 'CON_DIFERENCIA');

        // Ventanilla en La Paz: todavía no llegó → no se entrega.
        $guiaId = $collect['id'];
        $entrega = ['receptor_nombre' => 'Pedro Mamani', 'receptor_doc' => '998877', 'piezas' => $collect['piezas'],
            'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50], 'enviar_constancia' => true];
        $this->como($tCaja)->postJson("{$m}/retiros/{$guiaId}/entregar", $entrega)->assertUnprocessable()->assertJsonValidationErrors('guia');

        // Llega al almacén destino (asegurado, para probar el control de CI).
        $this->tenant->run(function () use ($guiaId) {
            $guia = Guia::with('piezas')->find($guiaId);
            $guia->eventos()->create(['pieza_id' => $guia->piezas->first()->id, 'estado' => 'ALD', 'ocurrido_en' => now()->subDays(2)]);
            $guia->update(['estado' => 'ALD', 'asegurado' => true, 'valor_declarado' => 500]);
        });
        tenancy()->end();

        $this->como($tCaja)->getJson("{$m}/retiros?q=998877")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.disponible', true)
            ->assertJsonPath('data.0.dias_en_custodia', 2)
            ->assertJsonPath('data.0.por_cobrar.FLETE', 50);
        // El operador de Santa Cruz no la entrega: no es su sucursal de retiro.
        $this->como($tOpe)->postJson("{$m}/retiros/{$guiaId}/entregar", $entrega)->assertUnprocessable()->assertJsonValidationErrors('guia');

        $this->como($tCaja)->postJson("{$m}/retiros/{$guiaId}/entregar", ['piezas' => ['OTRA-1']] + $entrega)
            ->assertUnprocessable()->assertJsonValidationErrors('piezas');
        $this->como($tCaja)->postJson("{$m}/retiros/{$guiaId}/entregar", ['receptor_doc' => '111'] + $entrega)
            ->assertUnprocessable()->assertJsonValidationErrors('receptor_doc'); // asegurado: solo el destinatario
        $this->como($tCaja)->postJson("{$m}/retiros/{$guiaId}/entregar", ['cobro' => ['medio' => 'EFECTIVO', 'recibido' => 20]] + $entrega)
            ->assertUnprocessable()->assertJsonValidationErrors('cobro.recibido');

        // Foto y firma de quien retira, como archivos (el panel las toma con la cámara y el lienzo).
        Storage::fake('local');
        $this->como($tCaja)->postJson("{$m}/retiros/{$guiaId}/entregar", $entrega + [
            'foto' => UploadedFile::fake()->image('receptor.jpg'), 'firma' => UploadedFile::fake()->image('firma.png'),
        ])->assertOk()
            ->assertJsonPath('estado', null)
            ->assertJsonPath('data.estado', 'ENT')
            ->assertJsonPath('data.constancia.entregado_a', 'Pedro Mamani')
            ->assertJsonPath('data.cobros.0.concepto', 'FLETE')
            ->assertJsonPath('data.cambio', 0);
        // La fecha y hora de la constancia van en hora de Bolivia (no en UTC).
        Bus::assertDispatched(SendWhatsAppPlantilla::class, fn ($j) => $j->claveConfig === 'plantilla_constancia_entrega' && $j->celular === '76543210'
            && in_array($j->parametros[2], [now('America/La_Paz')->format('d/m/Y H:i'), now('America/La_Paz')->subMinute()->format('d/m/Y H:i')], true));
        $this->assertCount(2, Storage::disk('local')->files("entregas/{$guiaId}"));

        $this->como($tCaja)->getJson("{$m}/caja")->assertOk()->assertJsonPath('data.efectivo', 50);
        // ADM-13: el "por cobrar" se facturó a quien pagó al retirar (datos del destinatario).
        $this->assertTrue($this->tenant->run(fn () => Factura::where('nit_ci', '998877')->where('razon_social', 'Pedro Mamani')
            ->where('estado', 'EMITIDA')->where('importe_total', 50)->exists()));
        tenancy()->end();
        $this->como($tCaja)->getJson("{$m}/retiros")->assertOk()->assertJsonCount(0, 'data');
        $prepago->assertJsonPath('data.guia.modalidad_pago', 'PREPAGO');
    }
}
