<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Arqueo;
use App\Models\Branch;
use App\Models\Jornada;
use App\Models\VehiculoAsignacion;
use Illuminate\Database\QueryException;

/** StageADMIN · ADM-05 Personal y ADM-06 Flota, capacidad y asignación. */
class PersonalFlotaApiTest extends StageAdminTestCase
{
    public function test_flota_capacidad_asignacion_un_vehiculo_por_mensajero_y_ficha_del_personal(): void
    {
        $this->aMediodiaEnBolivia();
        $this->empresa('test-sa-flota');
        $this->usuario('admin@sa-flota.test');
        $ana = $this->usuario('ana@sa-flota.test', 'mensajero');
        $beto = $this->usuario('beto@sa-flota.test', 'mensajero');
        $caja = $this->usuario('caja@sa-flota.test', 'cajero');
        $sucursal = $this->tenant->run(fn () => Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x'])->id);
        tenancy()->end();
        $admin = $this->token('admin@sa-flota.test');
        $v = "{$this->base}/admin/vehiculos";

        // Volumen calculado de las medidas de la caja: 150 × 120 × 100 cm = 1,8 m³.
        $furgon = $this->como($admin)->postJson($v, [
            'placa' => '1234 abc', 'tipo_transporte' => 'FURGON', 'sucursal_id' => $sucursal, 'marca' => 'Toyota', 'modelo' => 'Hiace',
            'capacidad_kg' => 1200, 'caja_largo_cm' => 150, 'caja_ancho_cm' => 120, 'caja_alto_cm' => 100,
        ])->assertCreated()
            ->assertJsonPath('data.placa', '1234ABC')
            ->assertJsonPath('data.capacidad_m3', 1.8)
            ->assertJsonPath('data.mensajero', null)
            ->json('data.id');

        // Sin medidas ni volumen → 422; con volumen a mano → ok.
        $this->como($admin)->postJson($v, ['placa' => 'MOTO1', 'tipo_transporte' => 'MOTO', 'sucursal_id' => $sucursal, 'capacidad_kg' => 30])
            ->assertUnprocessable()->assertJsonValidationErrors('capacidad_m3');
        $moto = $this->como($admin)->postJson($v, ['placa' => 'MOTO1', 'tipo_transporte' => 'MOTO', 'sucursal_id' => $sucursal, 'capacidad_kg' => 30, 'capacidad_m3' => 0.12])
            ->assertCreated()->assertJsonPath('data.capacidad_m3', 0.12)->json('data.id');
        $this->como($admin)->postJson($v, ['placa' => '1234-ABC', 'tipo_transporte' => 'NAVE', 'sucursal_id' => $sucursal, 'capacidad_kg' => 1, 'capacidad_m3' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['tipo_transporte']);

        $hoy = now()->toDateString();
        $this->como($admin)->postJson("{$v}/{$furgon}/asignaciones", ['user_id' => $ana, 'desde' => $hoy])->assertCreated()
            ->assertJsonPath('data.mensajero.nombre', 'Ana');
        $this->como($admin)->postJson("{$v}/{$furgon}/asignaciones", ['user_id' => $caja, 'desde' => $hoy])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');

        // Ana ya tiene el furgón: asignarle la moto pide confirmación; con cerrar_anterior, se mueve.
        $this->como($admin)->postJson("{$v}/{$moto}/asignaciones", ['user_id' => $ana, 'desde' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonPath('errors.user_id.0', fn ($m) => str_contains($m, '1234ABC'));
        $this->como($admin)->postJson("{$v}/{$moto}/asignaciones", ['user_id' => $ana, 'desde' => now()->addDay()->toDateString(), 'cerrar_anterior' => true])
            ->assertCreated();
        $this->como($admin)->getJson("{$v}/{$furgon}")->assertOk()
            ->assertJsonPath('data.mensajero.nombre', 'Ana') // hoy todavía lo usa
            ->assertJsonPath('data.asignaciones.0.hasta', $hoy);

        // Cambiar el mensajero del furgón: la asignación anterior del vehículo se cierra sola.
        $this->como($admin)->postJson("{$v}/{$furgon}/asignaciones", ['user_id' => $beto, 'desde' => now()->addDays(2)->toDateString()])->assertCreated();
        $this->como($admin)->postJson("{$v}/{$moto}/liberar")->assertOk()->assertJsonPath('data.mensajero', null);

        // La base impide dos vehículos a la vez para el mismo mensajero (aunque alguien saltee la API).
        $this->tenant->run(function () use ($moto, $beto) {
            try {
                VehiculoAsignacion::create(['vehiculo_id' => $moto, 'user_id' => $beto, 'desde' => now()->addDays(5)->toDateString()]);
                $this->fail('La base aceptó dos vehículos a la vez.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('vehiculo_asignacion_un_vehiculo_por_mensajero', $e->getMessage());
            }
        });
        tenancy()->end();

        // Ficha del personal: jornada con km y diferencia de caja.
        $this->tenant->run(function () use ($ana, $furgon, $sucursal) {
            $jornada = Jornada::create(['user_id' => $ana, 'vehiculo_id' => $furgon, 'sucursal_id' => $sucursal, 'fecha' => now()->toDateString(),
                'km_inicio' => 10500, 'km_fin' => 10562, 'estado' => 'CERRADA']);
            Arqueo::create(['sucursal_id' => $sucursal, 'jornada_id' => $jornada->id, 'responsable_id' => $ana,
                'importe_esperado' => 350, 'importe_entregado' => 340]);
        });
        tenancy()->end();

        $p = "{$this->base}/admin/personal";
        $this->como($admin)->patchJson("{$p}/{$ana}", ['tipo_documento' => 'CI', 'nro_documento' => '7654321', 'codigo_interno' => 'M-01', 'estado_personal' => 'VACACION'])
            ->assertOk()->assertJsonPath('data.estado_personal', 'VACACION')->assertJsonPath('data.acceso_activo', true);
        $this->como($admin)->patchJson("{$p}/{$beto}", ['codigo_interno' => 'M-01', 'tipo_documento' => 'XX'])
            ->assertUnprocessable()->assertJsonValidationErrors(['codigo_interno', 'tipo_documento']);

        $this->como($admin)->getJson("{$p}/{$ana}")->assertOk()
            ->assertJsonPath('data.jornadas.0.km', 62)
            ->assertJsonPath('data.jornadas.0.diferencia_caja', -10)
            ->assertJsonPath('data.jornadas.0.vehiculo', '1234ABC')
            // La moto (desde mañana) se liberó hoy antes de empezar: se anuló, queda solo el furgón.
            ->assertJsonCount(1, 'data.vehiculos')
            ->assertJsonPath('data.vehiculos.0.placa', '1234ABC')
            ->assertJsonPath('data.puntaje', null);
        $this->como($admin)->getJson("{$v}/{$furgon}")->assertOk()
            ->assertJsonPath('data.km_actual', 10562)
            ->assertJsonPath('data.km_por_jornada.0.km', 62);

        $this->como($admin)->getJson("{$p}?role=mensajero&estado_personal=VACACION")->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.codigo_interno', 'M-01');
        $this->como($this->token('caja@sa-flota.test'))->getJson($v)->assertForbidden();
    }
}
