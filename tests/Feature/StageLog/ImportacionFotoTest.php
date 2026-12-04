<?php

namespace Tests\Feature\StageLog;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Support\Log\LectorManifiesto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * LOG-20 por foto: la hoja se lee (aquí con un lector falso, sin llamar al servicio), cada fila trae su
 * confianza y no se crea la guía hasta que una persona marca "Revisé esta fila".
 */
class ImportacionFotoTest extends StageAdminTestCase
{
    public function test_importar_manifiesto_por_foto_con_revision_por_fila(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-04 14:00:00'));
        $this->empresa('test-log-importacion-foto');
        $this->usuario('desp@foto.test', 'despachador');
        $f = $this->tenant->run(function () {
            $sre = Ciudad::where('codigo', 'SRE')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $suc = Branch::create(['abreviatura' => 'SRE', 'name' => 'Sucre', 'city' => 'Sucre', 'ciudad_id' => $sre->id, 'address' => 'Calle Junín 1']);
            Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            $s = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $sre->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 30, 'importe_kg_adicional' => 0]);

            return ['sre' => $suc->id];
        });
        tenancy()->end();
        $t = $this->token('desp@foto.test');
        $base = "{$this->base}/log/importaciones";
        $foto = fn () => UploadedFile::fake()->image('hoja.jpg', 1200, 1600);

        // Sin servicio de lectura configurado: solo Excel.
        config(['services.lectura_manifiestos.api_key' => null]);
        $this->como($t)->post("{$base}/foto", ['sucursal_id' => $f['sre'], 'foto' => $foto()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('foto');

        // Lector falso: dos filas leídas, una con poca confianza.
        $this->app->instance(LectorManifiesto::class, new class implements LectorManifiesto
        {
            public function leer(string $contenido, string $mime): array
            {
                return [
                    ['datos' => ['remitente_doc' => '4455667', 'remitente_nombre' => 'Rosa Quispe', 'destinatario_nombre' => 'Hugo Rojas',
                        'destinatario_celular' => '76665555', 'ciudad_destino' => 'LPB', 'piezas' => '1', 'peso_kg' => '2', 'modalidad_pago' => 'PREPAGO'], 'confianza' => 0.94],
                    ['datos' => ['remitente_doc' => '4455667', 'remitente_nombre' => 'Rosa Quispe', 'destinatario_nombre' => 'Ana Paz',
                        'destinatario_celular' => '7111000', 'ciudad_destino' => 'La Paz', 'piezas' => '2', 'peso_kg' => '3'], 'confianza' => 0.41],
                ];
            }
        });
        $imp = $this->como($t)->post("{$base}/foto", ['sucursal_id' => $f['sre'], 'foto' => $foto()], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.origen', 'FOTO')->assertJsonPath('data.filas_total', 2)->assertJsonPath('data.filas_error', 2)
            ->assertJsonPath('data.filas.0.confianza', 0.94)->assertJsonPath('data.filas.0.revisada', false)
            ->assertJsonPath('data.filas.0.errores', ['Fila leída de una foto: falta la revisión de una persona'])
            ->assertJsonPath('data.foto_url', fn ($u) => str_contains($u, '/foto'))->json('data');
        $this->como($t)->get("{$base}/{$imp['id']}/foto")->assertOk();

        // "Revisé esta fila": la primera queda válida; la segunda, revisada, aún tiene el celular mal (7 dígitos).
        $this->como($t)->patchJson("{$base}/{$imp['id']}/filas/1", ['revisada' => true])->assertOk()->assertJsonPath('data.filas.0.estado', 'VALIDA');
        $this->como($t)->patchJson("{$base}/{$imp['id']}/filas/2", ['revisada' => true])->assertOk()
            ->assertJsonPath('data.filas.1.errores', ['Celular del destinatario inválido']);
        $this->como($t)->patchJson("{$base}/{$imp['id']}/filas/2", ['datos' => ['destinatario_celular' => '71110000']])->assertOk()
            ->assertJsonPath('data.estado', 'VALIDADO');
        $this->como($t)->postJson("{$base}/{$imp['id']}/confirmar")->assertOk()->assertJsonPath('data.guias_creadas', 2)
            ->assertJsonPath('data.creadas.0.canal', 'IMPORTACION');
        $this->tenant->run(fn () => $this->assertSame(2, Guia::where('canal', 'IMPORTACION')->where('estado', 'REC')->count()));
    }
}
