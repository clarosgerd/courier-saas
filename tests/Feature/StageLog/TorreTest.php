<?php

namespace Tests\Feature\StageLog;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Contenedor;
use App\Models\Excepcion;
use App\Models\Itinerario;
use App\Models\Jornada;
use App\Models\Ruta;
use App\Models\Tarea;
use App\Models\Transportista;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageLOG · LOG-01 Torre de control, GPS de los mensajeros y chat con la central. */
class TorreTest extends StageAdminTestCase
{
    public function test_gps_torre_de_control_y_chat(): void
    {
        Storage::fake('local');
        // Martes 1/12/2026 10:00 en La Paz (14:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-log-torre');
        $this->usuario('admin@log.test');
        $super = $this->usuario('super@log.test', 'operador');
        $moto = $this->usuario('moto@log.test', 'mensajero');
        $this->usuario('caja@log.test', 'cajero');
        [$scz] = $this->tenant->run(function () use ($moto, $super) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            User::find($moto)->sucursales()->sync([$scz->id]);
            User::find($super)->sucursales()->sync([$scz->id]);
            $jornada = Jornada::create(['user_id' => $moto, 'sucursal_id' => $scz->id, 'fecha' => '2026-12-01', 'inicio' => now(), 'estado' => 'ABIERTA']);
            $ruta = Ruta::create(['jornada_id' => $jornada->id, 'user_id' => $moto, 'fecha' => '2026-12-01', 'estado' => 'EN_CURSO']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            foreach (['COMPLETADA', 'PENDIENTE', 'PENDIENTE'] as $i => $estado) {
                $guia = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id,
                    'sender_name' => 'Ana', 'sender_phone' => '70000000', 'sender_address' => 'x', 'recipient_name' => "Destinatario {$i}",
                    'recipient_phone' => '71111111', 'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz',
                    'piezas' => [['peso_kg' => 1]]]);
                Tarea::create(['tipo' => 'ENTREGA', 'guia_id' => $guia->id, 'ruta_id' => $ruta->id, 'orden' => $i + 1, 'user_id' => $moto, 'estado' => $estado,
                    'punto' => DB::raw("ST_GeogFromText('POINT(-63.18 -17.78)')")]);
            }
            Excepcion::create(['tipo' => 'DANO', 'severidad' => 'ALTA', 'sucursal_id' => $scz->id, 'detalle' => 'Caja mojada', 'detectada_en' => now()]);
            $t = Transportista::create(['nombre' => 'Trans Copacabana', 'abreviatura' => 'TCO', 'tipo_transporte' => 'BUS']);
            Itinerario::create(['transportista_id' => $t->id, 'sucursal_origen_id' => $scz->id, 'sucursal_destino_id' => $lpz->id, 'dias_semana' => [2, 4],
                'hora_salida' => '18:00', 'hora_corte' => '16:30', 'minutos_transito' => 900, 'vigente_desde' => '2026-01-01']);
            Contenedor::create(['codigo' => 'SAC-1', 'tipo' => 'SACA', 'sucursal_origen_id' => $scz->id, 'sucursal_destino_id' => $lpz->id]);

            return [$scz->id];
        });
        tenancy()->end();
        $tMoto = $this->token('moto@log.test');
        $tSuper = $this->token('super@log.test');

        // El celular reporta en lote (por ejemplo, después de estar sin señal).
        $p = "{$this->base}/mensajero/posiciones";
        $this->como($tMoto)->postJson($p, ['posiciones' => [['lat' => 100, 'lng' => 0, 'registrado_en' => now()->toIso8601String()]]])
            ->assertUnprocessable()->assertJsonValidationErrors('posiciones.0.lat');
        $this->como($tMoto)->postJson($p, ['posiciones' => [
            ['lat' => -17.790, 'lng' => -63.180, 'registrado_en' => '2026-12-01T09:58:00-04:00', 'bateria' => 80],
            ['lat' => -17.785, 'lng' => -63.178, 'registrado_en' => '2026-12-01T09:59:30-04:00', 'bateria' => 79, 'velocidad_kmh' => 25],
        ]])->assertOk()->assertJsonPath('data.recibidas', 2);
        // Uno viejo que llega tarde no pisa la última posición.
        $this->como($tMoto)->postJson($p, ['posiciones' => [['lat' => -17.70, 'lng' => -63.10, 'registrado_en' => '2026-12-01T09:50:00-04:00']]])->assertOk();

        $t = "{$this->base}/log/torre?sucursal_id={$scz}";
        $this->como($tSuper)->getJson($t)->assertOk()
            ->assertJsonPath('data.kpis.excepciones_abiertas', 1)->assertJsonPath('data.excepciones.0.tipo', 'DANO')
            ->assertJsonPath('data.mensajeros.0.nombre', 'Moto')->assertJsonPath('data.mensajeros.0.posicion.estado', 'EN_RUTA')
            ->assertJsonPath('data.mensajeros.0.posicion.lat', -17.785)->assertJsonPath('data.mensajeros.0.posicion.bateria', 79)
            ->assertJsonPath('data.mensajeros.0.ruta.hechas', 1)->assertJsonPath('data.mensajeros.0.ruta.total', 3)
            ->assertJsonPath('data.salidas.0.destino', 'LPZ')->assertJsonPath('data.salidas.0.minutos_para_corte', 390)
            ->assertJsonPath('data.salidas.0.consolidacion.contenedores_abiertos', 1)
            ->assertJsonPath('data.sucursales.0.abreviatura', 'LPZ');
        $this->tenant->run(fn () => $this->assertSame(3, DB::table('posicion_mensajero')->count()));
        tenancy()->end();

        // Quieto 20 minutos (sigue reportando): detenido. Sin reportar 6 minutos: sin señal.
        $this->travel(20)->minutes();
        $this->como($tMoto)->postJson($p, ['posiciones' => [['lat' => -17.78501, 'lng' => -63.17801, 'registrado_en' => now()->toIso8601String()]]])->assertOk();
        $this->como($tSuper)->getJson($t)->assertJsonPath('data.mensajeros.0.posicion.estado', 'DETENIDO');
        $this->travel(6)->minutes();
        $this->como($tSuper)->getJson($t)->assertJsonPath('data.mensajeros.0.posicion.estado', 'SIN_SENAL');

        // Chat: el mensajero escribe, la central ve el no leído, lo abre y responde.
        $this->como($tMoto)->getJson("{$this->base}/mensajero/chat")->assertOk()->assertJsonPath('data.mensajes', []);
        $this->como($tMoto)->postJson("{$this->base}/mensajero/chat/mensajes", ['texto' => 'Llegué al cliente, no hay nadie.'])->assertCreated()
            ->assertJsonPath('data.autor', 'MENSAJERO');
        $this->como($tMoto)->post("{$this->base}/mensajero/chat/mensajes", ['adjunto' => UploadedFile::fake()->image('puerta.jpg')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.tipo', 'FOTO');
        $chat = $this->como($tSuper)->getJson("{$this->base}/log/chats")->assertOk()->assertJsonPath('data.0.no_leidos', 2)
            ->assertJsonPath('data.0.mensajero.nombre', 'Moto')->json('data.0.id');
        $mensajes = $this->como($tSuper)->getJson("{$this->base}/log/chats/{$chat}/mensajes")->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->como($tSuper)->get("{$this->base}/log/chats/{$chat}/mensajes/{$mensajes[1]['id']}/adjunto")->assertOk();
        $this->como($tSuper)->getJson("{$this->base}/log/chats")->assertJsonPath('data.0.no_leidos', 0);
        $this->como($tSuper)->postJson("{$this->base}/log/chats/{$chat}/mensajes", ['lat' => -17.78, 'lng' => -63.18])->assertCreated()
            ->assertJsonPath('data.tipo', 'UBICACION')->assertJsonPath('data.ubicacion.lat', -17.78);
        $this->como($tMoto)->getJson("{$this->base}/mensajero/chat")->assertJsonCount(3, 'data.mensajes')
            ->assertJsonPath('data.mensajes.0.leido_en', fn ($l) => $l !== null)->assertJsonPath('data.mensajes.2.autor', 'CENTRAL');
        // La central abre el chat desde la tarjeta del mensajero: la misma conversación.
        $this->como($tSuper)->postJson("{$this->base}/log/chats", ['user_id' => $moto])->assertOk()->assertJsonPath('data.chat_id', $chat);

        // Permisos: el cajero no ve la torre; el mensajero no la ve ni la central reporta GPS.
        $this->como($this->token('caja@log.test'))->getJson($t)->assertForbidden()->assertJsonPath('permiso', 'torre.ver');
        $this->como($tMoto)->getJson($t)->assertForbidden();
        $this->como($tSuper)->postJson($p, ['posiciones' => [['lat' => -17.7, 'lng' => -63.1, 'registrado_en' => now()->toIso8601String()]]])->assertForbidden();
    }
}
