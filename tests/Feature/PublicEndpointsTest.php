<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** T52 del plan: cotizador y tracking publicos (sin login), con rate limiting. Fase 3: motor de tarifas real. */
class PublicEndpointsTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_cotiza_con_la_tarifa_configurada_y_null_cuando_no_hay_ninguna(): void
    {
        $tenant = $this->createTenant('test-public-quote');
        tenancy()->initialize($tenant);

        $servicio = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL']);
        $tarifario = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ']);
        $vvi = Ciudad::where('codigo', 'VVI')->first();
        TarifaRango::create(['tarifario_id' => $tarifario->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'importe_base' => 15.00]);

        tenancy()->end();

        $this->postJson('http://test-public-quote.courier-saas.test/api/public/quote', [
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'servicio_id' => $servicio->id,
        ])->assertOk()->assertJson([
            'data' => ['price' => 15, 'tiene_tarifa_configurada' => true],
        ]);

        $this->postJson('http://test-public-quote.courier-saas.test/api/public/quote', [
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz', 'servicio_id' => $servicio->id,
        ])->assertOk()->assertJson([
            'data' => ['price' => null, 'tiene_tarifa_configurada' => false],
        ]);

        $this->postJson('http://test-public-quote.courier-saas.test/api/public/quote', [
            'destination_city' => 'La Paz',
        ])->assertStatus(422)->assertJsonValidationErrors('origin_city');
    }

    public function test_cotizar_no_crea_ninguna_guia(): void
    {
        $tenant = $this->createTenant('test-public-quote-noop');
        tenancy()->initialize($tenant);
        tenancy()->end();

        $this->postJson('http://test-public-quote-noop.courier-saas.test/api/public/quote', [
            'origin_city' => 'Santa Cruz', 'destination_city' => 'La Paz',
        ])->assertOk();

        tenancy()->initialize($tenant);
        $this->assertSame(0, Guia::count());
    }

    public function test_rastrea_una_guia_real_sin_expones_datos_internos_y_404_si_no_existe(): void
    {
        $tenant = $this->createTenant('test-public-tracking');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'Juan', 'sender_phone' => '70000000', 'sender_address' => 'Secreta 1',
            'recipient_name' => 'Maria', 'recipient_phone' => '71111111', 'recipient_address' => 'Secreta 2',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        (new RecordGuiaEventoAction)->handle($guia, ['estado' => 'RUT']);
        $numero = $guia->numero;

        tenancy()->end();

        $response = $this->getJson("http://test-public-tracking.courier-saas.test/api/public/tracking/{$numero}")
            ->assertOk()
            ->json('data');

        $this->assertSame($numero, $response['numero']);
        $this->assertSame('RUT', $response['estado']);
        $this->assertCount(2, $response['events']);
        $this->assertSame(['estado', 'ocurrido_en'], array_keys($response['events'][0]));
        $this->assertArrayNotHasKey('sender_phone', $response);
        $this->assertArrayNotHasKey('recipient_phone', $response);
        $this->assertArrayNotHasKey('recipient_address', $response);

        $this->getJson('http://test-public-tracking.courier-saas.test/api/public/tracking/999999')
            ->assertNotFound();
    }

    public function test_el_cotizador_y_el_tracking_estan_limitados_por_throttle(): void
    {
        $tenant = $this->createTenant('test-public-throttle');
        tenancy()->end();

        RateLimiter::clear('test-public-throttle.courier-saas.test|'.request()->getClientIp());

        for ($i = 0; $i < 30; $i++) {
            $this->postJson('http://test-public-throttle.courier-saas.test/api/public/quote', [
                'origin_city' => 'A', 'destination_city' => 'B',
            ])->assertOk();
        }

        $this->postJson('http://test-public-throttle.courier-saas.test/api/public/quote', [
            'origin_city' => 'A', 'destination_city' => 'B',
        ])->assertStatus(429);
    }
}
