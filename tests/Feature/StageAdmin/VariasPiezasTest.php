<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\AddGuiaToManifiestoAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\EventoTracking;
use App\Models\Guia;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use App\Models\Recargo;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/** Varias piezas por guía: cotización por suma de pesos tarifables, embalajes, códigos, eventos, etiqueta y manifiesto. */
class VariasPiezasTest extends StageAdminTestCase
{
    public function test_guia_con_varias_piezas_de_punta_a_punta(): void
    {
        Storage::fake('local');
        $this->empresa('test-sa-piezas');
        $this->usuario('admin@sa-pie.test');
        $ope = $this->usuario('ope@sa-pie.test', 'operador');

        [$scz, $lpz, $servicio, $lpb, $cliente] = $this->tenant->run(function () use ($ope) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'Av. Cañoto 1']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            User::find($ope)->sucursales()->sync([$scz->id]);

            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id,
                'peso_desde' => 0, 'importe_base' => 50, 'importe_kg_adicional' => 10]);
            // Aplica si ALGUNA pieza pesa más de 1.5 kg; el de largo no (ninguna pasa 100 cm).
            Recargo::create(['codigo' => 'PESADO', 'nombre' => 'Pieza pesada', 'tipo' => 'MONTO', 'valor' => 5, 'condicion' => ['peso_kg_mayor' => 1.5]]);
            Recargo::create(['codigo' => 'LARGO', 'nombre' => 'Pieza larga', 'tipo' => 'MONTO', 'valor' => 7, 'condicion' => ['largo_cm_mayor' => 100]]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Lucía', 'celular' => '71112222', 'canal_alta' => 'ADMIN']);

            return [$scz->id, $lpz->id, $servicio->id, $lpb->id, $cliente->id];
        });
        tenancy()->end();
        $tOpe = $this->token('ope@sa-pie.test');
        $m = "{$this->base}/mostrador";

        $piezas = [
            ['peso_kg' => 2, 'tipo_embalaje' => 'BOLSA', 'largo_cm' => 20, 'ancho_cm' => 20, 'alto_cm' => 10, 'descripcion' => 'Ropa'],
            ['peso_kg' => 1, 'tipo_embalaje' => 'CAJA', 'largo_cm' => 50, 'ancho_cm' => 40, 'alto_cm' => 30], // volumétrico 12 kg
            ['peso_kg' => 0.5, 'tipo_embalaje' => 'SOBRE'],
        ];
        $envio = fn (array $extra = []) => [
            'cliente_id' => $cliente, 'servicio_id' => $servicio, 'ciudad_destino_id' => $lpb, 'modalidad_pago' => 'PREPAGO',
            'destinatario' => ['nombre' => 'Pedro', 'celular' => '76543210', 'direccion' => 'Calle 1'],
            'piezas' => $piezas, ...$extra,
        ];

        // Validaciones: sin piezas, sobre pasado de peso, caja sin medidas.
        $this->como($tOpe)->postJson("{$m}/cotizar", $envio(['piezas' => []]))->assertUnprocessable()->assertJsonValidationErrors('piezas');
        $this->como($tOpe)->postJson("{$m}/cotizar", $envio(['piezas' => [['peso_kg' => 2, 'tipo_embalaje' => 'SOBRE']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('piezas.0.peso_kg');
        $this->como($tOpe)->postJson("{$m}/cotizar", $envio(['piezas' => [['peso_kg' => 1], ['peso_kg' => 1, 'tipo_embalaje' => 'CAJA']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('piezas.1.largo_cm');

        // Peso tarifable = 2 + 12 (volumétrico de la caja) + 0.5 = 14.5 → flete 50 + 10 × 14.5 = 195; + PESADO 5.
        $this->como($tOpe)->postJson("{$m}/cotizar", $envio())->assertOk()
            ->assertJsonPath('data.cantidad_piezas', 3)
            ->assertJsonPath('data.peso_real_kg', 3.5)
            ->assertJsonPath('data.peso_volumetrico_kg', 12.8)
            ->assertJsonPath('data.peso_tarifable_kg', 14.5)
            ->assertJsonPath('data.flete', 195)
            ->assertJsonPath('data.recargos.0.concepto', 'PESADO')
            ->assertJsonCount(1, 'data.recargos')
            ->assertJsonPath('data.total', 200);

        $guia = $this->como($tOpe)->postJson("{$m}/admisiones", $envio(['cobro' => ['medio' => 'EFECTIVO', 'recibido' => 200]]))
            ->assertCreated()
            ->assertJsonPath('data.guia.total_piezas', 3)
            ->assertJsonPath('data.guia.importe_total', 200)
            ->assertJsonPath('data.guia.peso_tarifable_kg', 14.5)
            ->assertJsonPath('data.guia.peso_real_kg', 3.5)
            ->assertJsonCount(3, 'data.guia.piezas')
            ->json('data.guia');
        $this->assertSame(['-1/3', '-2/3', '-3/3'], array_map(fn ($c) => substr($c, -4), $guia['piezas']));

        $this->tenant->run(function () use ($guia) {
            $g = Guia::with('piezas')->find($guia['id']);
            // Un evento "Guía creada" por pieza; todas etiquetadas en un PDF de 3 páginas.
            $this->assertSame(3, EventoTracking::where('guia_id', $g->id)->where('estado', 'REC')->distinct()->count('pieza_id'));
            $this->assertTrue($g->piezas->every(fn ($p) => $p->etiqueta_impresa));
            $this->assertSame('Ropa', $g->piezas->firstWhere('nro_pieza', 1)->descripcion);
            $this->assertSame('SOBRE', $g->piezas->firstWhere('nro_pieza', 3)->tipo_embalaje);
            $pdf = Storage::disk('local')->get($g->label_path);
            $this->assertSame(3, preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $pdf));
        });
        tenancy()->end();

        // Un evento de la guía mueve todas sus piezas.
        $this->como($this->token('admin@sa-pie.test'))
            ->postJson("{$this->base}/shipments/{$guia['id']}/record-event", ['estado' => 'ALO'], ['Idempotency-Key' => 'pie-alo'])->assertOk();
        $this->tenant->run(function () use ($guia, $scz, $lpz) {
            $g = Guia::with('piezas')->find($guia['id']);
            $this->assertSame('ALO', $g->estado);
            $this->assertSame(['ALO', 'ALO', 'ALO'], $g->piezas->pluck('estado')->all());

            // El manifiesto lleva las 3 piezas (y agregarla de nuevo no duplica).
            $manifiesto = Manifiesto::create(['numero' => 7001, 'sucursal_origen_id' => $scz, 'sucursal_destino_id' => $lpz]);
            (new AddGuiaToManifiestoAction)->handle($manifiesto, $g);
            (new AddGuiaToManifiestoAction)->handle($manifiesto, $g->fresh('piezas'));
            $this->assertSame(3, ManifiestoItem::where('manifiesto_id', $manifiesto->id)->count());
        });
        tenancy()->end();
    }
}
