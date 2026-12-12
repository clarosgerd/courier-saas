<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Parametro;
use App\Models\PlantillaNotificacion;
use App\Models\Tarea;
use App\Models\User;
use App\Support\WhatsApp\EnvioWhatsApp;
use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-04 Planificación de rutas de entrega. */
class RutasTest extends StageAdminTestCase
{
    public array $enviados = [];

    protected function setUp(): void
    {
        parent::setUp();
        $test = $this;
        $this->app->instance(WhatsAppSender::class, new class($test) implements WhatsAppSender
        {
            public function __construct(private RutasTest $test) {}

            public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): EnvioWhatsApp
            {
                $this->test->enviados[] = compact('celular', 'plantilla', 'parametros');

                return new EnvioWhatsApp(ok: true, id: 'wamid.'.count($this->test->enviados));
            }

            public function enviarCodigo(string $celular, string $plantilla, string $codigo): EnvioWhatsApp
            {
                return $this->enviarPlantilla($celular, $plantilla, [$codigo]);
            }
        });
    }

    public function test_planificar_optimizar_mover_y_publicar_rutas(): void
    {
        // Martes 1/12/2026 07:00 en La Paz (11:00 UTC); el reparto sale 08:30.
        $this->travelTo(Carbon::parse('2026-12-01 11:00:00'));
        $this->empresa('test-log-rutas');
        $this->usuario('desp@log.test', 'despachador');
        $this->usuario('caja@log.test', 'cajero');
        $moto1 = $this->usuario('moto1@log.test', 'mensajero');
        $moto2 = $this->usuario('moto2@log.test', 'mensajero');
        $f = $this->tenant->run(function () use ($moto1, $moto2) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            DB::table('branches')->where('id', $scz->id)->update(['location' => DB::raw("ST_GeogFromText('POINT(-63.182 -17.783)')")]);
            $zona = fn ($cod, $x1, $y1, $x2, $y2) => DB::table('zona_reparto')->insertGetId(['sucursal_id' => $scz->id, 'codigo' => $cod, 'nombre' => "Zona {$cod}",
                'area' => DB::raw("ST_GeogFromText('MULTIPOLYGON((({$x1} {$y1}, {$x2} {$y1}, {$x2} {$y2}, {$x1} {$y2}, {$x1} {$y1})))')"), 'created_at' => now(), 'updated_at' => now()]);
            $z1 = $zona('Z01', -63.20, -17.80, -63.16, -17.76);
            $z2 = $zona('Z02', -63.12, -17.72, -63.08, -17.68);
            foreach ([[$moto1, 'MOTO-1', 50], [$moto2, 'MOTO-2', 50]] as [$u, $placa, $kg]) {
                User::find($u)->sucursales()->sync([$scz->id]);
                $v = DB::table('vehiculo')->insertGetId(['sucursal_id' => $scz->id, 'placa' => $placa, 'tipo_transporte' => 'MOTO', 'capacidad_kg' => $kg, 'capacidad_m3' => 0.12,
                    'created_at' => now(), 'updated_at' => now()]);
                DB::table('vehiculo_asignacion')->insert(['vehiculo_id' => $v, 'user_id' => $u, 'desde' => '2026-11-01']);
            }
            User::find($moto1)->zonas()->sync([$z1]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guia = function ($nombre, $lng, $lat, $kg = 1, ?array $ventana = null) use ($cliente, $scz) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                    'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => '71111111',
                    'recipient_address' => "Calle de {$nombre}", 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                    'punto_entrega' => [$lng, $lat], 'piezas' => [['peso_kg' => $kg]]]);
                DB::table('guia')->where('id', $g->id)->update(['estado' => 'ALO'] + ($ventana ? ['ventana_desde' => $ventana[0], 'ventana_hasta' => $ventana[1]] : []));

                return $g;
            };
            $g1 = $guia('Uno', -63.185, -17.785);
            $g2 = $guia('Dos', -63.175, -17.775, 1, ['2026-12-01 09:00:00', '2026-12-01 10:00:00']);
            $g3 = $guia('Tres', -63.170, -17.790, 60);
            $g4 = $guia('Cuatro', -63.100, -17.700, 1, ['2026-12-01 08:00:00', '2026-12-01 08:10:00']);
            $g5 = $guia('Cinco', -63.095, -17.705);
            $g6 = $guia('Seis', -63.300, -17.900);
            // El destinatario de g5 pasó la entrega a mañana.
            DB::table('solicitud_cambio_entrega')->insert(['guia_id' => $g5->id, 'tipo' => 'FECHA', 'nueva_fecha' => '2026-12-02', 'estado' => 'APLICADA']);
            PlantillaNotificacion::create(['evento' => 'DIA_ENTREGA', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'dia_entrega',
                'cuerpo' => 'Hola {nombre}, hoy entregamos tu envío {guia} entre {ventana}.', 'estado_meta' => 'APROBADA']);

            return ['scz' => $scz->id, 'z1' => $z1, 'z2' => $z2] + collect(compact('g1', 'g2', 'g3', 'g4', 'g5', 'g6'))->map(fn ($g) => $g->numero)->all();
        });
        tenancy()->end();
        $this->tenant->run(fn () => Parametro::updateOrCreate(['clave' => 'operacion.hora_inicio_reparto'], ['valor' => '08:30']));
        tenancy()->end();
        $t = $this->token('desp@log.test');
        $u = "{$this->base}/log/rutas";

        // Paso 1 y 2: por zona (g5 pasó a mañana) y mensajeros con su vehículo.
        $this->como($t)->getJson("{$u}/planificacion?sucursal_id={$f['scz']}")->assertOk()
            ->assertJsonCount(5, 'data.paradas')->assertJsonCount(3, 'data.zonas')
            ->assertJsonPath('data.zonas.0.codigo', 'Z01')->assertJsonPath('data.zonas.0.guias', 3)->assertJsonPath('data.zonas.0.peso_kg', 62)
            ->assertJsonPath('data.zonas.0.con_ventana', 1)->assertJsonPath('data.zonas.1.guias', 1)->assertJsonPath('data.zonas.2.nombre', 'Sin zona')
            ->assertJsonPath('data.mensajeros.0.vehiculo.capacidad_kg', 50)->assertJsonPath('data.mensajeros.0.zonas_habituales', [$f['z1']]);

        // Paso 3: Z01 a moto1, Z02 a moto2. g3 no entra en la moto; g6 no tiene mensajero.
        $r = $this->como($t)->postJson("{$u}/optimizar", ['sucursal_id' => $f['scz'], 'asignaciones' => [
            ['user_id' => $moto1, 'zona_ids' => [$f['z1']]], ['user_id' => $moto2, 'zona_ids' => [$f['z2']]],
        ]])->assertOk()->assertJsonCount(2, 'data.rutas')
            ->assertJsonPath('data.rutas.0.mensajero.nombre', 'Moto1')->assertJsonPath('data.rutas.0.paradas', 2)
            // Primero g1 (sin ventana, cerca); g2 espera a que abra su ventana (09:00).
            ->assertJsonPath('data.rutas.0.lista.0.guia', $f['g1'])->assertJsonPath('data.rutas.0.lista.1.guia', $f['g2'])
            ->assertJsonPath('data.rutas.0.lista.1.eta', '09:00')->assertJsonPath('data.rutas.0.lista.1.ventana', '09:00–10:00')
            ->assertJsonPath('data.rutas.0.salida', '08:30')->assertJsonPath('data.rutas.0.carga.kg', 2)
            ->assertJsonPath('data.rutas.1.fuera_de_ventana', 1)->assertJsonPath('data.aviso', '1 parada no entra en su ventana')
            ->json('data');
        $this->assertEqualsCanonicalizing([[$f['g3'], 'CAPACIDAD'], [$f['g6'], 'ZONA_SIN_MENSAJERO']],
            collect($r['sin_asignar'])->map(fn ($x) => [$x['numero'], $x['motivo']])->all());
        $ruta1 = $r['rutas'][0]['id'];
        $this->assertGreaterThan(0, $r['rutas'][0]['km']);

        // Una zona va a un solo mensajero.
        $this->como($t)->postJson("{$u}/optimizar", ['sucursal_id' => $f['scz'], 'asignaciones' => [
            ['user_id' => $moto1, 'zona_ids' => [$f['z1']]], ['user_id' => $moto2, 'zona_ids' => [$f['z1']]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('asignaciones');

        // Mover g4 (fuera de ventana) a moto1, primera; posponer g1 a mañana.
        $tg4 = $r['rutas'][1]['lista'][0]['tarea_id'];
        $this->como($t)->postJson("{$u}/paradas/{$tg4}/mover", ['ruta_id' => $ruta1, 'posicion' => 1])->assertOk()
            ->assertJsonPath('data.rutas.0.paradas', 3)->assertJsonPath('data.rutas.0.lista.0.guia', $f['g4'])->assertJsonPath('data.rutas.1.paradas', 0);
        $tg1 = $r['rutas'][0]['lista'][0]['tarea_id'];
        $this->como($t)->postJson("{$u}/paradas/{$tg1}/posponer")->assertOk()->assertJsonPath('data.rutas.0.paradas', 2);
        $this->como($t)->getJson("{$u}/planificacion?sucursal_id={$f['scz']}")->assertJsonCount(2, 'data.paradas'); // g3 y g6
        $this->como($t)->postJson("{$u}/{$ruta1}/reoptimizar")->assertOk()->assertJsonPath('data.paradas', 2);

        // Bloquear: no se vuelve a optimizar.
        $this->como($t)->postJson("{$u}/{$ruta1}/bloquear", ['bloqueada' => true])->assertOk()->assertJsonPath('data.bloqueada', true);
        $this->como($t)->postJson("{$u}/{$ruta1}/reoptimizar")->assertUnprocessable();
        $this->como($t)->postJson("{$u}/optimizar", ['sucursal_id' => $f['scz'], 'asignaciones' => [['user_id' => $moto1, 'zona_ids' => [$f['z1']]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('asignaciones');

        // Publicar: tareas asignadas y WhatsApp del día con la ventana estimada.
        $this->como($t)->postJson("{$u}/publicar", ['sucursal_id' => $f['scz']])->assertOk()
            ->assertJsonPath('data.publicadas', 1)->assertJsonPath('data.avisos_whatsapp', 2)->assertJsonPath('data.rutas.0.publicada', true);
        $this->tenant->run(fn () => $this->assertSame(['ASIGNADA'], Tarea::where('ruta_id', $ruta1)->where('estado', '<>', 'CANCELADA')->pluck('estado')->unique()->values()->all()));
        tenancy()->end();
        $porDestinatario = collect($this->enviados)->keyBy(fn ($e) => $e['parametros'][0]);
        $this->assertSame('09:00–10:00', $porDestinatario['Dos']['parametros'][2]);
        $this->como($t)->postJson("{$u}/publicar", ['sucursal_id' => $f['scz']])->assertUnprocessable();
        $this->como($t)->postJson("{$u}/paradas/{$tg4}/posponer")->assertUnprocessable();

        // Permisos.
        $this->como($this->token('caja@log.test'))->getJson("{$u}?sucursal_id={$f['scz']}")->assertForbidden()->assertJsonPath('permiso', 'ruta.planificar');
    }
}
