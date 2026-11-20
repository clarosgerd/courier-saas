<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Models\Ciudad;
use App\Models\Rate;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** Fase 2b: retyped a Guia (reemplaza Shipment). Mismo motor de tarifas (RateResolver), mismas 4 estrategias. */
class RateResolutionTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_resuelve_importe_flete_con_sin_y_con_tarifa_explicita(): void
    {
        $tenant = $this->createTenant('test-rates');
        tenancy()->initialize($tenant);

        Rate::create(['type' => 'zone', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'price' => 12.00]);

        $conTarifa = (new CreateGuiaAction)->handle($this->baseGuia('Santa Cruz', 'Santa Cruz'));
        $this->assertSame('12.00', $conTarifa->importe_flete);

        // Oruro no tiene tarifa de zona configurada hacia Santa Cruz -> 0.
        $sinTarifa = (new CreateGuiaAction)->handle($this->baseGuia('Santa Cruz', 'Oruro'));
        $this->assertSame('0.00', $sinTarifa->importe_flete);
    }

    public function test_tarifa_interdepartamental_cobra_por_peso_con_minimo_de_1kg(): void
    {
        $tenant = $this->createTenant('test-rates-inter');
        tenancy()->initialize($tenant);

        Rate::create(['type' => 'interdepartamental', 'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'price_per_kg' => 15.00]);

        $con3kg = (new CreateGuiaAction)->handle([...$this->baseGuia('Santa Cruz', 'La Paz'), 'weight_kg' => 3]);
        $this->assertSame('45.00', $con3kg->importe_flete);

        // Sin weight_kg cargado, se cobra el minimo de 1kg (no 0).
        $sinPeso = (new CreateGuiaAction)->handle($this->baseGuia('Santa Cruz', 'La Paz'));
        $this->assertSame('15.00', $sinPeso->importe_flete);

        // Mismo departamento (no interdepartamental) no dispara esta estrategia,
        // aunque las ciudades sean distintas -- cae a zona (sin tarifa, 0). El
        // catálogo sembrado (fase 1) trae solo 1 ciudad por departamento, así que
        // para este caso se agrega una segunda ciudad real del mismo departamento.
        Ciudad::create(['codigo' => 'MTR', 'nombre' => 'Montero', 'departamento' => 'Santa Cruz', 'pais_codigo' => 'BO']);
        $mismoDepto = (new CreateGuiaAction)->handle($this->baseGuia('Santa Cruz', 'Montero'));
        $this->assertSame('0.00', $mismoDepto->importe_flete);
    }

    public function test_tarifa_volumetrica_cobra_el_mayor_entre_peso_real_y_volumetrico(): void
    {
        $tenant = $this->createTenant('test-rates-volumen');
        tenancy()->initialize($tenant);

        Rate::create(['type' => 'volumetric', 'price_per_kg' => 20.00, 'volumetric_divisor' => 5000]);

        // 50x40x30cm / 5000 = 12kg volumetrico, gana al peso real (2kg).
        $grandeYLiviano = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'Santa Cruz'),
            'weight_kg' => 2, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30,
        ]);
        $this->assertSame('240.00', $grandeYLiviano->importe_flete);

        // 10x10x10cm / 5000 = 0.2kg volumetrico, el peso real (5kg) gana.
        $chicoYPesado = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'Santa Cruz'),
            'weight_kg' => 5, 'length_cm' => 10, 'width_cm' => 10, 'height_cm' => 10,
        ]);
        $this->assertSame('100.00', $chicoYPesado->importe_flete);
    }

    public function test_tarifa_plana_por_cliente_pisa_a_las_demas_estrategias(): void
    {
        $tenant = $this->createTenant('test-rates-flat');
        tenancy()->initialize($tenant);

        $comercio = User::create(['name' => 'Comercio Demo', 'email' => 'comercio@test-rates-flat.test', 'password' => bcrypt('x'), 'role' => 'merchant']);

        Rate::create(['type' => 'interdepartamental', 'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'price_per_kg' => 15.00]);
        Rate::create(['type' => 'volumetric', 'price_per_kg' => 20.00, 'volumetric_divisor' => 5000]);

        // Ruta interdepartamental de 100kg y 1m3 de volumen -- sin el flat, saldria
        // carisimo. Con el flat, el cliente paga su precio pactado y nada mas.
        $guia = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'La Paz'),
            'weight_kg' => 100, 'length_cm' => 100, 'width_cm' => 100, 'height_cm' => 100,
            'merchant_user_id' => $comercio->id,
        ]);
        Rate::create(['type' => 'flat', 'cliente_id' => $guia->cliente_id, 'price' => 7.50]);

        $guia = (new CreateGuiaAction)->handle([
            ...$this->baseGuia('Santa Cruz', 'La Paz'),
            'weight_kg' => 100, 'length_cm' => 100, 'width_cm' => 100, 'height_cm' => 100,
            'merchant_user_id' => $comercio->id,
        ]);
        $this->assertSame('7.50', $guia->importe_flete);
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
