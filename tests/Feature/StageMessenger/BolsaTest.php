<?php

namespace Tests\Feature\StageMessenger;

use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\Parametro;
use App\Models\SolicitudRecojo;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageMESSENGER · MSG-04 Bolsa de recojos. */
class BolsaTest extends StageAdminTestCase
{
    public function test_bolsa_por_cercania_aceptar_y_carrera(): void
    {
        // Martes 1/12/2026 10:00 en La Paz (14:00 UTC).
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-msg-bolsa');
        $moto = $this->usuario('moto@msg.test', 'mensajero');
        $moto2 = $this->usuario('moto2@msg.test', 'mensajero');
        $this->usuario('caja@msg.test', 'cajero');
        $f = $this->tenant->run(function () use ($moto, $moto2) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            foreach ([$moto, $moto2] as $u) {
                User::find($u)->sucursales()->sync([$scz->id]);
                DB::table('users')->where('id', $u)->update(['ultima_posicion' => DB::raw("ST_GeogFromText('POINT(-63.180 -17.780)')"), 'ultima_posicion_en' => now()->format('Y-m-d H:i:s')]);
            }
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN']);
            $recojo = function ($lng, $lat, $sucursal, $dia = '2026-12-01') use ($cliente, $vvi) {
                $d = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'Calle', 'numero' => (string) abs((int) ($lng * 1000)), 'punto' => [$lng, $lat]]);

                return SolicitudRecojo::create(['cliente_id' => $cliente->id, 'direccion_id' => $d->id, 'sucursal_id' => $sucursal->id,
                    'ventana_desde' => "{$dia} 15:00:00", 'ventana_hasta' => "{$dia} 17:00:00", 'piezas_estimadas' => 3, 'publicada_en' => '2026-12-01 09:30:00'])->id;
            };

            return [
                'cerca' => $recojo(-63.184, -17.781, $scz),      // ~450 m
                'medio' => $recojo(-63.180, -17.793, $scz),      // ~1,4 km
                'lejos' => $recojo(-63.300, -17.900, $scz),      // fuera del radio de 3 km
                'otra' => $recojo(-63.181, -17.780, $lpz),       // otra sucursal
                'manana' => $recojo(-63.182, -17.781, $scz, '2026-12-02'),
            ];
        });
        tenancy()->end();
        $t = $this->token('moto@msg.test');
        $b = "{$this->base}/mensajero/bolsa";

        // Los de su sucursal, de hoy, dentro del radio, del más cercano al más lejano.
        $this->como($t)->getJson($b)->assertOk()->assertJsonCount(2, 'data.recojos')
            ->assertJsonPath('data.recojos.0.id', $f['cerca'])->assertJsonPath('data.recojos.0.distancia_m', fn ($m) => $m > 300 && $m < 600)
            ->assertJsonPath('data.recojos.0.publicado_hace_min', 30)->assertJsonPath('data.recojos.0.franja', '15:00–17:00')
            ->assertJsonPath('data.recojos.0.bultos', 3)->assertJsonPath('data.recojos.1.id', $f['medio'])
            ->assertJsonPath('data.posicion.lat', -17.78)->assertJsonPath('data.contador.texto', 'Tienes 0 de 10 recojos simultáneos');

        // Aceptar (tope 1): se suma a sus recojos; otro mensajero llega tarde; al tope no acepta más.
        $this->tenant->run(fn () => Parametro::updateOrCreate(['clave' => 'operacion.limite_recojos_por_mensajero'], ['valor' => 1]));
        tenancy()->end();
        $this->como($t)->postJson("{$b}/{$f['cerca']}/aceptar")->assertOk()->assertJsonPath('data.estado', 'ACEPTADA')
            ->assertJsonPath('data.tarea_id', fn ($id) => $id > 0)->assertJsonPath('data.contador.texto', 'Tienes 1 de 1 recojos simultáneos');
        $t2 = $this->token('moto2@msg.test');
        $this->como($t2)->postJson("{$b}/{$f['cerca']}/aceptar")->assertStatus(409)->assertJsonPath('codigo', 'YA_TOMADO')
            ->assertJsonPath('message', 'Otro mensajero ya aceptó este recojo.');
        $this->como($t)->postJson("{$b}/{$f['otra']}/aceptar")->assertForbidden()->assertJsonPath('codigo', 'OTRA_SUCURSAL');
        $this->como($t)->postJson("{$b}/{$f['medio']}/aceptar")->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->como($t)->getJson($b)->assertJsonCount(1, 'data.recojos');
        $this->como($t)->getJson("{$this->base}/mensajero/hoy")->assertJsonPath('data.resumen.recojos', 1)->assertJsonPath('data.recojos.0.nombre', 'Tienda Kantuta');

        // Permisos.
        $this->como($this->token('caja@msg.test'))->getJson($b)->assertForbidden()->assertJsonPath('permiso', 'recojo.aceptar');
    }
}
