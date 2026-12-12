<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Branch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** ADM-06 Flota F2: inicio de jornada con km y checklist, vehículo no apto, mantenimientos, documentos y alertas. */
class FlotaF2Test extends StageAdminTestCase
{
    public function test_inspecciones_mantenimientos_documentos_y_alertas(): void
    {
        $this->aMediodiaEnBolivia();
        Storage::fake('local');
        $this->empresa('test-sa-flota-f2');
        $this->usuario('admin@sa-f2.test');
        $ana = $this->usuario('ana@sa-f2.test', 'mensajero');
        $this->usuario('caja@sa-f2.test', 'cajero');
        $sucursal = $this->tenant->run(fn () => Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x'])->id);
        tenancy()->end();
        $admin = $this->token('admin@sa-f2.test');
        $v = "{$this->base}/admin/vehiculos";

        $furgon = $this->como($admin)->postJson($v, ['placa' => '2345BCD', 'tipo_transporte' => 'FURGON', 'sucursal_id' => $sucursal, 'capacidad_kg' => 1000, 'capacidad_m3' => 2])
            ->assertCreated()->assertJsonPath('data.estado', 'OPERATIVO')->json('data.id');
        $this->como($admin)->postJson("{$v}/{$furgon}/asignaciones", ['user_id' => $ana, 'desde' => now()->toDateString()])->assertCreated();
        $this->como($admin)->postJson("{$v}/{$furgon}/mantenimientos", ['tipo' => 'PREVENTIVO', 'descripcion' => 'Cambio de aceite', 'fecha' => now()->subDays(10)->toDateString(),
            'km' => 10000, 'proximo_km' => 9000])->assertUnprocessable()->assertJsonValidationErrors('proximo_km');
        $this->como($admin)->postJson("{$v}/{$furgon}/mantenimientos", ['tipo' => 'PREVENTIVO', 'descripcion' => 'Cambio de aceite', 'fecha' => now()->subDays(10)->toDateString(),
            'km' => 9800, 'costo' => 250, 'taller' => 'Taller Sur', 'proximo_km' => 10300, 'proxima_fecha' => now()->addMonths(3)->toDateString()])->assertCreated();

        // MSG-02: el mensajero inicia la jornada con su vehículo asignado, km y checklist.
        $tAna = $this->token('ana@sa-f2.test');
        $j = "{$this->base}/jornada";
        $ok = ['luces' => true, 'frenos' => true, 'llantas' => true, 'documentos' => true, 'casco' => true, 'caja_carga' => true];
        $this->como($tAna)->postJson("{$j}/iniciar", ['km_inicio' => 10000, 'checklist' => ['luces' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors('checklist.frenos');
        $this->como($tAna)->postJson("{$j}/iniciar", ['km_inicio' => 9500, 'checklist' => $ok])
            ->assertUnprocessable()->assertJsonValidationErrors('km_inicio'); // el mantenimiento marcó 9800
        $this->como($tAna)->postJson("{$j}/iniciar", ['km_inicio' => 10000, 'checklist' => ['frenos' => false] + $ok])
            ->assertUnprocessable()->assertJsonValidationErrors('observaciones');
        $this->como($tAna)->post("{$j}/iniciar", [
            'km_inicio' => 10000, 'checklist' => ['frenos' => '0'] + $ok, 'observaciones' => 'Freno trasero largo',
            'foto_tablero' => UploadedFile::fake()->image('tablero.jpg'), 'foto_falla' => UploadedFile::fake()->image('freno.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.jornada.vehiculo.placa', '2345BCD')->assertJsonPath('data.jornada.km_inicio', 10000)
            ->assertJsonPath('data.inspeccion.apto', false)->assertJsonPath('data.inspeccion.fallas', ['frenos'])
            ->assertJsonPath('data.avisos', fn ($a) => collect($a)->contains(fn ($t) => str_contains($t, 'Frenos')));
        $this->como($tAna)->postJson("{$j}/iniciar", ['km_inicio' => 10001, 'checklist' => $ok])->assertUnprocessable()->assertJsonValidationErrors('jornada');

        // La flota lo ve NO APTO hasta un correctivo.
        $this->como($admin)->getJson("{$v}/{$furgon}")->assertOk()
            ->assertJsonPath('data.estado', 'NO_APTO')->assertJsonPath('data.estado_motivo', 'Inspección con fallas: Frenos')
            ->assertJsonPath('data.inspecciones.0.fallas', ['frenos'])->assertJsonPath('data.inspecciones.0.con_foto', true)
            ->assertJsonPath('data.km_actual', 10000);
        $insp = $this->como($admin)->getJson("{$v}/{$furgon}/inspecciones?solo_fallas=1")->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');
        $this->como($admin)->get("{$v}/{$furgon}/inspecciones/{$insp}/foto")->assertOk();
        $this->como($admin)->getJson("{$this->base}/admin/flota/alertas")->assertOk()
            ->assertJsonPath('data.0.tipo', 'INSPECCION')->assertJsonPath('data.0.nivel', 'ALTA')->assertJsonCount(6, 'meta.checklist');
        $this->como($admin)->postJson("{$v}/{$furgon}/mantenimientos", ['tipo' => 'CORRECTIVO', 'descripcion' => 'Ajuste de frenos', 'fecha' => now()->toDateString(), 'km' => 10010, 'costo' => 120])
            ->assertCreated()->assertJsonPath('estado.estado', 'OPERATIVO');

        // Km final: no menor que el inicial; queda el recorrido del día.
        $this->como($tAna)->postJson("{$j}/finalizar", ['km_fin' => 9999])->assertUnprocessable()->assertJsonValidationErrors('km_fin');
        $this->como($tAna)->postJson("{$j}/finalizar", ['km_fin' => 10250])->assertOk()->assertJsonPath('data.jornada.km_recorridos', 250);
        $this->como($tAna)->postJson("{$j}/finalizar", ['km_fin' => 10300])->assertUnprocessable()->assertJsonValidationErrors('jornada');

        // Documentos: SOAT por vencer (con archivo), seguro vencido; renovar quita la alerta.
        $soat = $this->como($admin)->post("{$v}/{$furgon}/documentos", [
            'tipo' => 'SOAT', 'numero' => 'SOAT-2026-1', 'vence_en' => now()->addDays(10)->toDateString(),
            'archivo' => UploadedFile::fake()->create('soat.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.estado', 'POR_VENCER')->assertJsonPath('data.con_archivo', true)->json('data.id');
        $this->como($admin)->postJson("{$v}/{$furgon}/documentos", ['tipo' => 'SEGURO', 'vence_en' => now()->subDay()->toDateString()])
            ->assertCreated()->assertJsonPath('data.estado', 'VENCIDO')->assertJsonPath('data.dias_para_vencer', -1);
        $this->como($admin)->get("{$v}/{$furgon}/documentos/{$soat}/archivo")->assertOk();

        $alertas = $this->como($admin)->getJson("{$this->base}/admin/flota/alertas?vehiculo_id={$furgon}")->assertOk()->json('data');
        $this->assertSame(['DOCUMENTO:ALTA', 'MANTENIMIENTO:MEDIA', 'DOCUMENTO:BAJA'], array_map(fn ($a) => $a['tipo'].':'.$a['nivel'], $alertas));
        $this->assertSame('SEGURO vencido hace 1 día(s)', $alertas[0]['detalle']);
        $this->assertStringContainsString('a los 10300 km (va en 10250)', $alertas[1]['detalle']);

        $this->como($admin)->post("{$v}/{$furgon}/documentos/{$soat}", ['vence_en' => now()->addYear()->toDateString()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.estado', 'VIGENTE');
        $this->como($admin)->getJson("{$v}/{$furgon}")->assertOk()
            ->assertJsonPath('data.estado', 'OPERATIVO')
            ->assertJsonPath('data.km_actual', 10250)
            ->assertJsonPath('data.km_por_jornada.0.km', 250)
            ->assertJsonPath('data.proximo_mantenimiento.km', 10300)->assertJsonPath('data.proximo_mantenimiento.faltan_km', 50)
            ->assertJsonCount(2, 'data.documentos')->assertJsonCount(2, 'data.alertas');
        $this->como($admin)->getJson("{$v}/{$furgon}/mantenimientos")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.costo_12_meses', 370);

        // Permisos: el cajero no ve la flota.
        $this->como($this->token('caja@sa-f2.test'))->getJson("{$this->base}/admin/flota/alertas")->assertForbidden();
    }
}
