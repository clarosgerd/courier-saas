<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Jornada;
use App\Models\Parametro;
use App\Models\RecojoHorarioEspecial;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\User;
use App\Models\VentanaRecojo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-03 Recojos y asignación. */
class RecojosTest extends StageAdminTestCase
{
    public function test_bolsa_asignacion_manual_y_automatica_reprogramar_y_cancelar(): void
    {
        // Martes 1/12/2026 10:00 en La Paz (14:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-recojos');
        $super = $this->usuario('super@log.test', 'operador');
        $moto1 = $this->usuario('moto1@log.test', 'mensajero');
        $moto2 = $this->usuario('moto2@log.test', 'mensajero');
        $moto3 = $this->usuario('moto3@log.test', 'mensajero');
        $caja = $this->usuario('caja@log.test', 'cajero');
        $ids = $this->tenant->run(function () use ($super, $moto1, $moto2, $moto3) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            foreach ([$super, $moto1, $moto2] as $u) {
                User::find($u)->sucursales()->sync([$scz->id]);
            }
            User::find($moto3)->sucursales()->sync([$lpz->id]);
            // Jornada abierta y posición reciente: moto1 en el centro, moto2 dos km al sudoeste.
            foreach ([[$moto1, -17.780, -63.180], [$moto2, -17.800, -63.200]] as [$u, $lat, $lng]) {
                Jornada::create(['user_id' => $u, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
                DB::table('users')->where('id', $u)->update([
                    'ultima_posicion' => DB::raw("ST_GeogFromText('POINT({$lng} {$lat})')"),
                    'ultima_posicion_en' => now()->subMinute()->format('Y-m-d H:i:s'), 'ultimo_movimiento_en' => now()->subMinute()->format('Y-m-d H:i:s'),
                ]);
            }
            $ana = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $dir = fn ($lat, $lng, $calle) => Direccion::create(['cliente_id' => $ana->id, 'ciudad_id' => $vvi->id, 'calle' => $calle, 'punto' => [$lng, $lat]])->id;
            $cerca1 = $dir(-17.781, -63.181, 'Av. Busch');
            $cerca2 = $dir(-17.801, -63.201, 'Av. Grigotá');
            $lejos = $dir(-17.950, -63.400, 'Km 14');
            $recojo = fn ($d, $desde, $hasta, $extra = []) => SolicitudRecojo::create([
                'cliente_id' => $ana->id, 'direccion_id' => $d, 'sucursal_id' => $scz->id, 'ventana_desde' => $desde, 'ventana_hasta' => $hasta,
                'publicada_en' => '2026-12-01 13:30:00', 'piezas_estimadas' => 2, // instante en UTC: 09:30 en La Paz
            ] + $extra)->id;
            $r1 = $recojo($cerca1, '2026-12-01 09:00:00', '2026-12-01 12:00:00');
            $r2 = $recojo($cerca2, '2026-12-01 11:00:00', '2026-12-01 13:00:00');
            $r3 = $recojo($lejos, '2026-12-01 14:00:00', '2026-12-01 16:00:00');
            $recojo($cerca1, '2026-12-02 09:00:00', '2026-12-02 12:00:00'); // mañana: no está en la bolsa de hoy
            $r5 = $recojo($cerca1, '2026-12-01 08:00:00', '2026-12-01 09:00:00', ['estado' => 'FALLIDA']);
            $guia = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $ana->id, 'branch_id' => $scz->id,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto',
                'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                'piezas' => [['peso_kg' => 1], ['peso_kg' => 2], ['peso_kg' => 1]]]);
            DB::table('solicitud_recojo_guia')->insert([['solicitud_id' => $r1, 'guia_id' => $guia->id], ['solicitud_id' => $r5, 'guia_id' => $guia->id]]);
            // Horario especial que pidió el cliente desde StageCLI.
            $esp = RecojoHorarioEspecial::create(['solicitud_id' => $r1, 'desde' => '2026-12-01 18:00:00', 'hasta' => '2026-12-01 19:00:00', 'motivo' => 'Salgo tarde']);
            // Otro cliente con recojo fijo los martes.
            $beto = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Beto', 'canal_alta' => 'ADMIN']);
            $dBeto = Direccion::create(['cliente_id' => $beto->id, 'ciudad_id' => $vvi->id, 'calle' => 'Equipetrol', 'punto' => [-63.19, -17.77]]);
            VentanaRecojo::create(['cliente_id' => $beto->id, 'direccion_id' => $dBeto->id, 'tipo' => 'FIJO', 'dias_semana' => [2, 4], 'hora_desde' => '15:00', 'hora_hasta' => '17:00']);

            return compact('r1', 'r2', 'r3', 'r5') + ['esp' => $esp->id, 'scz' => $scz->id, 'guia' => $guia->id];
        });
        tenancy()->end();
        $tSuper = $this->token('super@log.test');
        $url = "{$this->base}/log/recojos";

        // Bolsa del día: los 3 de hoy (el de mañana no), con minutos en bolsa, bultos y el pedido de horario especial.
        $this->como($tSuper)->getJson("{$url}?sucursal_id={$ids['scz']}")->assertOk()
            ->assertJsonPath('data.sucursal_id', $ids['scz'])->assertJsonPath('data.contadores.bolsa', 3)->assertJsonPath('data.contadores.fallidos', 1)
            ->assertJsonCount(3, 'data.recojos')->assertJsonPath('data.recojos.0.id', $ids['r1'])
            ->assertJsonPath('data.recojos.0.minutos_en_bolsa', 30)->assertJsonPath('data.recojos.0.bultos', 3)
            ->assertJsonPath('data.recojos.0.atrasado', false)->assertJsonPath('data.recojos.0.direccion.lat', -17.781)
            ->assertJsonPath('data.recojos.0.horario_especial.pedido.id', $ids['esp'])->assertJsonPath('data.recojos.0.horario_especial.pedido.estado', 'PENDIENTE')
            ->assertJsonPath('data.recojos.1.bultos', 2)
            ->assertJsonCount(2, 'data.mensajeros')->assertJsonPath('data.mensajeros.0.nombre', 'Moto1')
            ->assertJsonPath('data.mensajeros.0.posicion.estado', 'EN_RUTA')->assertJsonPath('data.limite_por_mensajero', 10);

        // Manual: asignar, reasignar (la tarea anterior se cancela) y devolver a la bolsa.
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/asignar", ['user_id' => $moto2])->assertOk()
            ->assertJsonPath('data.estado', 'ASIGNADA')->assertJsonPath('data.mensajero.nombre', 'Moto2')->assertJsonPath('data.minutos_en_bolsa', null);
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/asignar", ['user_id' => $moto1])->assertOk()->assertJsonPath('data.mensajero.nombre', 'Moto1');
        $this->tenant->run(function () use ($ids, $moto1, $moto2) {
            $this->assertSame('CANCELADA', Tarea::where('solicitud_id', $ids['r2'])->where('user_id', $moto2)->value('estado'));
            $t = Tarea::where('solicitud_id', $ids['r2'])->where('user_id', $moto1)->first();
            $this->assertSame(['RECOJO', 'ASIGNADA'], [$t->tipo, $t->estado]);
            $this->assertSame('2026-12-01 11:00', substr((string) $t->getRawOriginal('ventana_desde'), 0, 16));
        });
        tenancy()->end();
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/desasignar")->assertOk()
            ->assertJsonPath('data.estado', 'PUBLICADA')->assertJsonPath('data.mensajero', null)->assertJsonPath('data.minutos_en_bolsa', 0);
        // Solo mensajeros activos de la sucursal del recojo.
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/asignar", ['user_id' => $moto3])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/asignar", ['user_id' => $caja])->assertUnprocessable()->assertJsonValidationErrors('user_id');

        // Límite de recojos por mensajero (1): moto1 lleno no recibe otro.
        $this->tenant->run(fn () => Parametro::updateOrCreate(['clave' => 'operacion.limite_recojos_por_mensajero'], ['valor' => 1]));
        tenancy()->end();
        $this->como($tSuper)->postJson("{$url}/{$ids['r1']}/asignar", ['user_id' => $moto1])->assertOk();
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/asignar", ['user_id' => $moto1])->assertUnprocessable()
            ->assertJsonPath('errors.user_id.0', 'Moto1 ya tiene 1 recojos: es el máximo por mensajero.');

        // Automática por cercanía: r2 a moto2 (moto1 está lleno); r3 está lejos de todos (más de 3 km).
        $this->como($tSuper)->postJson("{$url}/asignacion-automatica", ['sucursal_id' => $ids['scz']])->assertOk()
            ->assertJsonCount(1, 'data.asignados')->assertJsonPath('data.asignados.0.recojo_id', $ids['r2'])
            ->assertJsonPath('data.asignados.0.mensajero.nombre', 'Moto2')->assertJsonPath('data.asignados.0.distancia_m', fn ($d) => $d < 200)
            ->assertJsonPath('data.sin_asignar.0.recojo_id', $ids['r3'])->assertJsonPath('data.sin_asignar.0.motivo', 'SIN_MENSAJERO_CERCA');
        $this->como($tSuper)->getJson("{$url}?tab=asignados")->assertJsonPath('data.contadores.asignados', 2)->assertJsonPath('data.contadores.bolsa', 1)
            ->assertJsonPath('data.mensajeros.1.recojos_activos', 1);

        // Aprobar el horario especial (desde StageLOG, con recojo.asignar): vuelve a la bolsa y se le saca a moto1.
        $this->como($tSuper)->postJson("{$this->base}/admin/clientes/horarios-especiales/{$ids['esp']}/aprobar")->assertOk();
        $this->como($tSuper)->getJson($url)->assertJsonPath('data.contadores.bolsa', 2)
            ->assertJsonPath('data.recojos.1.id', $ids['r1'])->assertJsonPath('data.recojos.1.desde', '2026-12-01 18:00')
            ->assertJsonPath('data.recojos.1.horario_especial.autorizado_por', 'Super')->assertJsonPath('data.recojos.1.mensajero', null);

        // Reprogramar: a mañana (lo autoriza el supervisor); una franja pasada no.
        $this->como($tSuper)->postJson("{$url}/{$ids['r3']}/reprogramar", ['fecha' => '2026-12-01', 'desde' => '08:00', 'hasta' => '09:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('hasta');
        $this->como($tSuper)->postJson("{$url}/{$ids['r3']}/reprogramar", ['fecha' => '2026-12-02', 'desde' => '09:00', 'hasta' => '11:00'])->assertOk()
            ->assertJsonPath('data.desde', '2026-12-02 09:00')->assertJsonPath('data.estado', 'PUBLICADA')->assertJsonPath('data.horario_especial.autorizado_por', 'Super');
        // Un fallido se reprograma como uno nuevo con sus guías.
        $nuevo = $this->como($tSuper)->postJson("{$url}/{$ids['r5']}/reprogramar", ['fecha' => '2026-12-01', 'desde' => '16:00', 'hasta' => '18:00'])->assertCreated()
            ->assertJsonPath('data.origen', 'CALLCENTER')->assertJsonPath('data.bultos', 3)->json('data.id');
        $this->assertNotSame($ids['r5'], $nuevo);

        // Cancelar con motivo: la tarea de moto2 se cancela.
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/cancelar")->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/cancelar", ['motivo' => 'El cliente cerró el local'])->assertOk()
            ->assertJsonPath('data.estado', 'CANCELADA')->assertJsonPath('data.cancelacion.motivo', 'El cliente cerró el local')
            ->assertJsonPath('data.cancelacion.por', 'Super')->assertJsonPath('data.acciones.asignar', false);
        $this->tenant->run(fn () => $this->assertSame('CANCELADA', Tarea::where('solicitud_id', $ids['r2'])->where('user_id', $moto2)->value('estado')));
        tenancy()->end();
        $this->como($tSuper)->postJson("{$url}/{$ids['r2']}/asignar", ['user_id' => $moto2])->assertUnprocessable()->assertJsonValidationErrors('recojo');

        // Recojos fijos del día (también corren solos a las 05:00): una sola vez.
        $this->como($tSuper)->postJson("{$url}/programados")->assertOk()->assertJsonPath('data.generados', 1);
        $this->como($tSuper)->postJson("{$url}/programados")->assertOk()->assertJsonPath('data.generados', 0);
        $this->como($tSuper)->getJson("{$url}?tab=programados_hoy")->assertJsonCount(1, 'data.recojos')
            ->assertJsonPath('data.recojos.0.cliente.nombre', 'Beto')->assertJsonPath('data.recojos.0.desde', '2026-12-01 15:00');

        // Permisos: el cajero y el mensajero no ven la bolsa.
        $this->como($this->token('caja@log.test'))->getJson($url)->assertForbidden()->assertJsonPath('permiso', 'recojo.asignar');
        $this->como($this->token('moto1@log.test'))->postJson("{$url}/{$ids['r3']}/asignar", ['user_id' => $moto1])->assertForbidden();
    }
}
