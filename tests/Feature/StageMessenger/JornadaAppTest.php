<?php

namespace Tests\Feature\StageMessenger;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/**
 * Fase 1 de NexsolCargo Messenger: la app consulta su jornada (MSG-02), manda el inicio desde la
 * cola sin conexión (idempotente) y reenvía lotes de GPS sin duplicar puntos.
 */
class JornadaAppTest extends StageAdminTestCase
{
    private const OK = ['luces' => true, 'frenos' => true, 'llantas' => true, 'documentos' => true, 'casco' => true, 'caja_carga' => true];

    public function test_estado_de_la_jornada_e_inicio_idempotente(): void
    {
        $this->empresa('test-msg-jornada-app');
        $this->usuario('admin@msg-jornada.test');
        $juan = $this->usuario('juan@msg-jornada.test', 'mensajero');
        $sucursal = $this->tenant->run(fn () => Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x'])->id);
        tenancy()->end();
        $admin = $this->token('admin@msg-jornada.test');
        $tJuan = $this->token('juan@msg-jornada.test');
        $j = "{$this->base}/jornada";

        // Sin vehículo asignado: la app lo sabe antes de pedir el km.
        $this->como($tJuan)->getJson($j)->assertOk()
            ->assertJsonPath('data.iniciada', false)->assertJsonPath('data.jornada', null)->assertJsonPath('data.vehiculo_asignado', null)
            ->assertJsonCount(6, 'data.checklist')->assertJsonPath('data.checklist.0', ['codigo' => 'luces', 'texto' => 'Luces']);

        $moto = $this->como($admin)->postJson("{$this->base}/admin/vehiculos", ['placa' => '1234ABC', 'tipo_transporte' => 'MOTO', 'sucursal_id' => $sucursal, 'capacidad_kg' => 30, 'capacidad_m3' => 0.1])
            ->assertCreated()->json('data.id');
        $this->como($admin)->postJson("{$this->base}/admin/vehiculos/{$moto}/asignaciones", ['user_id' => $juan, 'desde' => now()->toDateString()])->assertCreated();

        $this->como($tJuan)->getJson($j)->assertOk()
            ->assertJsonPath('data.vehiculo_asignado.placa', '1234ABC')->assertJsonPath('data.vehiculo_asignado.km_actual', null)
            ->assertJsonPath('data.vehiculo_asignado.estado', 'OPERATIVO');

        // La cola de la app reintenta con la misma clave: la segunda vez es la respuesta guardada.
        $clave = (string) Str::uuid();
        $this->como($tJuan)->postJson("{$j}/iniciar", ['km_inicio' => 500, 'checklist' => self::OK], ['Idempotency-Key' => $clave])->assertCreated();
        $this->como($tJuan)->postJson("{$j}/iniciar", ['km_inicio' => 500, 'checklist' => self::OK], ['Idempotency-Key' => $clave])
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'true');

        $this->como($tJuan)->getJson($j)->assertOk()
            ->assertJsonPath('data.iniciada', true)->assertJsonPath('data.jornada.km_inicio', 500)
            ->assertJsonPath('data.jornada.vehiculo.placa', '1234ABC')->assertJsonPath('data.vehiculo_asignado.km_actual', 500)
            ->assertJsonPath('data.jornada.turno', 1);

        // Cerró la jornada del día (cierre con arqueo) y lo llaman por una urgencia: inicia otro turno.
        $this->tenant->run(fn () => DB::table('jornada')->where('user_id', $juan)->update(['km_fin' => 520, 'fin' => now(), 'estado' => 'CERRADA']));
        tenancy()->end();
        $this->como($tJuan)->postJson("{$j}/iniciar", ['km_inicio' => 510, 'checklist' => self::OK], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('km_inicio');
        $this->como($tJuan)->postJson("{$j}/iniciar", ['km_inicio' => 520, 'checklist' => self::OK], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.jornada.turno', 2)->assertJsonPath('data.jornada.estado', 'ABIERTA');
        $this->como($tJuan)->getJson($j)->assertOk()
            ->assertJsonPath('data.iniciada', true)->assertJsonPath('data.jornada.turno', 2)->assertJsonPath('data.jornada.km_fin', null);
        // Con el turno en curso no se abre un tercero.
        $this->como($tJuan)->postJson("{$j}/iniciar", ['km_inicio' => 530, 'checklist' => self::OK], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('jornada');
        $this->assertSame([1, 2], $this->tenant->run(fn () => DB::table('jornada')->where('user_id', $juan)->orderBy('turno')->pluck('turno')->all()));
        tenancy()->end();
    }

    public function test_un_lote_de_gps_reenviado_no_duplica_puntos(): void
    {
        $this->empresa('test-msg-gps-dup');
        $juan = $this->usuario('juan@msg-gps.test', 'mensajero');
        $tJuan = $this->token('juan@msg-gps.test');
        $hace = fn (int $min) => now()->subMinutes($min)->toIso8601String();
        $lote = ['posiciones' => [
            ['lat' => -17.78, 'lng' => -63.18, 'registrado_en' => $hace(3), 'bateria' => 80],
            ['lat' => -17.781, 'lng' => -63.181, 'registrado_en' => $hace(2), 'bateria' => 80],
            ['lat' => -17.781, 'lng' => -63.181, 'registrado_en' => $hace(2), 'bateria' => 80], // repetido en el mismo lote
        ]];

        $p = "{$this->base}/mensajero/posiciones";
        $this->como($tJuan)->postJson($p, $lote)->assertOk();
        $lote['posiciones'][] = ['lat' => -17.782, 'lng' => -63.182, 'registrado_en' => $hace(1), 'bateria' => 79];
        $this->como($tJuan)->postJson($p, $lote)->assertOk();

        $this->assertSame(3, $this->tenant->run(fn () => DB::table('posicion_mensajero')->where('user_id', $juan)->count()));
        tenancy()->end();
    }
}
