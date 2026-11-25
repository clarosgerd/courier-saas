<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Arqueo;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;

/** Caja del mostrador: lo no rendido de días anteriores sigue en la caja hasta el próximo cierre. */
class MostradorCajaPendienteTest extends StageAdminTestCase
{
    public function test_cobros_sin_cerrar_de_ayer_siguen_en_la_caja_y_se_rinden_en_el_proximo_cierre(): void
    {
        $this->empresa('test-sa-caja-pend');
        $ope = $this->usuario('ope@sa-cpend.test', 'operador');
        [$sucursal, $cliente, $servicio, $lpb] = $this->tenant->run(function () use ($ope) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $s = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            User::find($ope)->sucursales()->sync([$s->id]);
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->subDays(5)->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 50, 'importe_kg_adicional' => 0]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'celular' => '70000001', 'canal_alta' => 'ADMIN']);

            return [$s->id, $cliente->id, $servicio->id, $lpb->id];
        });
        tenancy()->end();
        $t = $this->token('ope@sa-cpend.test');
        $m = "{$this->base}/mostrador";
        $envio = fn (array $cobro) => [
            'cliente_id' => $cliente, 'servicio_id' => $servicio, 'ciudad_destino_id' => $lpb, 'modalidad_pago' => 'PREPAGO',
            'destinatario' => ['nombre' => 'Pedro', 'celular' => '76543210', 'direccion' => 'Calle 1'], 'piezas' => [['peso_kg' => 1]], 'cobro' => $cobro,
        ];

        // Ayer cobró 50 en efectivo y no cerró la caja.
        $this->travel(-1)->days();
        $this->como($t)->postJson("{$m}/admisiones", $envio(['medio' => 'EFECTIVO', 'recibido' => 50]))->assertCreated();
        $this->travelBack();
        // Un abono de cuenta corriente por transferencia no es plata de la caja del mostrador.
        $this->tenant->run(fn () => Pago::create(['cliente_id' => $cliente, 'concepto' => 'ABONO_CC', 'medio' => 'TRANSFERENCIA', 'importe' => 300,
            'estado' => 'CONFIRMADO', 'cobrado_por' => $ope, 'sucursal_id' => $sucursal, 'pagado_en' => now(), 'referencia_externa' => 'TR-1']));
        tenancy()->end();

        $this->como($t)->getJson("{$m}/caja")->assertOk()
            ->assertJsonPath('data.efectivo', 50)->assertJsonPath('data.cantidad_cobros', 1)->assertJsonPath('data.cierres_hoy', 0)
            ->assertJsonPath('data.pendiente_dias_anteriores.efectivo', 50)
            ->assertJsonPath('data.pendiente_dias_anteriores.desde_fecha', now()->subDay()->toDateString());

        // Hoy cobra 50 por QR; el cierre rinde las dos (el efectivo esperado es el de ayer).
        $this->como($t)->postJson("{$m}/admisiones", $envio(['medio' => 'QR', 'referencia' => 'QR-77']))->assertCreated();
        $this->como($t)->getJson("{$m}/caja")->assertOk()
            ->assertJsonPath('data.efectivo', 50)->assertJsonPath('data.qr', 50)->assertJsonPath('data.cantidad_cobros', 2)
            ->assertJsonPath('data.pendiente_dias_anteriores.cantidad_cobros', 1);
        $this->como($t)->postJson("{$m}/caja/cerrar", ['importe_entregado' => 50])->assertCreated()
            ->assertJsonPath('data.esperado', 50)->assertJsonPath('data.diferencia', 0)->assertJsonPath('data.qr', 50);
        $this->como($t)->getJson("{$m}/caja")->assertOk()
            ->assertJsonPath('data.cantidad_cobros', 0)->assertJsonPath('data.pendiente_dias_anteriores', null)->assertJsonPath('data.cierres_hoy', 1);
    }

    public function test_la_migracion_ata_los_cobros_viejos_al_cierre_que_los_rindio(): void
    {
        $this->empresa('test-sa-caja-mig');
        $ope = $this->usuario('ope@sa-cmig.test', 'operador');
        $this->tenant->run(function () use ($ope) {
            $s = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => 'Santa Cruz', 'address' => 'x']);
            $c = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'canal_alta' => 'ADMIN']);
            $dia = now()->subDays(3)->startOfDay();
            $pago = fn (string $hora, string $ref) => Pago::create(['cliente_id' => $c->id, 'concepto' => 'FLETE', 'medio' => 'EFECTIVO', 'importe' => 10,
                'estado' => 'CONFIRMADO', 'cobrado_por' => $ope, 'sucursal_id' => $s->id, 'pagado_en' => $dia->copy()->setTimeFromTimeString($hora), 'referencia_externa' => $ref]);
            $arqueo = fn (string $hora) => Arqueo::create(['sucursal_id' => $s->id, 'responsable_id' => $ope, 'realizado_por' => $ope, 'importe_esperado' => 10,
                'importe_entregado' => 10, 'estado' => 'DECLARADO', 'declarado_en' => $dia->copy()->setTimeFromTimeString($hora), 'realizado_en' => $dia->copy()->setTimeFromTimeString($hora)]);
            $manana = $pago('09:00', 'A');
            $cierre1 = $arqueo('12:00');
            $tarde = $pago('15:00', 'B');
            $cierre2 = $arqueo('19:00');
            $sinCerrar = $pago('20:00', 'C'); // después del último cierre del día: queda pendiente

            (require database_path('migrations/tenant/2026_11_25_140000_vincular_cobros_viejos_a_su_cierre_de_caja.php'))->up();

            $this->assertSame([$cierre1->id, $cierre2->id, null], [$manana->fresh()->arqueo_id, $tarde->fresh()->arqueo_id, $sinCerrar->fresh()->arqueo_id]);
        });
        tenancy()->end();
    }
}
