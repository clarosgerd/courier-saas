<?php

namespace Tests\Feature\StageAir;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageAIR · AIR-03 Vuelos, AIR-04 Planificación de carga. */
class VuelosPlanificacionTest extends StageAdminTestCase
{
    public function test_vuelos_importacion_y_planificacion_de_carga(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
        $this->empresa('test-air-vuelos');
        $this->usuario('agente@air.test', 'agente_aereo');
        $this->usuario('caja@air.test', 'cajero');
        $f = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $a = fn ($c, $abr, $nombre) => Branch::create(['abreviatura' => $abr, 'name' => $nombre, 'city' => $c->nombre, 'ciudad_id' => $c->id, 'address' => 'Aeropuerto', 'tipo' => 'AEROPUERTO']);
            [$viru, $alto] = [$a($vvi, 'VVI', 'Aeropuerto Viru Viru'), $a($lpb, 'LPB', 'Aeropuerto El Alto')];
            $s = Servicio::create(['codigo' => 'AER', 'nombre' => 'Aéreo', 'ambito' => 'AEREO']);
            $t = Tarifario::create(['nombre' => 'Aéreo', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'importe_base' => 100]);
            $conocido = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Laboratorio Andino', 'nit' => '102030', 'canal_alta' => 'ADMIN',
                'expedidor_conocido' => true, 'expedidor_conocido_vence' => '2027-06-30']);

            return ['viru' => $viru->id, 'alto' => $alto->id, 'servicio' => $s->id, 'conocido' => $conocido->id];
        });
        tenancy()->end();
        $t = $this->token('agente@air.test');
        $a = "{$this->base}/air";

        // AIR-03: alta en hora local; sale en UTC y el cierre por defecto es 2 h antes.
        $v1 = $this->como($t)->postJson("{$a}/vuelos", ['numero_vuelo' => 'bx 201', 'origen_id' => $f['viru'], 'destino_id' => $f['alto'],
            'salida_prog' => '2026-12-01 18:00', 'llegada_prog' => '2026-12-01 19:05', 'capacidad_kg' => 150])->assertCreated()
            ->assertJsonPath('data.numero_vuelo', 'BX201')->assertJsonPath('data.fecha', '2026-12-01')->assertJsonPath('data.salida_prog', '2026-12-01T22:00:00Z')
            ->assertJsonPath('data.cierre_carga', '2026-12-01T20:00:00Z')->assertJsonPath('data.minutos_para_cierre', 480)->json('data.id');
        $this->como($t)->postJson("{$a}/vuelos", ['numero_vuelo' => 'BX201', 'origen_id' => $f['viru'], 'destino_id' => $f['alto'],
            'salida_prog' => '2026-12-01T18:00:00-04:00', 'llegada_prog' => '2026-12-01 19:05', 'capacidad_kg' => 150])->assertUnprocessable()->assertJsonValidationErrors('numero_vuelo');
        $this->como($t)->postJson("{$a}/vuelos", ['numero_vuelo' => 'BX209', 'origen_id' => $f['viru'], 'destino_id' => $f['alto'],
            'salida_prog' => '2026-12-01 18:00', 'llegada_prog' => '2026-12-01 17:00', 'capacidad_kg' => 150])->assertUnprocessable()->assertJsonValidationErrors('llegada_prog');

        // Importar la programación: crea, actualiza la que existe e informa la fila con error.
        $csv = "numero_vuelo;fecha;origen;destino;salida;llegada;matricula;capacidad_kg;capacidad_m3;cierre_carga\n"
            ."BX203;2026-12-01;VVI;LPB;21:00;22:05;CP-3030;400;;\n"
            ."BX205;2026-12-02;VVI;LPB;23:30;00:35;;400;;23:00\n"
            ."BX201;2026-12-01;VVI;LPB;18:00;19:05;CP-3031;150;;\n"
            ."BX207;2026-12-02;VVI;CBB;10:00;11:00;;400;;\n";
        $this->como($t)->post("{$a}/vuelos/importar", ['archivo' => UploadedFile::fake()->createWithContent('vuelos.csv', $csv)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.creados', 2)->assertJsonPath('data.actualizados', 1)
            ->assertJsonPath('data.errores.0.linea', 5)->assertJsonPath('data.errores.0.error', 'No hay aeropuerto CBB.');
        $vuelos = collect($this->como($t)->getJson("{$a}/vuelos?desde=2026-12-01&hasta=2026-12-02&sucursal_id={$f['viru']}")->assertOk()->assertJsonCount(3, 'data')->json('data'))->keyBy('numero_vuelo');
        $this->assertSame('CP-3031', $vuelos['BX201']['matricula']);
        $this->assertSame('2026-12-03T04:35:00Z', $vuelos['BX205']['llegada_prog']);
        $this->assertSame('2026-12-03T03:00:00Z', $vuelos['BX205']['cierre_carga']);
        $v3 = $vuelos['BX203']['id'];

        // Tres AWB de la ruta: dos de un expedidor conocido (una perecible) y una que necesita inspección.
        $awb = fn (array $extra) => $this->como($t)->postJson("{$a}/aceptaciones", $extra + ['sucursal_id' => $f['viru'], 'destino_id' => $f['alto'], 'servicio_id' => $f['servicio'],
            'consignatario' => ['nombre' => 'Beto Flores', 'documento' => '7788990', 'celular' => '71122334'], 'tipo_carga' => 'PAQ', 'naturaleza' => 'Cajas'])->assertCreated()->json('data');
        $g1 = $awb(['cliente_id' => $f['conocido'], 'modalidad_pago' => 'COLLECT', 'piezas' => [['peso_kg' => 100]]]);
        $g2 = $awb(['expedidor' => ['nombre' => 'Ana Rojas', 'documento' => '4455667'], 'modalidad_pago' => 'PREPAGO', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 100],
            'piezas' => [['peso_kg' => 50]]]);
        $g3 = $awb(['cliente_id' => $f['conocido'], 'modalidad_pago' => 'COLLECT', 'tipo_carga' => 'PEREC', 'piezas' => [['peso_kg' => 30]]]);

        // AIR-04: sin vuelo, primero la perecible; candado en la que no tiene inspección.
        $p = "{$a}/vuelos/{$v1}/planificacion";
        $tablero = $this->como($t)->getJson($p)->assertOk()->assertJsonCount(3, 'data.pendientes')->assertJsonCount(0, 'data.asignadas')
            ->assertJsonPath('data.pendientes.0.awb', $g3['awb'])->assertJsonPath('data.pendientes.0.prioridad', 'ALTA')->json('data.pendientes');
        $this->assertTrue(collect($tablero)->firstWhere('guia_id', $g2['id'])['candado']);

        $this->como($t)->postJson("{$p}/asignar", ['guia_ids' => [$g1['id'], $g2['id']], 'confirmar' => true])->assertUnprocessable()
            ->assertJsonPath('errors.guia_ids.0', "Sin inspección de seguridad aprobada: {$g2['awb']}.");
        $this->como($t)->postJson("{$p}/asignar", ['guia_ids' => [$g1['id'], $g2['id']]])->assertOk()
            ->assertJsonPath('data.vuelo.reservado_kg', 150)->assertJsonPath('data.vuelo.disponible_kg', 0)->assertJsonCount(2, 'data.asignadas')
            ->assertJsonPath('data.alertas.0.mensaje', '1 AWB sin inspección: no se pueden confirmar.');
        $this->como($t)->postJson("{$p}/asignar", ['guia_ids' => [$g3['id']]])->assertUnprocessable()
            ->assertJsonPath('errors.capacidad.0', 'Supera la capacidad del vuelo BX201 por 30 kg (quedan 0 kg).');
        $this->como($t)->postJson("{$a}/vuelos/{$v3}/planificacion/asignar", ['guia_ids' => [$g1['id']]])->assertUnprocessable()
            ->assertJsonPath('errors.guia_ids.0', "{$g1['awb']}: ya está en el vuelo BX201: usá Desembarcar para moverla.");

        $this->como($t)->postJson("{$p}/confirmar", ['guia_ids' => [$g2['id']]])->assertUnprocessable()->assertJsonValidationErrors('guia_ids');
        $this->como($t)->postJson("{$p}/confirmar", ['guia_ids' => [$g1['id']]])->assertOk()
            ->assertJsonPath('data.vuelo.confirmado_kg', 100)->assertJsonPath('data.vuelo.reservado_kg', 50);

        // Desembarcar con motivo y pasar al BX203.
        $this->como($t)->postJson("{$p}/desembarcar", ['guia_id' => $g2['id']])->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->como($t)->postJson("{$p}/desembarcar", ['guia_id' => $g2['id'], 'motivo' => 'Prioridad a la perecible', 'vuelo_destino_id' => $v3])->assertOk()
            ->assertJsonPath('data.desde.disponible_kg', 50)->assertJsonPath('data.hacia.reservado_kg', 50)->assertJsonPath('data.hacia.numero_vuelo', 'BX203');
        $this->tenant->run(fn () => $this->assertDatabaseHas('vuelo_reserva', ['vuelo_id' => $v1, 'guia_id' => $g2['id'], 'estado' => 'DESCARGADA',
            'motivo_descarga' => 'Prioridad a la perecible', 'movida_a_vuelo_id' => $v3]));
        tenancy()->end();
        $this->como($t)->postJson("{$p}/asignar", ['guia_ids' => [$g3['id']], 'confirmar' => true])->assertOk()
            ->assertJsonPath('data.vuelo.confirmado_kg', 130)->assertJsonCount(0, 'data.pendientes');

        // La capacidad no baja de lo asignado.
        $this->como($t)->patchJson("{$a}/vuelos/{$v1}", ['capacidad_kg' => 100])->assertUnprocessable()->assertJsonValidationErrors('capacidad_kg');
        $this->como($t)->patchJson("{$a}/vuelos/{$v1}", ['capacidad_kg' => 140, 'matricula' => 'CP-3100'])->assertOk()
            ->assertJsonPath('data.disponible_kg', 10)->assertJsonPath('data.matricula', 'CP-3100');

        // Cancelar el BX203 libera la reserva: la AWB vuelve a "sin vuelo"; se reprograma y se reasigna.
        $this->como($t)->postJson("{$a}/vuelos/{$v3}/estado", ['estado' => 'CANCELADO'])->assertOk()->assertJsonPath('data.reservas_liberadas', 1)->assertJsonPath('data.awb', 0);
        $this->como($t)->postJson("{$a}/vuelos/{$v3}/planificacion/asignar", ['guia_ids' => [$g2['id']]])->assertUnprocessable()->assertJsonValidationErrors('vuelo');
        $this->como($t)->getJson($p)->assertJsonCount(1, 'data.pendientes')->assertJsonPath('data.pendientes.0.guia_id', $g2['id']);
        $this->como($t)->postJson("{$a}/vuelos/{$v3}/estado", ['estado' => 'PROGRAMADO'])->assertOk();
        $this->como($t)->postJson("{$a}/vuelos/{$v3}/estado", ['estado' => 'DESPEGADO'])->assertUnprocessable();
        $this->como($t)->postJson("{$a}/vuelos/{$v3}/planificacion/asignar", ['guia_ids' => [$g2['id']]])->assertOk()->assertJsonPath('data.vuelo.reservado_kg', 50);

        $this->como($this->token('caja@air.test'))->getJson("{$a}/vuelos")->assertForbidden()->assertJsonPath('permiso', 'aire.vuelos');
    }
}
