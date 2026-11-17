<?php

namespace Tests\Feature;

use App\Models\Rate;
use App\Models\Shipment;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class RateResolutionTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_resuelve_shipping_fee_con_sin_y_con_tarifa_explicita(): void
    {
        $tenant = $this->createTenant('test-rates');
        tenancy()->initialize($tenant);

        Rate::create(['origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'price' => 12.00]);

        $conTarifa = Shipment::create($this->baseShipment('Santa Cruz', 'Santa Cruz'));
        $this->assertSame('12.00', $conTarifa->shipping_fee);

        $sinTarifa = Shipment::create($this->baseShipment('Santa Cruz', 'Sucre'));
        $this->assertSame('0.00', $sinTarifa->shipping_fee);

        $explicito = Shipment::create([...$this->baseShipment('Santa Cruz', 'Santa Cruz'), 'shipping_fee' => 99.99]);
        $this->assertSame('99.99', $explicito->shipping_fee);

        tenancy()->end();
    }

    private function baseShipment(string $origin, string $destination): array
    {
        return [
            'tracking_number' => 'T-'.substr(uniqid(), -10),
            'sender_name' => 'X', 'sender_phone' => '1', 'sender_address' => 'x',
            'recipient_name' => 'Y', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => $origin, 'destination_city' => $destination,
        ];
    }
}
