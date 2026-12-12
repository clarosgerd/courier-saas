<?php

namespace Tests\Feature\StageMessenger;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\SolicitudRecojo;
use App\Models\Tarea;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageMESSENGER · MSG-17 Avisos (comunicados de StageADMIN) y puntaje del mes. */
class AvisosTest extends StageAdminTestCase
{
    public function test_comunicados_leidos_y_puntaje_con_ranking(): void
    {
        $this->travelTo(Carbon::parse('2026-12-15 15:00:00'));
        $this->empresa('test-msg-avisos');
        $this->usuario('admin@msg.test');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $moto2 = $this->usuario('moto2@msg.test', 'mensajero');
        $moto3 = $this->usuario('moto3@msg.test', 'mensajero');
        $this->usuario('caja@msg.test', 'cajero');
        $f = $this->tenant->run(function () use ($moto, $moto2, $moto3) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            User::find($moto)->sucursales()->sync([$scz->id]);
            User::find($moto2)->sucursales()->sync([$scz->id]);
            User::find($moto3)->sucursales()->sync([$lpz->id]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $guia = fn () => app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => 'Beto', 'recipient_phone' => '71111111',
                'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => [['peso_kg' => 1]]]);
            $entrega = fn ($u, $atendida, $hasta = null) => Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => ($g = $guia())->id, 'user_id' => $u, 'estado' => 'COMPLETADA',
                'punto' => [-63.18, -17.78], 'atendida_en' => $atendida, 'ventana_desde' => $hasta ? '2026-12-10 09:00:00' : null, 'ventana_hasta' => $hasta])->guia_id;
            // moto: una a tiempo (10:00 de La Paz, ventana hasta 12:00), una tarde (14:00) y una sin ventana; un recojo.
            $g1 = $entrega($moto, '2026-12-10 14:00:00', '2026-12-10 12:00:00');
            $g2 = $entrega($moto, '2026-12-10 18:00:00', '2026-12-10 12:00:00');
            $entrega($moto, '2026-12-11 15:00:00');
            $entrega($moto2, '2026-12-11 15:00:00');
            $entrega($moto, '2026-11-20 15:00:00'); // otro mes
            $sol = SolicitudRecojo::create(['cliente_id' => $cliente->id, 'sucursal_id' => $scz->id, 'estado' => 'RECOGIDA', 'ventana_desde' => '2026-12-12 10:00:00',
                'ventana_hasta' => '2026-12-12 12:00:00', 'direccion_id' => Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'C', 'punto' => [-63.19, -17.79]])->id]);
            Tarea::create(['tipo' => 'RECOJO', 'solicitud_id' => $sol->id, 'user_id' => $moto, 'estado' => 'COMPLETADA', 'punto' => [-63.19, -17.79], 'atendida_en' => '2026-12-12 15:00:00']);
            DB::table('calificacion')->insert([
                ['guia_id' => $g1, 'user_id' => $moto, 'estrellas' => 5, 'comentario' => 'Muy amable', 'origen' => 'DESTINATARIO', 'created_at' => '2026-12-10 20:00:00'],
                ['guia_id' => $g2, 'user_id' => $moto, 'estrellas' => 2, 'comentario' => 'Llegó tarde', 'origen' => 'DESTINATARIO', 'created_at' => '2026-12-11 20:00:00'],
            ]);

            return ['scz' => $scz->id, 'lpz' => $lpz->id];
        });
        tenancy()->end();
        $admin = $this->token('admin@msg.test');
        $c = "{$this->base}/admin/comunicados";

        // StageADMIN publica: uno para todos, uno importante para SCZ y uno para LPZ.
        $this->como($admin)->postJson($c, ['titulo' => 'Feriado', 'cuerpo' => 'El lunes no hay reparto.'])->assertCreated();
        $this->como($admin)->postJson($c, ['titulo' => 'Cambio de casco', 'cuerpo' => 'Pasen por almacén.', 'sucursal_id' => $f['scz'], 'importante' => true])->assertCreated();
        $lpz = $this->como($admin)->postJson($c, ['titulo' => 'Solo La Paz', 'cuerpo' => 'x', 'sucursal_id' => $f['lpz']])->assertCreated()->json('data.id');

        // El mensajero de SCZ ve los suyos (el importante primero) y los marca leídos.
        $t = $this->token('moto@msg.test');
        $a = "{$this->base}/mensajero/avisos";
        $primero = $this->como($t)->getJson($a)->assertOk()->assertJsonPath('data.no_leidos', 2)->assertJsonCount(2, 'data.avisos')
            ->assertJsonPath('data.avisos.0.titulo', 'Cambio de casco')->assertJsonPath('data.avisos.0.leido', false)
            ->assertJsonPath('data.avisos.0.fecha', '2026-12-15 11:00')->json('data.avisos.0.id'); // 15:00 UTC = 11:00 de Bolivia
        $this->como($t)->postJson("{$a}/{$primero}/leido")->assertOk()->assertJsonPath('data.no_leidos', 1)->assertJsonPath('data.avisos.0.leido', true);
        $this->como($t)->postJson("{$a}/{$lpz}/leido")->assertNotFound();
        $this->como($admin)->getJson($c)->assertOk()->assertJsonPath('data.1.leidos', 1)->assertJsonPath('data.1.publicado_en', '2026-12-15 11:00');

        // Puntaje del mes: 3 entregas (30) + 1 a tiempo (5) + 1 recojo (8) + 5 estrellas (5) + 2 estrellas (−5) = 43.
        $this->como($t)->getJson("{$this->base}/mensajero/puntaje")->assertOk()
            ->assertJsonPath('data.mes', '2026-12')->assertJsonPath('data.puntos', 43)->assertJsonPath('data.entregas', 3)->assertJsonPath('data.recojos', 1)
            ->assertJsonPath('data.ranking', ['posicion' => 1, 'de' => 2])->assertJsonPath('data.a_tiempo_pct', 50)
            ->assertJsonPath('data.calificacion.promedio', 3.5)->assertJsonPath('data.ultimas_calificaciones.0.comentario', 'Llegó tarde');
        $this->como($this->token('moto2@msg.test'))->getJson("{$this->base}/mensajero/puntaje")->assertJsonPath('data.puntos', 10)
            ->assertJsonPath('data.ranking.posicion', 2);
        $this->como($t)->getJson("{$this->base}/mensajero/puntaje?mes=2026-11")->assertJsonPath('data.puntos', 10);

        // Permisos: el cajero no; el mensajero no publica comunicados.
        $this->como($this->token('caja@msg.test'))->getJson($a)->assertForbidden()->assertJsonPath('permiso', 'avisos.ver');
        $this->como($t)->postJson($c, ['titulo' => 'x', 'cuerpo' => 'y'])->assertForbidden();
    }
}
