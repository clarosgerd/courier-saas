<?php

namespace Tests\Feature;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Ciudad;
use App\Models\Guia;
use App\Models\Pieza;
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
        // "Maria" (recipient_name pasado arriba) es una sola palabra -- no se abrevia.
        $this->assertSame('Maria', $response['recipient_name']);
        $this->assertCount(1, $response['piezas']);
        $this->assertSame('RUT', $response['piezas'][0]['estado']);

        $this->getJson('http://test-public-tracking.courier-saas.test/api/public/tracking/999999')
            ->assertStatus(404)
            ->assertJsonFragment(['message' => 'No se encontró ninguna guía o pieza con ese número.']);
    }

    /** Spec de pantallas (TRK-01): nunca el nombre completo del destinatario en un endpoint público. */
    public function test_el_tracking_abrevia_el_nombre_del_destinatario_de_dos_o_mas_palabras(): void
    {
        $tenant = $this->createTenant('test-public-abrevia');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'Juan', 'sender_phone' => '70000000', 'sender_address' => 'x',
            'recipient_name' => 'Ana Fernandez Lopez', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $numero = $guia->numero;

        tenancy()->end();

        $this->getJson("http://test-public-abrevia.courier-saas.test/api/public/tracking/{$numero}")
            ->assertOk()
            ->assertJsonPath('data.recipient_name', 'Ana F.');
    }

    /**
     * Charter 4.7: "consulta por número de guía o pieza". Spec de pantallas (TRK-01): si una guía
     * con varias piezas tiene estados distintos, hay que poder armar una "tabla por pieza".
     */
    public function test_el_tracking_por_guia_expone_la_tabla_de_estados_por_pieza(): void
    {
        $tenant = $this->createTenant('test-public-tabla-piezas');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'Juan', 'sender_phone' => '70000000', 'sender_address' => 'x',
            'recipient_name' => 'Maria', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $pieza2 = Pieza::create(['guia_id' => $guia->id, 'estado' => 'ENT']);
        $numero = $guia->numero;
        $codigoPieza2 = $pieza2->codigo;

        tenancy()->end();

        $response = $this->getJson("http://test-public-tabla-piezas.courier-saas.test/api/public/tracking/{$numero}")
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $response['piezas']);
        $this->assertSame($codigoPieza2, $response['piezas'][1]['codigo']);
        $this->assertSame('ENT', $response['piezas'][1]['estado']);
    }

    public function test_el_tracking_por_codigo_de_pieza_devuelve_el_estado_de_esa_pieza_no_el_de_la_guia(): void
    {
        $tenant = $this->createTenant('test-public-por-pieza');
        tenancy()->initialize($tenant);

        $guia = (new CreateGuiaAction)->handle([
            'sender_name' => 'Juan', 'sender_phone' => '70000000', 'sender_address' => 'Secreta 1',
            'recipient_name' => 'Maria', 'recipient_phone' => '71111111', 'recipient_address' => 'Secreta 2',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        $pieza2 = Pieza::create(['guia_id' => $guia->id, 'estado' => 'ENT']);
        $numero = $guia->numero;
        $codigoPieza2 = $pieza2->codigo;

        tenancy()->end();

        // El codigo lleva un "/" literal (ver el `where('numero', '.+')` de la ruta) -- se manda
        // tal cual, no url-encodeado, igual que lo recibiria un consumidor real.
        $response = $this->getJson("http://test-public-por-pieza.courier-saas.test/api/public/tracking/{$codigoPieza2}")
            ->assertOk()
            ->json('data');

        $this->assertSame($codigoPieza2, $response['pieza_codigo']);
        $this->assertSame('ENT', $response['estado']);
        $this->assertSame($numero, $response['numero']);
        $this->assertArrayNotHasKey('sender_phone', $response);
        $this->assertArrayNotHasKey('recipient_address', $response);

        $this->getJson('http://test-public-por-pieza.courier-saas.test/api/public/tracking/EMP-99999999-1/1')
            ->assertStatus(404);
    }

    public function test_branding_expone_name_custom_domain_y_branding_config_sin_login(): void
    {
        $tenant = $this->createTenant('test-public-branding');
        $tenant->update([
            'name' => 'Empresa Ejemplo',
            'custom_domain' => 'www.empresa-ejemplo.com',
            'branding_config' => ['color_primario' => '#112233', 'logo_url' => 'https://x/logo.png'],
        ]);

        $response = $this->getJson('http://test-public-branding.courier-saas.test/api/public/branding')
            ->assertOk()
            ->json('data');

        $this->assertSame('Empresa Ejemplo', $response['name']);
        $this->assertSame('www.empresa-ejemplo.com', $response['custom_domain']);
        // jsonb de Postgres no garantiza el orden de las claves al guardar/leer -- assertEquals,
        // no assertSame (que en PHP compara arrays con === y eso incluye el orden).
        $this->assertEquals(['color_primario' => '#112233', 'logo_url' => 'https://x/logo.png'], $response['branding_config']);
        $this->assertArrayNotHasKey('sin_credentials', $response);
        $this->assertArrayNotHasKey('qr_gateway_config', $response);
    }

    /**
     * Comportamiento ya existente (no nuevo acá): `RejectSuspendedTenant` corre para todo el grupo
     * `api`, incluido `prefix('public')` -- una empresa suspendida ya no puede cargar ni cotizador
     * ni tracking hoy. Este test lo fija para que un cambio futuro a esa decisión sea un diff
     * visible, no un olvido.
     */
    public function test_branding_da_403_si_la_empresa_esta_suspendida(): void
    {
        $tenant = $this->createTenant('test-public-suspendida');
        $tenant->update(['status' => 'suspended']);

        $this->getJson('http://test-public-suspendida.courier-saas.test/api/public/branding')
            ->assertStatus(403);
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
