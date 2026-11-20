<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Despacho;
use App\Models\Guia;
use App\Models\InspeccionSeguridad;
use App\Models\Transportista;
use App\Models\User;
use App\Models\Vuelo;
use App\Models\VueloReserva;
use Illuminate\Database\QueryException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 10 del plan de migración a STAGE-CARGO (StageAIR, F3 del documento
 * guía): `vuelo`+`vuelo_reserva` con `fn_valida_seguridad_vuelo()` real, y
 * `inspeccion_seguridad`. Cierra el FK diferido `despacho.vuelo_id` (abierto
 * desde la fase 6). Es la última fase del plan de 10.
 */
class StageAirDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuiaAerea(): array
    {
        $origen = Branch::create(['name' => 'Aeropuerto VVI', 'city' => 'Santa Cruz', 'address' => 'x', 'tipo' => 'AEROPUERTO']);
        $destino = Branch::create(['name' => 'Aeropuerto LPB', 'city' => 'La Paz', 'address' => 'y', 'tipo' => 'AEROPUERTO']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);

        return [$origen, $destino, $cliente, $guia];
    }

    public function test_vuelo_se_crea_programado_y_admite_reservas(): void
    {
        $tenant = $this->createTenant('test-stageair-reserva');
        tenancy()->initialize($tenant);

        [$origen, $destino, , $guia] = $this->crearGuiaAerea();
        $vuelo = Vuelo::create([
            'numero_vuelo' => 'BX101', 'fecha' => now()->toDateString(), 'origen_id' => $origen->id, 'destino_id' => $destino->id,
            'salida_prog' => now()->addHours(2), 'llegada_prog' => now()->addHours(4), 'capacidad_kg' => 5000,
        ]);
        $reserva = VueloReserva::create(['vuelo_id' => $vuelo->id, 'guia_id' => $guia->id, 'piezas' => 1, 'peso_kg' => 10]);

        $this->assertSame('PROGRAMADO', $vuelo->estado);
        $this->assertSame('RESERVADA', $reserva->estado);
        $this->assertSame($guia->id, $reserva->guia->id);
    }

    public function test_confirmar_una_reserva_sin_inspeccion_ni_expedidor_conocido_se_rechaza(): void
    {
        $tenant = $this->createTenant('test-stageair-sin-seguridad');
        tenancy()->initialize($tenant);

        [$origen, $destino, , $guia] = $this->crearGuiaAerea();
        $vuelo = Vuelo::create([
            'numero_vuelo' => 'BX101', 'fecha' => now()->toDateString(), 'origen_id' => $origen->id, 'destino_id' => $destino->id,
            'salida_prog' => now()->addHours(2), 'llegada_prog' => now()->addHours(4), 'capacidad_kg' => 5000,
        ]);
        $reserva = VueloReserva::create(['vuelo_id' => $vuelo->id, 'guia_id' => $guia->id, 'piezas' => 1, 'peso_kg' => 10]);

        $this->expectException(QueryException::class);
        $reserva->update(['estado' => 'CONFIRMADA']);
    }

    public function test_una_inspeccion_de_seguridad_aprobada_habilita_confirmar_la_reserva(): void
    {
        $tenant = $this->createTenant('test-stageair-inspeccion-ok');
        tenancy()->initialize($tenant);

        [$origen, $destino, , $guia] = $this->crearGuiaAerea();
        $user = User::create(['name' => 'Operador', 'email' => 'operador@test.com', 'password' => bcrypt('x')]);
        $vuelo = Vuelo::create([
            'numero_vuelo' => 'BX101', 'fecha' => now()->toDateString(), 'origen_id' => $origen->id, 'destino_id' => $destino->id,
            'salida_prog' => now()->addHours(2), 'llegada_prog' => now()->addHours(4), 'capacidad_kg' => 5000,
        ]);
        $reserva = VueloReserva::create(['vuelo_id' => $vuelo->id, 'guia_id' => $guia->id, 'piezas' => 1, 'peso_kg' => 10]);
        InspeccionSeguridad::create(['guia_id' => $guia->id, 'metodo' => 'RAYOS_X', 'resultado' => 'APROBADA', 'inspector_id' => $user->id]);

        $reserva->update(['estado' => 'CONFIRMADA']);

        $this->assertSame('CONFIRMADA', $reserva->refresh()->estado);
    }

    public function test_un_cliente_expedidor_conocido_vigente_tambien_habilita_confirmar_sin_inspeccion(): void
    {
        $tenant = $this->createTenant('test-stageair-expedidor-conocido');
        tenancy()->initialize($tenant);

        $origen = Branch::create(['name' => 'Aeropuerto VVI', 'city' => 'Santa Cruz', 'address' => 'x', 'tipo' => 'AEROPUERTO']);
        $destino = Branch::create(['name' => 'Aeropuerto LPB', 'city' => 'La Paz', 'address' => 'y', 'tipo' => 'AEROPUERTO']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR', 'expedidor_conocido' => true, 'expedidor_conocido_vence' => now()->addMonths(6)]);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $vuelo = Vuelo::create([
            'numero_vuelo' => 'BX101', 'fecha' => now()->toDateString(), 'origen_id' => $origen->id, 'destino_id' => $destino->id,
            'salida_prog' => now()->addHours(2), 'llegada_prog' => now()->addHours(4), 'capacidad_kg' => 5000,
        ]);
        $reserva = VueloReserva::create(['vuelo_id' => $vuelo->id, 'guia_id' => $guia->id, 'piezas' => 1, 'peso_kg' => 10]);

        $reserva->update(['estado' => 'CONFIRMADA']);

        $this->assertSame('CONFIRMADA', $reserva->refresh()->estado);
    }

    public function test_inspeccion_de_seguridad_exige_guia_o_contenedor_no_ambos_ni_ninguno(): void
    {
        $tenant = $this->createTenant('test-stageair-inspeccion-check');
        tenancy()->initialize($tenant);

        $user = User::create(['name' => 'Operador', 'email' => 'operador2@test.com', 'password' => bcrypt('x')]);

        $this->expectException(QueryException::class);
        InspeccionSeguridad::create(['metodo' => 'MANUAL', 'resultado' => 'APROBADA', 'inspector_id' => $user->id]);
    }

    public function test_despacho_se_asocia_a_su_vuelo_fk_cerrado_desde_la_fase_6(): void
    {
        $tenant = $this->createTenant('test-stageair-despacho-vuelo');
        tenancy()->initialize($tenant);

        [$origen, $destino] = $this->crearGuiaAerea();
        $vuelo = Vuelo::create([
            'numero_vuelo' => 'BX101', 'fecha' => now()->toDateString(), 'origen_id' => $origen->id, 'destino_id' => $destino->id,
            'salida_prog' => now()->addHours(2), 'llegada_prog' => now()->addHours(4), 'capacidad_kg' => 5000,
        ]);
        $transportista = Transportista::create(['nombre' => 'LAB', 'abreviatura' => 'LAB', 'tipo_transporte' => 'AVION']);
        $despacho = Despacho::create([
            'numero' => 1, 'transportista_id' => $transportista->id, 'vuelo_id' => $vuelo->id,
            'sucursal_origen_id' => $origen->id, 'sucursal_destino_id' => $destino->id, 'salida_en' => now(),
        ]);

        $this->assertSame($vuelo->id, $despacho->vuelo->id);
        $this->assertSame($despacho->id, $vuelo->despachos->first()->id);
    }
}
