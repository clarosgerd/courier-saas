<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\EventoTracking;
use App\Models\Guia;
use App\Models\Pieza;
use App\Models\RangoNumeracion;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 2 del plan de migración a STAGE-CARGO (docs/Cargo/, 20/11): `guia`+
 * `pieza`+`evento_tracking` reemplazando a `shipments`/`shipment_events`.
 * `shipments` sigue existiendo y funcionando igual (fase 2b, todavía no
 * hecha, corta la API para escribir en el esquema nuevo).
 */
class GuiaDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearClienteYSucursal(): array
    {
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana Pérez', 'canal_alta' => 'MOSTRADOR']);
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();

        return [$cliente, $branch, $ciudad];
    }

    public function test_guia_reserva_numero_y_digito_verificador_solos(): void
    {
        $tenant = $this->createTenant('test-guia-numero');
        tenancy()->initialize($tenant);
        [$cliente, $branch, $ciudad] = $this->crearClienteYSucursal();

        $guia1 = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $guia2 = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);

        $this->assertSame($guia1->numero + 1, $guia2->numero);
        $this->assertSame($guia1->numero % 7, $guia1->digito_verif);
        $this->assertSame('PRE', $guia1->estado);
        $this->assertNotEmpty($guia1->id); // uuid
    }

    public function test_pieza_genera_su_codigo_emp_guia_pieza_total_solo(): void
    {
        $tenant = $this->createTenant('test-pieza-codigo');
        tenancy()->initialize($tenant);
        [$cliente, $branch, $ciudad] = $this->crearClienteYSucursal();

        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
            'total_piezas' => 2,
        ]);

        $pieza1 = Pieza::create(['guia_id' => $guia->id]);
        $pieza2 = Pieza::create(['guia_id' => $guia->id]);

        $sigla = tenant()->siglaOperativa();
        $numero = str_pad((string) $guia->numero, 8, '0', STR_PAD_LEFT);
        $this->assertSame("{$sigla}-{$numero}-1/2", $pieza1->codigo);
        $this->assertSame("{$sigla}-{$numero}-2/2", $pieza2->codigo);
    }

    public function test_evento_tracking_es_inmutable_y_actualiza_el_estado_de_la_pieza(): void
    {
        $tenant = $this->createTenant('test-evento-inmutable');
        tenancy()->initialize($tenant);
        [$cliente, $branch, $ciudad] = $this->crearClienteYSucursal();

        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $pieza = Pieza::create(['guia_id' => $guia->id]);

        $evento = EventoTracking::create(['pieza_id' => $pieza->id, 'guia_id' => $guia->id, 'estado' => 'REC', 'ocurrido_en' => now()]);

        $this->assertSame('REC', $pieza->refresh()->estado);

        $evento->descripcion = 'editado';
        $this->expectException(QueryException::class);
        $evento->save();
    }

    public function test_evento_tracking_no_se_puede_borrar(): void
    {
        $tenant = $this->createTenant('test-evento-no-borra');
        tenancy()->initialize($tenant);
        [$cliente, $branch, $ciudad] = $this->crearClienteYSucursal();

        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $pieza = Pieza::create(['guia_id' => $guia->id]);
        $evento = EventoTracking::create(['pieza_id' => $pieza->id, 'guia_id' => $guia->id, 'estado' => 'REC', 'ocurrido_en' => now()]);

        $this->expectException(QueryException::class);
        $evento->delete();
    }

    public function test_sin_rango_configurado_todas_las_sucursales_comparten_el_mismo_correlativo_global(): void
    {
        $tenant = $this->createTenant('test-rango-sucursal');
        tenancy()->initialize($tenant);

        $sucursalA = Branch::create(['name' => 'A', 'city' => 'Santa Cruz', 'address' => 'x']);
        $sucursalB = Branch::create(['name' => 'B', 'city' => 'La Paz', 'address' => 'y']);

        // Bug real encontrado en la fase 4: si el resguardo "sin rango todavía"
        // creara uno DISTINTO por cada sucursal, las dos arrancarían en 1 y
        // chocarían contra el UNIQUE (tipo, numero) de `guia` (que no es por
        // sucursal). Por eso, sin una banda específica ya configurada a mano,
        // todas comparten un único correlativo global -- sigue siendo único.
        $numeroA1 = RangoNumeracion::reservarNumero('GUIA', $sucursalA->id);
        $numeroB1 = RangoNumeracion::reservarNumero('GUIA', $sucursalB->id);
        $numeroA2 = RangoNumeracion::reservarNumero('GUIA', $sucursalA->id);

        $this->assertSame([1, 2, 3], [$numeroA1, $numeroB1, $numeroA2]);
    }

    public function test_un_rango_especifico_ya_configurado_para_una_sucursal_se_usa_antes_que_el_global(): void
    {
        $tenant = $this->createTenant('test-rango-sucursal-configurado');
        tenancy()->initialize($tenant);

        $sucursalA = Branch::create(['name' => 'A', 'city' => 'Santa Cruz', 'address' => 'x']);
        // Banda administrada a mano, sin superponerse con el rango global (1..99999999).
        RangoNumeracion::create(['tipo' => 'GUIA', 'sucursal_id' => $sucursalA->id, 'desde' => 100000000, 'hasta' => 199999999, 'siguiente' => 100000000]);

        $numero = RangoNumeracion::reservarNumero('GUIA', $sucursalA->id);

        $this->assertSame(100000000, $numero);
    }

    public function test_migracion_de_shipments_resuelve_cliente_por_merchant_o_por_celular(): void
    {
        $tenant = $this->createTenant('test-migracion-shipments');
        tenancy()->initialize($tenant);

        $merchant = User::create(['name' => 'Tienda Y', 'email' => 'y@test-migracion-shipments.test', 'password' => bcrypt('x'), 'role' => 'merchant']);
        Cliente::create(['user_id' => $merchant->id, 'tipo_persona' => 'CORPORATIVO', 'nombre' => 'Tienda Y', 'razon_social' => 'Tienda Y', 'canal_alta' => 'ADMIN']);

        Shipment::create([
            'tracking_number' => 'MIG-1', 'merchant_id' => $merchant->id,
            'sender_name' => 'Tienda Y', 'sender_phone' => '79999999', 'sender_address' => 'x',
            'recipient_name' => 'Z', 'recipient_phone' => '2', 'recipient_address' => 'y',
            'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
        ]);
        Shipment::create([
            'tracking_number' => 'MIG-2',
            'sender_name' => 'Walk-in Sin Comercio', 'sender_phone' => '77777777', 'sender_address' => 'x',
            'recipient_name' => 'W', 'recipient_phone' => '3', 'recipient_address' => 'z',
            'origin_city' => 'Ciudad Que No Existe', 'destination_city' => 'La Paz',
        ]);

        $migracion = require database_path('migrations/tenant/2026_11_20_107000_migrate_shipments_to_guia_pieza.php');
        $migracion->up();

        $this->assertSame(2, Guia::count());
        $this->assertSame(2, Cliente::count()); // Tienda Y ya existía, Walk-in se creó nueva

        $guiaConMerchant = Guia::whereHas('cliente', fn ($q) => $q->where('nombre', 'Tienda Y'))->first();
        $this->assertNotNull($guiaConMerchant);

        $clienteWalkIn = Cliente::where('celular', '77777777')->first();
        $this->assertSame('NATURAL', $clienteWalkIn->tipo_persona);
        $this->assertSame('MOSTRADOR', $clienteWalkIn->canal_alta);

        // "Ciudad Que No Existe" no matchea ningún registro de `ciudad` -> cae al resguardo, no revienta.
        $guiaConCiudadDesconocida = Guia::whereHas('cliente', fn ($q) => $q->where('nombre', 'Walk-in Sin Comercio'))->first();
        $this->assertNotNull($guiaConCiudadDesconocida->ciudad_origen_id);
    }

    public function test_sin_shipments_la_migracion_no_crea_sucursal_de_resguardo(): void
    {
        $tenant = $this->createTenant('test-migracion-vacia');
        tenancy()->initialize($tenant);

        $migracion = require database_path('migrations/tenant/2026_11_20_107000_migrate_shipments_to_guia_pieza.php');
        $migracion->up();

        $this->assertSame(0, DB::table('branches')->count());
        $this->assertSame(0, Guia::count());
    }
}
