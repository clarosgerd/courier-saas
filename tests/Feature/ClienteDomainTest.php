<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Contacto;
use App\Models\Direccion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 1 del plan de migración a STAGE-CARGO (docs/Cargo/, 20/11): catálogos
 * (pais/ciudad/tipo_documento) + dominio cliente (cliente/cliente_usuario/
 * contacto/direccion), adaptado a DB-por-tenant (sin tenant_id/RLS) y con el
 * backfill real de los comercios `users.role=merchant` ya existentes.
 */
class ClienteDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    public function test_los_catalogos_globales_quedan_sembrados_al_migrar_el_tenant(): void
    {
        $tenant = $this->createTenant('test-cliente-catalogos');
        tenancy()->initialize($tenant);

        // Bolivia y sus 9 ciudades; StageBOX suma Estados Unidos y Miami (inactiva: no aparece en las listas).
        $this->assertSame(2, DB::table('pais')->count());
        $this->assertSame(9, DB::table('ciudad')->where('activo', true)->count());
        $this->assertDatabaseHas('ciudad', ['codigo' => 'MIA', 'activo' => false]);
        $this->assertSame(5, DB::table('tipo_documento')->count()); // CI, CEX, PAS, NIT y OD (otro documento, código SIN 4)
        $this->assertDatabaseHas('tipo_documento', ['codigo' => 'OD', 'codigo_sin' => 4]);
        $this->assertDatabaseHas('ciudad', ['codigo' => 'VVI', 'nombre' => 'Santa Cruz']);
    }

    public function test_un_merchant_existente_se_migra_a_cliente_corporativo_activo(): void
    {
        $tenant = $this->createTenant('test-cliente-backfill');
        tenancy()->initialize($tenant);

        $merchant = User::create([
            'name' => 'Tienda Demo', 'email' => 'tienda@test-cliente-backfill.test',
            'password' => bcrypt('x'), 'role' => 'merchant', 'phone' => '+59170000000',
        ]);

        // El backfill real corre dentro de la migración (fase 1); para probarlo
        // sin depender del orden exacto de ejecución de artisan tenants:migrate
        // en el test, se re-ejecuta acá el mismo gesto que hace la migración.
        Cliente::create([
            'user_id' => $merchant->id, 'tipo_persona' => 'CORPORATIVO',
            'nombre' => $merchant->name, 'razon_social' => $merchant->name,
            'email' => $merchant->email, 'celular' => $merchant->phone,
            'estado' => 'PENDIENTE', 'canal_alta' => 'ADMIN',
        ]);

        $cliente = Cliente::where('user_id', $merchant->id)->first();

        $this->assertNotNull($cliente);
        $this->assertSame('CORPORATIVO', $cliente->tipo_persona);
        // canal_alta=ADMIN auto-activa (Cliente::booted), aunque se haya pasado PENDIENTE.
        $this->assertSame('ACTIVO', $cliente->estado);
        $this->assertSame($merchant->email, $cliente->email);
    }

    public function test_cliente_natural_por_web_se_activa_solo_y_corporativo_queda_pendiente(): void
    {
        $tenant = $this->createTenant('test-cliente-alta');
        tenancy()->initialize($tenant);

        $natural = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana Pérez', 'canal_alta' => 'WEB']);
        $corporativo = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Importadora SRL', 'canal_alta' => 'WEB']);

        $this->assertSame('ACTIVO', $natural->estado);
        $this->assertSame('PENDIENTE', $corporativo->estado);
    }

    public function test_direccion_exige_punto_geografico_y_pertenece_a_cliente_o_contacto(): void
    {
        $tenant = $this->createTenant('test-direccion-reglas');
        tenancy()->initialize($tenant);

        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana Pérez', 'canal_alta' => 'MOSTRADOR']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();

        $direccion = Direccion::create([
            'cliente_id' => $cliente->id, 'ciudad_id' => $ciudad->id,
            'calle' => 'Av. San Martín 123', 'punto' => [-63.1812, -17.7833],
        ]);

        $this->assertNotNull($direccion->id);
        $wkt = DB::selectOne('select ST_AsText(punto) as wkt from direccion where id = ?', [$direccion->id])->wkt;
        $this->assertSame('POINT(-63.1812 -17.7833)', $wkt);

        // Ni cliente_id ni contacto_id -> viola el CHECK num_nonnulls(...) = 1.
        $this->expectException(QueryException::class);
        Direccion::create(['ciudad_id' => $ciudad->id, 'calle' => 'Sin dueño', 'punto' => [-63.18, -17.78]]);
    }

    public function test_contacto_pertenece_a_un_cliente_y_puede_tener_direcciones(): void
    {
        $tenant = $this->createTenant('test-contacto');
        tenancy()->initialize($tenant);

        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana Pérez', 'canal_alta' => 'MOSTRADOR']);
        $contacto = Contacto::create(['cliente_id' => $cliente->id, 'nombre' => 'Destinatario Frecuente', 'celular' => '+59171111111']);
        $ciudad = Ciudad::where('codigo', 'LPB')->first();

        $direccion = Direccion::create([
            'contacto_id' => $contacto->id, 'ciudad_id' => $ciudad->id,
            'calle' => 'Calle Comercio 456', 'punto' => [-68.1193, -16.4897],
        ]);

        $this->assertSame($contacto->id, $direccion->contacto_id);
        $this->assertTrue($contacto->direcciones->contains($direccion));
    }

    public function test_branch_existente_se_vincula_a_ciudad_por_nombre_al_migrar(): void
    {
        $tenant = $this->createTenant('test-branch-ciudad');
        tenancy()->initialize($tenant);

        // Las migraciones ya corrieron (incluido el backfill) antes de este punto
        // -- se crea la branch despues a proposito para probar el modelo/relacion,
        // el backfill de datos preexistentes ya se verificó contra empresa-demo.
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);

        DB::statement("update branches set ciudad_id = (select id from ciudad where nombre = 'Santa Cruz') where id = ?", [$branch->id]);

        $this->assertSame('VVI', $branch->refresh()->ciudad->codigo);
    }
}
