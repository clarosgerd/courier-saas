<?php

namespace Tests\Feature;

use App\Models\ActaVehiculo;
use App\Models\Branch;
use App\Models\Calificacion;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Guia;
use App\Models\IntentoEntrega;
use App\Models\Jornada;
use App\Models\Pieza;
use App\Models\Ruta;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\User;
use App\Models\VentanaRecojo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 5 del plan de migración a STAGE-CARGO: operación de campo --
 * `jornada`, `ventana_recojo`+`solicitud_recojo`(+`solicitud_recojo_guia`),
 * `ruta`+`tarea`, `acta_vehiculo`, `intento_entrega`, `calificacion`.
 */
class OperacionCampoDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearClienteYDireccion(): array
    {
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'MOSTRADOR']);
        $direccion = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $ciudad->id, 'calle' => 'x', 'punto' => [-63.18, -17.78]]);

        return [$branch, $cliente, $direccion];
    }

    public function test_dias_semana_se_guarda_y_lee_como_array_de_postgres_no_json(): void
    {
        $tenant = $this->createTenant('test-operacion-dias-semana');
        tenancy()->initialize($tenant);

        [, $cliente, $direccion] = $this->crearClienteYDireccion();
        $ventana = VentanaRecojo::create([
            'cliente_id' => $cliente->id, 'direccion_id' => $direccion->id, 'tipo' => 'FIJO',
            'dias_semana' => [1, 3, 5], 'hora_desde' => '09:00', 'hora_hasta' => '12:00',
        ]);

        $this->assertSame([1, 3, 5], $ventana->refresh()->dias_semana);
        $this->assertSame('{1,3,5}', DB::selectOne('select dias_semana::text as v from ventana_recojo where id = ?', [$ventana->id])->v);
    }

    public function test_solicitud_recojo_fuera_de_la_ventana_asignada_se_rechaza(): void
    {
        $tenant = $this->createTenant('test-operacion-ventana');
        tenancy()->initialize($tenant);

        [$branch, $cliente, $direccion] = $this->crearClienteYDireccion();
        $lunes = Carbon::parse('next monday');
        VentanaRecojo::create([
            'cliente_id' => $cliente->id, 'direccion_id' => $direccion->id, 'tipo' => 'FIJO',
            'dias_semana' => [1, 2, 3, 4, 5], 'hora_desde' => '09:00', 'hora_hasta' => '12:00',
        ]);

        $dentro = SolicitudRecojo::create([
            'cliente_id' => $cliente->id, 'direccion_id' => $direccion->id, 'sucursal_id' => $branch->id,
            'ventana_desde' => $lunes->copy()->setTime(9, 30), 'ventana_hasta' => $lunes->copy()->setTime(11, 0),
        ]);
        $this->assertNotNull($dentro->refresh()->ventana_recojo_id);

        $this->expectException(QueryException::class);
        SolicitudRecojo::create([
            'cliente_id' => $cliente->id, 'direccion_id' => $direccion->id, 'sucursal_id' => $branch->id,
            'ventana_desde' => $lunes->copy()->setTime(14, 0), 'ventana_hasta' => $lunes->copy()->setTime(15, 0),
        ]);
    }

    public function test_fn_generar_recojos_programados_crea_uno_por_ventana_fija_vigente(): void
    {
        $tenant = $this->createTenant('test-operacion-programados');
        tenancy()->initialize($tenant);

        [, $cliente, $direccion] = $this->crearClienteYDireccion();
        $lunes = Carbon::parse('next monday')->addWeek();
        VentanaRecojo::create([
            'cliente_id' => $cliente->id, 'direccion_id' => $direccion->id, 'tipo' => 'FIJO',
            'dias_semana' => [$lunes->isoWeekday()], 'hora_desde' => '09:00', 'hora_hasta' => '12:00',
        ]);

        $generados = DB::selectOne('select fn_generar_recojos_programados(?) as n', [$lunes->toDateString()])->n;
        $this->assertSame(1, $generados);

        // Correrlo de nuevo para el mismo día no duplica.
        $generados2 = DB::selectOne('select fn_generar_recojos_programados(?) as n', [$lunes->toDateString()])->n;
        $this->assertSame(0, $generados2);
    }

    public function test_confirmar_preguia_crea_la_solicitud_pasa_la_guia_a_ras_y_deja_el_evento(): void
    {
        $tenant = $this->createTenant('test-operacion-confirmar');
        tenancy()->initialize($tenant);

        [$branch, $cliente, $direccion] = $this->crearClienteYDireccion();
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
            'direccion_recojo_id' => $direccion->id, 'estado' => 'PRE',
        ]);
        Pieza::create(['guia_id' => $guia->id]);

        $lunes = Carbon::parse('next monday');
        $solicitudId = $guia->confirmarPreguia($lunes->copy()->setTime(9, 30), $lunes->copy()->setTime(11, 0));

        $this->assertNotNull($solicitudId);
        $this->assertSame('RAS', $guia->refresh()->estado);
        $this->assertSame(['RAS'], $guia->eventos->pluck('estado')->all());
        $this->assertTrue($guia->solicitudesRecojo->contains('id', $solicitudId));
    }

    public function test_ciclo_de_tarea_con_ruta_acta_e_intento_de_entrega(): void
    {
        $tenant = $this->createTenant('test-operacion-tarea');
        tenancy()->initialize($tenant);

        [$branch, $cliente] = $this->crearClienteYDireccion();
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);
        $mensajero = User::create(['name' => 'M', 'email' => 'm@test-operacion-tarea.test', 'password' => bcrypt('x'), 'role' => 'mensajero']);

        $jornada = Jornada::create(['user_id' => $mensajero->id, 'sucursal_id' => $branch->id, 'fecha' => now()->toDateString(), 'inicio' => now()]);
        $ruta = Ruta::create(['jornada_id' => $jornada->id, 'user_id' => $mensajero->id, 'fecha' => now()->toDateString()]);
        $tarea = Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $guia->id, 'ruta_id' => $ruta->id, 'orden' => 1, 'user_id' => $mensajero->id, 'punto' => [-63.18, -17.78]]);

        ActaVehiculo::create(['tipo' => 'CARGA', 'jornada_id' => $jornada->id, 'user_id' => $mensajero->id, 'piezas_esperadas' => 1]);

        IntentoEntrega::create(['tarea_id' => $tarea->id, 'guia_id' => $guia->id, 'resultado' => 'ENTREGADO', 'receptor_nombre' => 'Juan', 'ocurrido_en' => now()]);

        $this->expectException(QueryException::class);
        IntentoEntrega::create(['tarea_id' => $tarea->id, 'guia_id' => $guia->id, 'resultado' => 'FALLIDO', 'receptor_nombre' => 'X', 'ocurrido_en' => now()]);
    }

    public function test_calificacion_exige_estrellas_entre_1_y_5(): void
    {
        $tenant = $this->createTenant('test-operacion-calificacion');
        tenancy()->initialize($tenant);

        [$branch, $cliente] = $this->crearClienteYDireccion();
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'PREPAGO',
        ]);

        Calificacion::create(['guia_id' => $guia->id, 'estrellas' => 5, 'origen' => 'DESTINATARIO']);

        $this->expectException(QueryException::class);
        Calificacion::create(['guia_id' => $guia->id, 'estrellas' => 6, 'origen' => 'DESTINATARIO']);
    }
}
