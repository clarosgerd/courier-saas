<?php

namespace Tests\Feature\StageAdmin;

use App\Mail\AlertasFlota;
use App\Models\Branch;
use App\Models\DocumentoVehiculo;
use App\Models\Rol;
use App\Models\Vehiculo;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

/** ADM-06 F2 -- resumen diario por correo de las alertas de la flota. */
class AlertasFlotaAvisoTest extends StageAdminTestCase
{
    public function test_manda_el_resumen_a_quienes_gestionan_la_flota(): void
    {
        $this->aMediodiaEnBolivia();
        $this->empresa('test-sa-aviso-flota');
        $this->usuario('admin@sa-avf.test');
        $this->usuario('baja@sa-avf.test', 'admin', ['is_active' => false]);
        $this->usuario('caja@sa-avf.test', 'cajero');
        $this->tenant->run(function () {
            $rol = Rol::create(['codigo' => 'jefe_flota', 'nombre' => 'Jefe de flota']);
            $rol->sincronizarPermisos(['flota.gestionar']);
        });
        tenancy()->end();
        $this->usuario('jefe@sa-avf.test', 'jefe_flota');
        $correr = function () {
            $salida = $this->tenant->run(function () {
                Artisan::call('flota:avisar-alertas');

                return Artisan::output();
            });
            tenancy()->end();

            return $salida;
        };

        // Sin vehículos con alertas: no manda nada.
        $this->assertStringContainsString('sin alertas de flota', $correr());
        Mail::assertNothingQueued();

        $this->tenant->run(function () {
            $s = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x']);
            $v = Vehiculo::create(['placa' => '3456CDE', 'tipo_transporte' => 'MOTO', 'sucursal_id' => $s->id, 'capacidad_kg' => 30, 'capacidad_m3' => 0.1]);
            DocumentoVehiculo::create(['vehiculo_id' => $v->id, 'tipo' => 'SOAT', 'vence_en' => now()->subDays(3)->toDateString()]);
            DocumentoVehiculo::create(['vehiculo_id' => $v->id, 'tipo' => 'SEGURO', 'vence_en' => now()->addDays(20)->toDateString()]);
        });
        tenancy()->end();

        // Lo reciben el admin activo y el rol propio con flota.gestionar; no el cajero ni el admin dado de baja.
        $this->assertStringContainsString('2 alerta(s) a 2 destinatario(s)', $correr());
        Mail::assertQueued(AlertasFlota::class, 2);
        foreach (['admin@sa-avf.test', 'jefe@sa-avf.test'] as $email) {
            Mail::assertQueued(AlertasFlota::class, fn ($m) => $m->hasTo($email));
        }
        Mail::assertQueued(AlertasFlota::class, function (AlertasFlota $m) {
            $this->assertSame('Test-sa-aviso-flota: 2 alerta(s) de flota · 1 urgente(s)', ucfirst($m->envelope()->subject));
            $html = $m->render();
            $this->assertStringContainsString('3456CDE', $html);
            $this->assertStringContainsString('SOAT vencido hace 3 día(s)', $html);

            return true;
        });

        // Apagado desde Empresa: no manda.
        $admin = $this->token('admin@sa-avf.test');
        $this->como($admin)->patchJson("{$this->base}/admin/empresa", ['flota' => ['aviso_diario' => false]])->assertOk()
            ->assertJsonPath('data.flota.aviso_diario', false);
        $this->assertStringContainsString('desactivado', $correr());
        Mail::assertQueued(AlertasFlota::class, 2);
    }
}
