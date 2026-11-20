<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Despacho;
use App\Models\Guia;
use App\Models\GuiaTramo;
use App\Models\Itinerario;
use App\Models\Manifiesto;
use App\Models\ManifiestoItem;
use App\Models\Pieza;
use App\Models\Transportista;
use App\Models\User;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 6 del plan de migración a STAGE-CARGO: transporte troncal y
 * manifiestos -- `transportista`+`itinerario`, `despacho`+`manifiesto`(+
 * `manifiesto_item`+`despacho_manifiesto`), `guia_tramo`+`fn_plan_tramos()`.
 * Esquema nuevo, verificado con sus 3 funciones reales de Postgres --
 * `Manifest`/`manifests` (T19) sigue siendo el activo en la API hoy.
 */
class TransporteTroncalDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_fn_plan_tramos_encuentra_el_camino_mas_rapido_por_un_hub(): void
    {
        $tenant = $this->createTenant('test-transporte-tramos');
        tenancy()->initialize($tenant);

        $origen = Branch::create(['name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x']);
        $hub = Branch::create(['name' => 'Cochabamba Hub', 'city' => 'Cochabamba', 'address' => 'y']);
        $destino = Branch::create(['name' => 'La Paz', 'city' => 'La Paz', 'address' => 'z']);

        $transportista = Transportista::create(['nombre' => 'Flota Propia', 'abreviatura' => 'PROPIA', 'tipo_transporte' => 'BUS']);
        Itinerario::create(['transportista_id' => $transportista->id, 'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $hub->id, 'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => '08:00', 'hora_corte' => '07:00', 'minutos_transito' => 300]);
        Itinerario::create(['transportista_id' => $transportista->id, 'sucursal_origen_id' => $hub->id, 'sucursal_destino_id' => $destino->id, 'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => '16:00', 'hora_corte' => '15:00', 'minutos_transito' => 240]);
        // Ruta directa, pero más lenta -- fn_plan_tramos tiene que preferir la de 2 tramos (540 min) sobre esta (600 min).
        Itinerario::create(['transportista_id' => $transportista->id, 'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id, 'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'hora_salida' => '06:00', 'hora_corte' => '05:00', 'minutos_transito' => 600]);

        $plan = GuiaTramo::planificar($origen->id, $destino->id);

        $this->assertCount(2, $plan);
        $this->assertSame($origen->id, $plan[0]->sucursal_desde_id);
        $this->assertSame($hub->id, $plan[0]->sucursal_hasta_id);
        $this->assertSame($hub->id, $plan[1]->sucursal_desde_id);
        $this->assertSame($destino->id, $plan[1]->sucursal_hasta_id);
    }

    public function test_recepcion_teorica_marca_transbordo_si_el_destino_final_no_es_esta_sucursal(): void
    {
        $tenant = $this->createTenant('test-transporte-recepcion');
        tenancy()->initialize($tenant);

        $origen = Branch::create(['name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x']);
        $hub = Branch::create(['name' => 'Cochabamba Hub', 'city' => 'Cochabamba', 'address' => 'y']);
        $destinoFinal = Branch::create(['name' => 'La Paz', 'city' => 'La Paz', 'address' => 'z']);

        $transportista = Transportista::create(['nombre' => 'Flota Propia', 'abreviatura' => 'PROPIA', 'tipo_transporte' => 'BUS']);
        $despacho = Despacho::create(['numero' => 1001, 'transportista_id' => $transportista->id, 'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $hub->id, 'salida_en' => now()]);
        $manifiesto = Manifiesto::create(['numero' => 5001, 'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destinoFinal->id]);
        $despacho->manifiestos()->attach($manifiesto->id, ['orden' => 1]);

        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destinoFinal->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $pieza = Pieza::create(['guia_id' => $guia->id]);
        ManifiestoItem::create(['manifiesto_id' => $manifiesto->id, 'pieza_id' => $pieza->id]);

        $admin = User::create(['name' => 'Op', 'email' => 'op@test-transporte-recepcion.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $recibidos = $despacho->recepcionTeorica($admin->id);

        $this->assertSame(1, $recibidos);
        $this->assertSame('EN_TRANSBORDO', $manifiesto->refresh()->estado, 'La Paz (destino final) no es Cochabamba (destino de este despacho) -> transbordo.');
        $this->assertSame('RECIBIDO_TEORICO', $manifiesto->items->first()->estado);
    }

    public function test_cerrar_recepcion_fisica_marca_faltante_lo_que_nunca_se_leyo(): void
    {
        $tenant = $this->createTenant('test-transporte-faltante');
        tenancy()->initialize($tenant);

        $origen = Branch::create(['name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x']);
        $destino = Branch::create(['name' => 'La Paz', 'city' => 'La Paz', 'address' => 'y']);
        $transportista = Transportista::create(['nombre' => 'Flota Propia', 'abreviatura' => 'PROPIA', 'tipo_transporte' => 'BUS']);
        $despacho = Despacho::create(['numero' => 2002, 'transportista_id' => $transportista->id, 'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id, 'salida_en' => now()]);
        $manifiesto = Manifiesto::create(['numero' => 6002, 'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id]);
        $despacho->manifiestos()->attach($manifiesto->id, ['orden' => 1]);

        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $pieza = Pieza::create(['guia_id' => $guia->id]);
        ManifiestoItem::create(['manifiesto_id' => $manifiesto->id, 'pieza_id' => $pieza->id]);

        $admin = User::create(['name' => 'Op', 'email' => 'op@test-transporte-faltante.test', 'password' => bcrypt('x'), 'role' => 'admin']);
        $despacho->recepcionTeorica($admin->id);

        // Nadie leyó la pieza físicamente -> queda FALTANTE al cerrar.
        $faltantes = $despacho->cerrarRecepcionFisica($admin->id);

        $this->assertSame(1, $faltantes);
        $this->assertSame('CON_DIFERENCIAS', $despacho->refresh()->estado);
        $this->assertSame('CON_DIFERENCIAS', $manifiesto->refresh()->estado);
        $this->assertSame('FALTANTE', $manifiesto->items->first()->refresh()->estado);
    }
}
