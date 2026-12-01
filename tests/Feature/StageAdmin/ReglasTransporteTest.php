<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\Servicio;
use Illuminate\Support\Carbon;

/** Modelo v14: tipo de envío y categoría por pieza, una guía no mezcla aéreo y terrestre, ajustes de la empresa y modo de operación. */
class ReglasTransporteTest extends StageAdminTestCase
{
    public function test_reglas_de_transporte_por_pieza_y_ajustes_de_la_empresa(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-reglas-transporte');
        $this->usuario('admin@reglas.test');
        $f = $this->tenant->run(function () {
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => Ciudad::where('codigo', 'VVI')->value('id'), 'address' => 'x']);
            Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => Ciudad::where('codigo', 'LPB')->value('id'), 'address' => 'y']);
            $rapido = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24]);
            $lento = Servicio::create(['codigo' => 'ECO', 'nombre' => 'Económico', 'ambito' => 'NACIONAL', 'horas_compromiso' => 72]);

            return ['scz' => $scz->id, 'rapido' => $rapido->id, 'lento' => $lento->id];
        });
        tenancy()->end();
        $t = $this->token('admin@reglas.test');
        $guia = fn (array $piezas, array $extra = []) => $this->como($t)->postJson("{$this->base}/shipments", $extra + ['sender_name' => 'Ana', 'sender_phone' => '70000000',
            'sender_address' => 'x', 'recipient_name' => 'Beto', 'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz',
            'destination_city' => 'La Paz', 'branch_id' => $f['scz'], 'piezas' => $piezas]);

        // Sobre y caja aérea van juntos: la guía queda AEREO.
        $ok = $guia([['tipo_envio' => 'SOBRE', 'peso_kg' => 0.2], ['tipo_envio' => 'CAJA_AEREA', 'peso_kg' => 3, 'largo_cm' => 30, 'ancho_cm' => 20, 'alto_cm' => 10]])
            ->assertCreated()->json();
        $id = $ok['data']['id'] ?? $ok['id'];
        $this->tenant->run(function () use ($id) {
            $this->assertSame('AEREO', Guia::find($id)->modo_transporte);
            $this->assertSame(['SOBRE', 'CAJA_AEREA'], Pieza::where('guia_id', $id)->orderBy('nro_pieza')->pluck('tipo_envio')->all());
        });
        tenancy()->end();

        // Las reglas: no mezclar modos, sobre solo documentos, peligroso solo por tierra, prohibidos, frágil largo, animales vivos.
        $guia([['tipo_envio' => 'CAJA_AEREA', 'peso_kg' => 2], ['tipo_envio' => 'CAJA_TERRESTRE', 'peso_kg' => 2]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'La guía no puede mezclar envíos terrestre y aereo; divídela en dos guías.');
        $guia([['tipo_envio' => 'SOBRE', 'categoria' => 'FRAGIL', 'peso_kg' => 0.3]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'Un sobre solo lleva documentos; la pieza 1 es de categoría frágil o vulnerable.');
        $guia([['tipo_envio' => 'CAJA_AEREA', 'categoria' => 'PELIGROSO', 'peso_kg' => 2]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'La pieza 1 es de categoría peligrosos y solo puede viajar por tierra.');
        $guia([['tipo_envio' => 'CAJA_TERRESTRE', 'tipo_carga' => 'INFLAM', 'peso_kg' => 2]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'No transportamos líquidos inflamables.');
        $guia([['tipo_envio' => 'CAJA_AEREA', 'categoria' => 'FRAGIL', 'peso_kg' => 8, 'largo_cm' => 140, 'ancho_cm' => 20, 'alto_cm' => 80]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'La pieza 1 es de categoría frágil o vulnerable y mide más de 120 cm: solo puede viajar por tierra.');
        $guia([['tipo_envio' => 'CAJA_TERRESTRE', 'categoria' => 'ANIMAL_VIVO', 'peso_kg' => 2]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'La empresa no acepta envíos de la categoría animales vivos.');
        $guia([['tipo_envio' => 'CAJA_XXL', 'peso_kg' => 2]])->assertUnprocessable()->assertJsonValidationErrors('piezas.0.tipo_envio');

        // Desde 30 kg una pieza normal es PESADO: por avión no, por tierra sí.
        $guia([['tipo_envio' => 'CAJA_AEREA', 'peso_kg' => 35]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'La pieza 1 es de categoría pesado y solo puede viajar por tierra.');
        $pesada = $guia([['tipo_envio' => 'CAJA_TERRESTRE', 'peso_kg' => 35]])->assertCreated()->json();
        $this->tenant->run(fn () => $this->assertSame('PESADO', Pieza::where('guia_id', $pesada['data']['id'] ?? $pesada['id'])->value('categoria')));
        tenancy()->end();

        // StageADMIN ajusta las categorías de la empresa: pesado desde 50 kg y acepta animales vivos.
        $a = "{$this->base}/admin/servicios/categorias-contenido";
        $this->como($t)->getJson($a)->assertOk()->assertJsonCount(3, 'data.tipos_envio')->assertJsonPath('data.categorias.5.codigo', 'PESADO')
            ->assertJsonPath('data.categorias.5.peso_minimo_kg', 30)->assertJsonPath('data.articulos_restringidos.0.codigo', 'EXPLOS');
        $this->como($t)->patchJson("{$a}/pesado", ['peso_minimo_kg' => 50])->assertOk()->assertJsonPath('data.peso_minimo_kg', 50);
        $this->como($t)->patchJson("{$a}/ANIMAL_VIVO", ['aceptada' => true])->assertOk()->assertJsonPath('data.aceptada', true);
        $this->como($t)->patchJson("{$a}/NADA", ['aceptada' => true])->assertNotFound();
        $guia([['tipo_envio' => 'CAJA_AEREA', 'peso_kg' => 35]])->assertCreated();
        $guia([['tipo_envio' => 'CAJA_TERRESTRE', 'categoria' => 'ANIMAL_VIVO', 'peso_kg' => 2]])->assertUnprocessable()
            ->assertJsonPath('errors.piezas.0', 'La pieza 1 es de categoría animales vivos y no puede viajar por tierra.');

        // Modo de operación de la sucursal.
        $this->como($t)->patchJson("{$this->base}/admin/sucursales/{$f['scz']}", ['modo_operacion' => 'SIMPLIFICADO'])->assertOk()
            ->assertJsonPath('data.modo_operacion', 'SIMPLIFICADO')->assertJsonPath('data.recepcion_fisica_hasta', null);
        $this->como($t)->patchJson("{$this->base}/admin/sucursales/{$f['scz']}", ['modo_operacion' => 'OTRO'])->assertUnprocessable()->assertJsonValidationErrors('modo_operacion');
    }
}
