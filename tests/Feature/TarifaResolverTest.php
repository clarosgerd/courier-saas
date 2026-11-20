<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Recargo;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 3 del plan de migración a STAGE-CARGO: reemplaza RateResolutionTest
 * (motor de tarifas viejo, `rates`/4 estrategias, congelado desde esta fase)
 * -- ahora contra `servicio`/`tarifario`/`tarifa_rango`/`recargo` reales.
 */
class TarifaResolverTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearServicioYTarifario(string $metodo = 'MATRIZ'): array
    {
        $servicio = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL']);
        $tarifario = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => $metodo]);

        return [$servicio, $tarifario];
    }

    public function test_resuelve_por_matriz_de_rango_de_peso(): void
    {
        $tenant = $this->createTenant('test-tarifa-matriz');
        tenancy()->initialize($tenant);

        [$servicio, $tarifario] = $this->crearServicioYTarifario();
        $vvi = Ciudad::where('codigo', 'VVI')->first();
        $lpb = Ciudad::where('codigo', 'LPB')->first();

        TarifaRango::create([
            'tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id,
            'peso_desde' => 0, 'peso_hasta' => 5, 'importe_base' => 30, 'importe_kg_adicional' => 0,
        ]);
        TarifaRango::create([
            'tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id,
            'peso_desde' => 5, 'peso_hasta' => null, 'importe_base' => 30, 'importe_kg_adicional' => 8,
        ]);

        $liviana = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'La Paz'), 'servicio_id' => $servicio->id, 'weight_kg' => 3,
        ]);
        $this->assertSame('30.00', $liviana->importe_flete);

        // 10kg: peso_desde del segundo rango es 5, kg adicional = 10-5=5 -> 30 + 5*8 = 70.
        $pesada = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'La Paz'), 'servicio_id' => $servicio->id, 'weight_kg' => 10,
        ]);
        $this->assertSame('70.00', $pesada->importe_flete);
        $this->assertSame('10.00', $pesada->peso_tarifable_kg);
    }

    public function test_sin_rango_que_cubra_el_peso_no_cobra_nada(): void
    {
        $tenant = $this->createTenant('test-tarifa-sin-rango');
        tenancy()->initialize($tenant);

        [$servicio, $tarifario] = $this->crearServicioYTarifario();
        $vvi = Ciudad::where('codigo', 'VVI')->first();
        TarifaRango::create([
            'tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id,
            'peso_desde' => 0, 'peso_hasta' => 5, 'importe_base' => 20,
        ]);

        // Destino distinto (La Paz) -- ningún rango cubre esa ruta.
        $guia = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'La Paz'), 'servicio_id' => $servicio->id,
        ]);
        $this->assertSame('0.00', $guia->importe_flete);
    }

    public function test_recargo_porcentaje_sobre_cod_solo_aplica_si_la_guia_es_cod(): void
    {
        $tenant = $this->createTenant('test-tarifa-recargo-cod');
        tenancy()->initialize($tenant);

        [$servicio, $tarifario] = $this->crearServicioYTarifario();
        $vvi = Ciudad::where('codigo', 'VVI')->first();
        TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'importe_base' => 20]);
        Recargo::create(['codigo' => 'COD', 'nombre' => 'Contra entrega', 'tipo' => 'PORCENTAJE', 'valor' => 5, 'condicion' => ['solo_cod' => true, 'sobre' => 'monto_cod']]);

        $cod = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'Santa Cruz'), 'servicio_id' => $servicio->id,
            'payment_type' => 'cod', 'cod_amount' => 200,
        ]);
        // 20 (flete) + 5% de 200 (cod) = 20 + 10 = 30.
        $this->assertSame('10.00', $cod->importe_recargos);
        $this->assertSame('30.00', $cod->importe_total);

        $prepagado = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'Santa Cruz'), 'servicio_id' => $servicio->id,
        ]);
        $this->assertSame('0.00', $prepagado->importe_recargos);
        $this->assertSame('20.00', $prepagado->importe_total);
    }

    public function test_recargo_monto_fijo_por_sobredimension(): void
    {
        $tenant = $this->createTenant('test-tarifa-recargo-sobredimension');
        tenancy()->initialize($tenant);

        [$servicio, $tarifario] = $this->crearServicioYTarifario();
        $vvi = Ciudad::where('codigo', 'VVI')->first();
        TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'importe_base' => 20]);
        Recargo::create(['codigo' => 'SOBREDIM', 'nombre' => 'Sobredimensión', 'tipo' => 'MONTO', 'valor' => 15, 'condicion' => ['largo_cm_mayor' => 120]]);

        $grande = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'Santa Cruz'), 'servicio_id' => $servicio->id, 'length_cm' => 150, 'width_cm' => 10, 'height_cm' => 10,
        ]);
        $this->assertSame('15.00', $grande->importe_recargos);

        $normal = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'Santa Cruz'), 'servicio_id' => $servicio->id, 'length_cm' => 50, 'width_cm' => 10, 'height_cm' => 10,
        ]);
        $this->assertSame('0.00', $normal->importe_recargos);
    }

    public function test_el_tarifario_del_cliente_pisa_al_tarifario_general_del_servicio(): void
    {
        $tenant = $this->createTenant('test-tarifa-cliente-override');
        tenancy()->initialize($tenant);

        [$servicio, $tarifarioGeneral] = $this->crearServicioYTarifario();
        $vvi = Ciudad::where('codigo', 'VVI')->first();
        TarifaRango::create(['tarifario_id' => $tarifarioGeneral->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'importe_base' => 50]);

        $tarifarioCliente = Tarifario::create(['nombre' => 'VIP Cliente X', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ']);
        TarifaRango::create(['tarifario_id' => $tarifarioCliente->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'importe_base' => 9.99]);

        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'X', 'canal_alta' => 'MOSTRADOR', 'tarifario_id' => $tarifarioCliente->id]);

        $guia = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'Santa Cruz'), 'servicio_id' => $servicio->id, 'cliente_id' => $cliente->id,
        ]);

        $this->assertSame('9.99', $guia->importe_flete);
    }

    private function baseGuia(string $origin, string $destination): array
    {
        return [
            'sender_name' => 'X', 'sender_phone' => (string) random_int(10000000, 99999999), 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => $origin, 'destination_city' => $destination,
        ];
    }
}
