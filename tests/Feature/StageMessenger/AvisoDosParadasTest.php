<?php

namespace Tests\Feature\StageMessenger;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Jornada;
use App\Models\Pieza;
use App\Models\PlantillaNotificacion;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Notificaciones\AvisoDosParadas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** ADM-15 · Aviso "A 2 paradas": al salir a ruta y al cerrar cada parada, a quien le quedan 2 entregas antes. */
class AvisoDosParadasTest extends StageAdminTestCase
{
    public function test_avisa_a_quien_queda_a_dos_paradas_una_sola_vez(): void
    {
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-12-01 13:00:00'));
        $this->empresa('test-msg-dos-paradas');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $f = $this->tenant->run(function () use ($moto) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            User::find($moto)->sucursales()->sync([$scz->id]);
            $jornada = Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
            $ruta = Ruta::create(['jornada_id' => $jornada->id, 'user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'publicada_en' => now()->format('Y-m-d H:i:s')]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            PlantillaNotificacion::create(['evento' => 'A_2_PARADAS', 'canal' => 'WHATSAPP', 'plantilla_ext' => 'a_dos_paradas', 'idioma' => 'es',
                'cuerpo' => 'Hola {nombre}, el mensajero está a 2 paradas con tu envío {guia}.', 'estado_meta' => 'APROBADA', 'activa' => true]);
            $paradas = [];
            foreach (['Uno', 'Dos', 'Tres', 'Cuatro', 'Cinco'] as $i => $nombre) {
                $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                    'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => $nombre, 'recipient_phone' => '7111111'.$i,
                    'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'piezas' => [['peso_kg' => 1]]]);
                $t = Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $g->id, 'ruta_id' => $ruta->id, 'orden' => $i + 1, 'user_id' => $moto, 'estado' => 'ASIGNADA', 'punto' => [-63.18, -17.78]]);
                $paradas[] = ['guia' => $g->id, 'tarea' => $t->id, 'pieza' => Pieza::where('guia_id', $g->id)->value('codigo')];
            }

            return ['ruta' => $ruta->id, 'paradas' => $paradas];
        });
        tenancy()->end();
        $t = $this->token('moto@msg.test');
        $m = "{$this->base}/mensajero";
        $avisadas = fn () => $this->tenant->run(fn () => DB::table('notificacion')->where('evento', 'A_2_PARADAS')->orderBy('id')->pluck('guia_id')->all());
        $p = $f['paradas'];

        // Salir a ruta: la tercera parada queda "a 2 paradas".
        foreach ($p as $parada) {
            $this->como($t)->postJson("{$m}/carga/lecturas", ['codigo' => $parada['pieza']])->assertJsonPath('data.resultado', 'OK');
        }
        $this->como($t)->postJson("{$m}/carga/salir")->assertOk();
        $this->assertSame([$p[2]['guia']], $avisadas());
        tenancy()->end();

        // Cada parada que se cierra (entregada o fallida) corre el aviso a la siguiente; nunca dos veces a la misma guía.
        $fallida = fn ($i) => $this->como($t)->post("{$m}/tareas/{$p[$i]['tarea']}/fallida", ['motivo' => 'AUS', 'foto' => UploadedFile::fake()->image('f.jpg')],
            ['Accept' => 'application/json'])->assertOk();
        $fallida(0);
        $this->assertSame([$p[2]['guia'], $p[3]['guia']], $avisadas());
        $this->tenant->run(fn () => $this->assertNull(app(AvisoDosParadas::class)->evaluar($f['ruta'])));
        $fallida(1);
        $fallida(2);
        $this->assertSame([$p[2]['guia'], $p[3]['guia'], $p[4]['guia']], $avisadas());
        $this->tenant->run(fn () => $this->assertSame('71111114', DB::table('notificacion')->where('guia_id', $p[4]['guia'])->value('destino')));
        tenancy()->end();
    }
}
