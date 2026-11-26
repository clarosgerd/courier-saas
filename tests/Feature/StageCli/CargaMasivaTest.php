<?php

namespace Tests\Feature\StageCli;

use App\Models\Cliente;
use App\Models\Guia;
use App\Models\SolicitudRecojo;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** StageCLI · CLI-13 Carga masiva desde Excel. */
class CargaMasivaTest extends StageCliTestCase
{
    use PreparaEnvios;

    private const TITULOS = ['Destinatario *', 'Celular *', 'CI destinatario', 'Ciudad destino *', 'Dirección', 'Zona o barrio', 'Referencia', 'Latitud', 'Longitud',
        'Retira en sucursal', 'Servicio', 'Embalaje', 'Piezas', 'Peso por pieza (kg) *', 'Largo (cm)', 'Ancho (cm)', 'Alto (cm)', 'Contenido', 'Contra entrega (Bs)', 'Nº de pedido'];

    /** Arma el Excel como lo completaría el cliente. */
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

    public function test_plantilla_validacion_correccion_y_creacion_con_etiquetas(): void
    {
        $this->preparar('test-cli-carga-masiva');
        $c = "{$this->base}/cli/cargas-masivas";

        $this->como($this->token)->get("{$c}/plantilla")->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $archivo = $this->excel([
            ['Ana Flores', '76543298', '7845123', 'La Paz', 'Av. Arce 2450', 'Sopocachi', 'Torre Sol', -16.51, -68.12, '', '', 'CAJA', 2, 1.5, 30, 20, 15, 'Ropa', '', 'PED-1'],
            ['Pedro Mamani', '70011223', '', 'LPB', 'Calle 1 #23', 'Centro', 'Puerta verde', '', '', '', '', '', 1, 2, '', '', '', '', 150, 'PED-2'],
            ['Lucía Vargas', 'abc', '', 'Atlantis', 'Calle 3', '', 'Casa azul', '', '', '', '', '', 1, 1, '', '', '', '', '', 'PED-3'],
            ['Rosa Quispe', '70099887', '', 'La Paz', '', '', '', '', '', 'LPZ', '', 'SOBRE', 1, 0.5, '', '', '', 'Documentos', '', 'PED-4'],
            ['Marco Rojas', '70055443', '', 'La Paz', 'Av. 6 de Agosto', '', 'Esquina', -16.5, -68.13, '', '', 'SOBRE', 1, 2, '', '', '', '', '', 'PED-5'],
            ['Ana Flores', '76543298', '', 'La Paz', 'Av. Arce 2450', '', 'Torre Sol', -16.51, -68.12, '', '', '', 1, 1, '', '', '', '', '', 'PED-1'],
        ]);
        // Sin servicio para la carga (y sin servicio en las filas): todas con error hasta elegirlo.
        $id = $this->como($this->token)->post($c, ['archivo' => $archivo], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.resumen.errores', 6)->assertJsonPath('data.filas.0.mensajes.0.campo', 'servicio')->json('data.id');
        $this->como($this->token)->patchJson("{$c}/{$id}", ['servicio_id' => $this->exp])->assertOk()
            ->assertJsonPath('data.estado', 'BORRADOR')->assertJsonPath('data.origen.direccion_recojo_id', $this->casa)
            ->assertJsonPath('data.resumen.filas', 6)->assertJsonPath('data.resumen.validas', 2)->assertJsonPath('data.resumen.advertencias', 2)
            ->assertJsonPath('data.resumen.errores', 2)->assertJsonPath('data.resumen.total', 160) // 4 filas × Bs 40
            ->assertJsonPath('data.filas.0.fila', 2)->assertJsonPath('data.filas.0.estado', 'VALIDA')
            ->assertJsonPath('data.filas.1.mensajes.0.mensaje', fn ($m) => str_contains($m, 'sin punto en el mapa'))
            ->assertJsonPath('data.filas.4.mensajes.0.campo', 'peso_kg')
            ->assertJsonPath('data.filas.5.mensajes.0.mensaje', fn ($m) => str_contains($m, 'repetido'))->json('data.id');

        // "Solo errores", corregir celdas (la fila vuelve a validarse) y quitar una fila.
        $errores = $this->como($this->token)->getJson("{$c}/{$id}?solo_errores=1")->assertOk()->assertJsonCount(2, 'data.filas')->json('data.filas');
        $this->assertSame(['celular', 'ciudad', 'lat'], array_column($errores[0]['mensajes'], 'campo')); // 2 errores + "sin punto en el mapa"
        $this->como($this->token)->patchJson("{$c}/{$id}/filas/{$errores[0]['id']}", ['datos' => ['celular' => '70012345', 'ciudad' => 'La Paz']])->assertOk()
            ->assertJsonPath('data.fila.estado', 'ADVERTENCIA')->assertJsonPath('data.resumen.errores', 1);
        $this->como($this->token)->deleteJson("{$c}/{$id}/filas/{$errores[1]['id']}")->assertOk()->assertJsonPath('data.resumen.errores', 0)
            ->assertJsonPath('data.resumen.a_crear', 5)->assertJsonPath('data.resumen.total', 200);

        // Confirmar: horario de recojo disponible y pago; las guías se crean y salen las etiquetas.
        $this->como($this->token)->postJson("{$c}/{$id}/confirmar", ['pago' => 'MENSAJERO', 'recojo' => ['fecha' => '2026-12-01', 'desde' => '20:00', 'hasta' => '21:00']])
            ->assertUnprocessable()->assertJsonValidationErrors('recojo');
        $this->como($this->token)->postJson("{$c}/{$id}/confirmar", ['pago' => 'MENSAJERO', 'recojo' => ['fecha' => '2026-12-01', 'desde' => '14:00', 'hasta' => '19:00']])
            ->assertStatus(202);
        $this->como($this->token)->getJson("{$c}/{$id}")->assertOk()->assertJsonPath('data.estado', 'COMPLETADA')
            ->assertJsonPath('data.progreso.creadas', 5)->assertJsonPath('data.progreso.fallidas', 0)->assertJsonPath('data.tiene_etiquetas', true)
            ->assertJsonPath('data.filas.0.guia.numero', fn ($n) => $n !== null);
        $this->como($this->token)->get("{$c}/{$id}/etiquetas")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($this->token)->postJson("{$c}/{$id}/confirmar", ['pago' => 'MENSAJERO'])->assertUnprocessable();

        $this->tenant->run(function () {
            $guias = Guia::orderBy('numero')->get();
            $this->assertCount(5, $guias);
            $this->assertSame(['RAS'], $guias->pluck('estado')->unique()->values()->all());
            $this->assertSame(1, SolicitudRecojo::count()); // todas en el mismo recojo
            $this->assertSame(6, $guias->sum('total_piezas')); // la primera fila con 2 piezas
            $cod = $guias->firstWhere('monto_cod', '>', 0);
            $this->assertSame(['COD', 150.0], [$cod->modalidad_pago, (float) $cod->monto_cod]);
            $this->assertNotNull($guias->firstWhere('sucursal_retiro_id', '!=', null));
        });
        tenancy()->end();
        $this->como($this->token)->getJson("{$c}")->assertOk()->assertJsonPath('data.0.id', $id);

        // De otro cliente: 404.
        $this->travel(46)->seconds();
        $otro = $this->registrarPersona('7777777', '70000001');
        $this->como($otro)->getJson("{$c}/{$id}")->assertNotFound();
    }

    public function test_credito_y_carga_sin_filas_validas(): void
    {
        $this->preparar('test-cli-carga-credito');
        $c = "{$this->base}/cli/cargas-masivas";
        $fila = fn (string $n) => [$n, '76543298', '', 'La Paz', 'Av. Arce', '', 'Torre Sol', -16.51, -68.12, '', 'EXP', '', 1, 1, '', '', '', '', '', ''];

        // Sin filas válidas no se confirma.
        $mal = $this->como($this->token)->post($c, ['archivo' => $this->excel([['Ana', 'x', '', 'Atlantis', '', '', '', '', '', '', '', '', 1, 1]])], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.resumen.errores', 1)->json('data.id');
        $this->como($this->token)->postJson("{$c}/{$mal}/confirmar", ['pago' => 'MENSAJERO', 'recojo' => ['desde' => '14:00', 'hasta' => '19:00']])
            ->assertUnprocessable()->assertJsonValidationErrors('carga');
        $this->como($this->token)->deleteJson("{$c}/{$mal}")->assertOk();

        // A crédito: el total de la carga tiene que entrar en el disponible.
        $this->tenant->run(fn () => Cliente::query()->update(['modalidad_pago' => 'CREDITO', 'limite_credito' => 100, 'dias_credito' => 30]));
        tenancy()->end();
        $id = $this->como($this->token)->post($c, ['archivo' => $this->excel([$fila('A'), $fila('B'), $fila('C')]), 'sucursal_origen_id' => $this->scz], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.resumen.total', 120)->json('data.id');
        $this->como($this->token)->postJson("{$c}/{$id}/confirmar", ['pago' => 'CREDITO'])->assertUnprocessable()->assertJsonValidationErrors('pago');
        $ultima = $this->como($this->token)->getJson("{$c}/{$id}")->json('data.filas.2.id');
        $this->como($this->token)->deleteJson("{$c}/{$id}/filas/{$ultima}")->assertOk();
        $this->como($this->token)->postJson("{$c}/{$id}/confirmar", ['pago' => 'CREDITO'])->assertStatus(202);
        $this->como($this->token)->getJson("{$c}/{$id}")->assertJsonPath('data.progreso.creadas', 2);
        // Lo deja en la sucursal: sin recojo, quedan PRE; el saldo de la cuenta corriente es la carga.
        $this->tenant->run(fn () => $this->assertSame(['PRE'], Guia::pluck('estado')->unique()->values()->all()));
        tenancy()->end();
        $this->como($this->token)->getJson("{$this->base}/cli/estado-cuenta")->assertJsonPath('data.saldo', 80);
    }
}
