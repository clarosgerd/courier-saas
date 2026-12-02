<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Servicio;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/** StageADMIN · ADM-26 Talonarios y agencias: rangos impresos, numeración que los saltea, comisión e indicador. */
class TalonariosTest extends StageAdminTestCase
{
    public function test_talonarios_agencias_e_indicador(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->empresa('test-adm-talonarios');
        $this->usuario('admin@tal.test');
        $this->usuario('ope@tal.test', 'operador');
        $f = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $pts = Branch::create(['abreviatura' => 'PTS', 'name' => 'Potosí', 'tipo' => 'AGENCIA', 'city' => 'Potosí', 'ciudad_id' => $vvi->id, 'address' => 'y']);
            $servicio = Servicio::create(['codigo' => 'EST', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL']);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Tienda Kantuta', 'canal_alta' => 'ADMIN']);
            $this->guia = fn (int $sucursal, array $extra = []) => app(CreateGuiaAction::class)->handle([
                'canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $sucursal, 'servicio_id' => $servicio->id,
                'sender_name' => 'K', 'sender_phone' => '7', 'sender_address' => 'x', 'recipient_name' => 'Ana', 'recipient_phone' => '7', 'recipient_address' => 'y',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'modalidad_pago' => 'CREDITO', 'piezas' => [['peso_kg' => 1]], ...$extra]);
            foreach (range(1, 3) as $_) {
                ($this->guia)($scz->id);
            }

            return ['scz' => $scz->id, 'pts' => $pts->id];
        });
        tenancy()->end();
        $t = $this->token('admin@tal.test');
        $a = "{$this->base}/admin";

        // Nuevo talonario: propone el siguiente rango libre; avisa si se superpone o pisa números entregados.
        $this->como($t)->getJson("{$a}/talonarios/propuesta?cantidad=50")->assertOk()->assertJsonPath('data.desde', 4)->assertJsonPath('data.hasta', 53);
        $tal = $this->como($t)->postJson("{$a}/talonarios", ['sucursal_id' => $f['pts'], 'cantidad' => 50, 'entregado_a' => 'María'])->assertCreated()
            ->assertJsonPath('data.desde', 4)->assertJsonPath('data.hasta', 53)->assertJsonPath('data.usados', 0)->assertJsonPath('data.sucursal.abreviatura', 'PTS')->json('data.id');
        $this->como($t)->postJson("{$a}/talonarios", ['sucursal_id' => $f['scz'], 'cantidad' => 10, 'desde' => 30, 'entregado_a' => 'Pedro'])->assertUnprocessable()
            ->assertJsonPath('errors.desde.0', 'Se superpone con el talonario 4 a 53.');
        $this->como($t)->postJson("{$a}/talonarios", ['sucursal_id' => $f['scz'], 'cantidad' => 2, 'desde' => 2, 'entregado_a' => 'Pedro'])->assertUnprocessable()
            ->assertJsonPath('errors.desde.0', 'La guía 2 ya existe: el talonario no puede incluir números entregados.');
        $this->como($t)->getJson("{$a}/talonarios/propuesta?cantidad=10")->assertJsonPath('data.desde', 54);
        // ADM-18 no lo muestra ni lo edita.
        $this->como($t)->getJson("{$a}/numeracion")->assertOk()->assertJsonMissingPath('data.1');
        $this->como($t)->patchJson("{$a}/numeracion/{$tal}", ['activo' => false])->assertNotFound();

        // La numeración automática saltea el talonario; un número del talonario solo lo usa su agencia.
        $this->tenant->run(function () use ($f) {
            $this->assertSame(54, ($this->guia)($f['scz'])->numero);
            $this->assertSame(10, ($this->guia)($f['pts'], ['canal' => 'TALONARIO', 'numero' => 10])->numero);
            foreach ([[$f['scz'], 11, 'otra sucursal'], [$f['scz'], 900, 'ningún talonario']] as [$suc, $num, $msj]) {
                try {
                    ($this->guia)($suc, ['canal' => 'TALONARIO', 'numero' => $num]);
                    $this->fail("Debió rechazar la guía {$num}.");
                } catch (QueryException $e) {
                    $this->assertStringContainsString($msj, $e->getMessage());
                }
            }
        });
        tenancy()->end();
        $this->como($t)->getJson("{$a}/talonarios/{$tal}")->assertOk()->assertJsonPath('data.usados', 1)->assertJsonPath('data.avance', 0.02);
        $this->como($t)->get("{$a}/talonarios/{$tal}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($t)->getJson("{$a}/talonarios?sucursal_id={$f['pts']}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.impreso', true);

        // Anulado: ya no se usan sus números.
        $this->como($t)->postJson("{$a}/talonarios/{$tal}/anular", ['motivo' => 'Se extravió'])->assertOk()->assertJsonPath('data.anulado', true);
        $this->como($t)->postJson("{$a}/talonarios/{$tal}/anular", ['motivo' => 'x'])->assertUnprocessable();
        $this->tenant->run(function () use ($f) {
            try {
                ($this->guia)($f['pts'], ['canal' => 'TALONARIO', 'numero' => 12]);
                $this->fail('Debió rechazar el talonario anulado.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('está anulado', $e->getMessage());
            }
        });
        tenancy()->end();

        // Agencias: comisión 10 % desde el 1/12; una nueva desde el 15/12 cierra la anterior. Solo para agencias.
        $this->como($t)->postJson("{$a}/agencias/{$f['pts']}/comisiones", ['porcentaje' => 10, 'vigente_desde' => '2026-12-01'])->assertCreated()
            ->assertJsonPath('data.comision_vigente.porcentaje', 10);
        $this->como($t)->postJson("{$a}/agencias/{$f['pts']}/comisiones", ['porcentaje' => 8, 'monto_por_guia' => 1, 'vigente_desde' => '2026-12-15'])->assertCreated()
            ->assertJsonPath('data.historial.1.vigente_hasta', '2026-12-14')->assertJsonPath('data.comision_vigente.porcentaje', 10);
        $this->como($t)->postJson("{$a}/agencias/{$f['pts']}/comisiones", ['porcentaje' => 5, 'vigente_desde' => '2026-12-10'])->assertUnprocessable()->assertJsonValidationErrors('vigente_desde');
        $this->como($t)->postJson("{$a}/agencias/{$f['scz']}/comisiones", ['porcentaje' => 5, 'vigente_desde' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('sucursal');
        $this->como($t)->getJson("{$a}/agencias")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Potosí');

        // Reporte: la guía del talonario (Bs 0 a crédito sin tarifa) cuenta, con su comisión del día.
        $this->tenant->run(fn () => \DB::table('guia')->where('numero', 10)->update(['importe_total' => 50]));
        tenancy()->end();
        $this->como($t)->getJson("{$a}/agencias/reporte?mes=2026-12")->assertOk()->assertJsonPath('data.agencias.0.guias', 1)
            ->assertJsonPath('data.agencias.0.ventas', 50)->assertJsonPath('data.agencias.0.comision', 5)->assertJsonPath('data.total_comision', 5);

        // Indicador: guías por canal y registro en origen por sucursal.
        $ind = collect($this->como($t)->getJson("{$a}/talonarios/indicador?mes=2026-12")->assertOk()->json('data.sucursales'))->keyBy('abreviatura');
        $this->assertSame(1, $ind['PTS']['por_canal']['talonario']);
        $this->assertSame(4, $ind['SCZ']['por_canal']['otros']);
        $this->assertEquals(100, $ind['PTS']['registro_en_origen_pct']);

        $this->como($this->token('ope@tal.test'))->getJson("{$a}/talonarios")->assertForbidden();
    }

    private \Closure $guia;
}
