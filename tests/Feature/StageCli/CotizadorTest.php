<?php

namespace Tests\Feature\StageCli;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Recargo;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\TarifaSeguro;
use App\Models\ZonaReparto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** StageCLI · CLI-04 Cotizador: una tarjeta por servicio, con el mismo motor que el mostrador. */
class CotizadorTest extends StageCliTestCase
{
    private int $vvi;

    private int $lpb;

    private int $lpz;

    private int $exp;

    private function preparar(string $empresa): void
    {
        $this->empresa($empresa);
        [$this->vvi, $this->lpb, $this->lpz, $this->exp] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            // Zona extendida en La Paz (Mallasa); el resto de La Paz queda sin cobertura.
            ZonaReparto::create(['sucursal_id' => $lpz->id, 'codigo' => 'LP-EXT', 'nombre' => 'Mallasa', 'es_extendida' => true,
                'area' => DB::raw("ST_Multi(ST_GeomFromText('POLYGON((-68.10 -16.60, -68.00 -16.60, -68.00 -16.50, -68.10 -16.50, -68.10 -16.60))', 4326))::geography")]);

            $exp = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24, 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5, 'admite_seguro' => false]);
            Servicio::create(['codigo' => 'INT', 'nombre' => 'Interno', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5, 'visible_cliente' => false]);
            $t = Tarifario::create(['nombre' => 'Express', 'servicio_id' => $exp->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 30, 'importe_kg_adicional' => 0]);
            Recargo::create(['codigo' => 'COMB', 'nombre' => 'Combustible', 'tipo' => 'PORCENTAJE', 'valor' => 10]);
            Recargo::create(['codigo' => 'ZEXT', 'nombre' => 'Zona extendida', 'tipo' => 'MONTO', 'valor' => 15, 'condicion' => ['zona_extendida' => true]]);
            TarifaSeguro::create(['categoria' => 'ELECTRONICO', 'tasa' => 0.015, 'prima_minima' => 10, 'valor_max_asegurable' => 20000]);

            return [$vvi->id, $lpb->id, $lpz->id, $exp->id];
        });
        tenancy()->end();
    }

    public function test_tarjetas_por_servicio_con_desglose_seguro_zona_y_cobertura(): void
    {
        $this->preparar('test-cli-cotizador');
        $t = $this->registrarPersona();
        $c = "{$this->base}/cli/cotizar";
        $base = ['origen' => ['ciudad_id' => $this->vvi], 'destino' => ['ciudad_id' => $this->lpb],
            'piezas' => [['tipo_embalaje' => 'CAJA', 'peso_kg' => 1.5, 'largo_cm' => 30, 'ancho_cm' => 20, 'alto_cm' => 15]]];

        $this->como($t)->postJson($c, ['origen' => [], 'piezas' => []])->assertUnprocessable()->assertJsonValidationErrors(['origen', 'destino', 'piezas']);
        // Un sobre: sin medidas y hasta 1 kg.
        $this->como($t)->postJson($c, [...$base, 'piezas' => [['tipo_embalaje' => 'SOBRE', 'peso_kg' => 1.5]]])->assertUnprocessable()
            ->assertJsonValidationErrors('piezas.0.peso_kg');

        // Volumétrico 30×20×15/5000 = 1,8 kg > real 1,5 → tarifable 2 (medio kilo hacia arriba): tarifa 30 + combustible 10 %.
        // Estándar no hace esa ruta; Interno no se ofrece.
        $r = $this->como($t)->postJson($c, $base)->assertOk()
            ->assertJsonCount(2, 'data.servicios')
            ->assertJsonPath('data.servicios.0.servicio.codigo', 'EXP')->assertJsonPath('data.servicios.0.disponible', true)
            ->assertJsonPath('data.servicios.0.total', 33)->assertJsonPath('data.servicios.0.desglose.flete', 30)
            ->assertJsonPath('data.servicios.0.desglose.recargos.0.nombre', 'Combustible')
            ->assertJsonPath('data.servicios.0.peso_volumetrico_kg', 1.8)->assertJsonPath('data.servicios.0.peso_tarifable_kg', 2)
            ->assertJsonPath('data.servicios.1.servicio.codigo', 'STD')->assertJsonPath('data.servicios.1.motivo', 'SIN_TARIFA')
            ->assertJsonPath('data.servicios.1.total', null)->assertJsonPath('data.destino.cobertura', true);
        $this->assertNotNull($r->json('data.servicios.0.fecha_estimada'));

        // Sobre: las medidas se ignoran. Piezas iguales con `cantidad`.
        $this->como($t)->postJson($c, [...$base, 'piezas' => [['tipo_embalaje' => 'SOBRE', 'peso_kg' => 0.3, 'largo_cm' => 90, 'ancho_cm' => 90, 'alto_cm' => 90]]])
            ->assertOk()->assertJsonPath('data.servicios.0.peso_volumetrico_kg', null)->assertJsonPath('data.servicios.0.peso_tarifable_kg', 0.5);
        $this->como($t)->postJson($c, [...$base, 'piezas' => [['tipo_embalaje' => 'CAJA', 'peso_kg' => 2, 'cantidad' => 3]]])
            ->assertOk()->assertJsonPath('data.servicios.0.cantidad_piezas', 3)->assertJsonPath('data.servicios.0.peso_real_kg', 6);

        // Asegurado (1,5 % de 1000 = 15): Estándar no admite seguro.
        $this->como($t)->postJson($c, [...$base, 'seguro' => ['categoria' => 'ELECTRONICO', 'valor_asegurado' => 1000]])->assertOk()
            ->assertJsonPath('data.servicios.0.total', 48)->assertJsonPath('data.servicios.0.desglose.seguro', 15)
            ->assertJsonPath('data.servicios.1.motivo', 'SIN_SEGURO');

        // Punto en la zona extendida: recargo y chip; fuera de las zonas de La Paz: sin cobertura.
        $this->como($t)->postJson($c, [...$base, 'destino' => ['ciudad_id' => $this->lpb, 'lat' => -16.55, 'lng' => -68.05]])->assertOk()
            ->assertJsonPath('data.destino.zona.nombre', 'Mallasa')->assertJsonPath('data.servicios.0.zona_extendida', true)
            ->assertJsonPath('data.servicios.0.total', 48);
        $this->como($t)->postJson($c, [...$base, 'destino' => ['ciudad_id' => $this->lpb, 'lat' => -16.40, 'lng' => -68.15]])->assertOk()
            ->assertJsonPath('data.destino.cobertura', false)->assertJsonPath('data.servicios.0.motivo', 'SIN_COBERTURA');
        // Retira en la sucursal de La Paz: siempre hay cobertura.
        $this->como($t)->postJson($c, [...$base, 'destino' => ['sucursal_id' => $this->lpz]])->assertOk()
            ->assertJsonPath('data.destino.ciudad.id', $this->lpb)->assertJsonPath('data.servicios.0.total', 33);

        // Solo un servicio (paso 3 de la pre-guía).
        $this->como($t)->postJson($c, [...$base, 'servicio_id' => $this->exp])->assertOk()->assertJsonCount(1, 'data.servicios');
        $this->como($t)->postJson($c, [...$base, 'servicio_id' => 99999])->assertUnprocessable()->assertJsonValidationErrors('servicio_id');
    }

    public function test_desde_y_hacia_la_libreta_y_con_la_cuenta_pendiente(): void
    {
        $this->preparar('test-cli-cotizador-libreta');
        $t = $this->registrarPersona('6543210', '71234567', ['direccion' => [
            'alias' => 'Casa', 'ciudad_id' => $this->vvi, 'calle' => 'Los Pinos', 'lat' => -17.75, 'lng' => -63.15,
        ]]);
        $casa = $this->como($t)->getJson("{$this->base}/cli/direcciones")->json('data.0.id');
        $ana = $this->como($t)->postJson("{$this->base}/cli/destinatarios", ['nombre' => 'Ana', 'celular' => '76543298', 'direcciones' => [[
            'ciudad_id' => $this->lpb, 'calle' => 'Mallasa', 'referencia' => 'Portón', 'lat' => -16.55, 'lng' => -68.05,
        ]]])->assertCreated()->json('data.direcciones.0.id');

        $this->como($t)->postJson("{$this->base}/cli/cotizar", ['origen' => ['direccion_id' => $casa], 'destino' => ['direccion_id' => $ana],
            'piezas' => [['peso_kg' => 1]]])->assertOk()
            ->assertJsonPath('data.origen.ciudad.id', $this->vvi)->assertJsonPath('data.destino.zona.codigo', 'LP-EXT')
            ->assertJsonPath('data.servicios.0.total', 48); // 30 + 3 combustible + 15 zona extendida

        // Una dirección de otro cliente no se puede usar.
        $this->travel(46)->seconds();
        $otro = $this->registrarPersona('7777777', '70000001');
        $this->como($otro)->postJson("{$this->base}/cli/cotizar", ['origen' => ['direccion_id' => $casa], 'destino' => ['ciudad_id' => $this->lpb],
            'piezas' => [['peso_kg' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('origen.direccion_id');

        // Con la cuenta pendiente se puede cotizar ("Cotizar mientras tanto").
        $this->tenant->run(fn () => Cliente::query()->update(['estado' => 'PENDIENTE']));
        tenancy()->end();
        $this->como($otro)->postJson("{$this->base}/cli/cotizar", ['origen' => ['ciudad_id' => $this->vvi], 'destino' => ['ciudad_id' => $this->lpb],
            'piezas' => [['peso_kg' => 1]]])->assertOk()->assertJsonPath('data.servicios.0.total', 33);
    }

    public function test_fecha_estimada_segun_hora_de_corte(): void
    {
        $this->preparar('test-cli-cotizador-fecha');
        $cuerpo = ['origen' => ['ciudad_id' => $this->vvi], 'destino' => ['ciudad_id' => $this->lpb], 'piezas' => [['peso_kg' => 1]], 'servicio_id' => $this->exp];

        // Martes 10:00 (antes del corte de las 17:00) + 24 h = miércoles.
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $t = $this->registrarPersona(); // la sesión dura 12 h: se entra después de viajar
        $this->como($t)->postJson("{$this->base}/cli/cotizar", $cuerpo)->assertOk()->assertJsonPath('data.servicios.0.fecha_estimada', '2026-12-02');
        // Sábado 18:00 (después del corte): desde el domingo 08:00 + 24 h = lunes.
        $this->travelTo(Carbon::parse('2026-12-05 18:00:00'));
        $t = $this->registrarPersona('7777777', '70000001');
        $this->como($t)->postJson("{$this->base}/cli/cotizar", $cuerpo)->assertOk()->assertJsonPath('data.servicios.0.fecha_estimada', '2026-12-07');
    }
}
