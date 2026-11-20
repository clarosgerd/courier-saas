<?php

namespace Tests\Feature;

use App\Models\Arqueo;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\CuentaCorrienteMov;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\LiquidacionCod;
use App\Models\Pago;
use App\Models\User;
use Illuminate\Database\QueryException;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Fase 7 del plan de migración a STAGE-CARGO: cobros y facturación
 * ampliados -- `pago`, `arqueo`, `factura`(+`factura_guia`),
 * `cuenta_corriente_mov`, `liquidacion_cod`(+`liquidacion_cod_guia`).
 * Ninguno reemplaza a `Settlement`/`Invoice` (T05/T22), que siguen activos
 * -- son conceptos distintos (liquidacion_cod liquida al REMITENTE,
 * Settlement cierra caja del MENSAJERO; ver comentario de la migración).
 */
class CobrosFacturacionDomainTest extends TestCase
{
    use CreatesTenants;

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->cleanupTenants();
        parent::tearDown();
    }

    private function crearGuiaCod(): array
    {
        $branch = Branch::create(['name' => 'Central', 'city' => 'Santa Cruz', 'address' => 'x']);
        $ciudad = Ciudad::where('codigo', 'VVI')->first();
        $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'nit' => '123', 'canal_alta' => 'MOSTRADOR']);
        $guia = Guia::create([
            'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'A'], 'destinatario' => ['nombre' => 'B'],
            'sucursal_origen_id' => $branch->id, 'sucursal_destino_id' => $branch->id,
            'ciudad_origen_id' => $ciudad->id, 'ciudad_destino_id' => $ciudad->id, 'modalidad_pago' => 'COD', 'monto_cod' => 95,
        ]);

        return [$branch, $cliente, $guia];
    }

    public function test_registra_un_pago_cod_asociado_a_la_guia(): void
    {
        $tenant = $this->createTenant('test-cobros-pago');
        tenancy()->initialize($tenant);

        [, , $guia] = $this->crearGuiaCod();
        $admin = User::create(['name' => 'A', 'email' => 'a@test-cobros-pago.test', 'password' => bcrypt('x'), 'role' => 'admin']);

        $pago = Pago::create(['guia_id' => $guia->id, 'concepto' => 'COD', 'medio' => 'EFECTIVO', 'importe' => 95, 'cobrado_por' => $admin->id, 'pagado_en' => now()]);

        $this->assertSame('95.00', $pago->importe);
        $this->assertSame($guia->id, $pago->guia->id);

        $this->expectException(QueryException::class);
        Pago::create(['guia_id' => $guia->id, 'concepto' => 'COD', 'medio' => 'EFECTIVO', 'importe' => -10]);
    }

    public function test_arqueo_calcula_la_diferencia_sola(): void
    {
        $tenant = $this->createTenant('test-cobros-arqueo');
        tenancy()->initialize($tenant);

        [$branch] = $this->crearGuiaCod();
        $admin = User::create(['name' => 'A', 'email' => 'a@test-cobros-arqueo.test', 'password' => bcrypt('x'), 'role' => 'admin']);

        $arqueo = Arqueo::create(['sucursal_id' => $branch->id, 'responsable_id' => $admin->id, 'importe_esperado' => 95, 'importe_entregado' => 90]);

        $this->assertSame('-5.00', $arqueo->refresh()->diferencia);
    }

    public function test_factura_agrupa_guias_y_cuenta_corriente_registra_el_cargo(): void
    {
        $tenant = $this->createTenant('test-cobros-factura');
        tenancy()->initialize($tenant);

        [, $cliente, $guia] = $this->crearGuiaCod();

        $factura = Factura::create(['cliente_id' => $cliente->id, 'nit_ci' => '123', 'razon_social' => 'Ana', 'tipo' => 'INDIVIDUAL', 'importe_total' => 95]);
        $factura->guias()->attach($guia->id, ['importe' => 95]);

        $mov = CuentaCorrienteMov::create(['cliente_id' => $cliente->id, 'tipo' => 'CARGO', 'guia_id' => $guia->id, 'factura_id' => $factura->id, 'importe' => 95]);

        $this->assertSame(1, $factura->guias()->count());
        $this->assertSame($factura->id, $mov->factura->id);
    }

    public function test_liquidacion_cod_calcula_el_neto_sola_y_no_deja_liquidar_la_misma_guia_dos_veces(): void
    {
        $tenant = $this->createTenant('test-cobros-liquidacion');
        tenancy()->initialize($tenant);

        [, $cliente, $guia] = $this->crearGuiaCod();

        $liquidacion = LiquidacionCod::create(['cliente_id' => $cliente->id, 'desde' => now()->subDay(), 'hasta' => now(), 'total_cobrado' => 95, 'comision' => 5]);
        $liquidacion->guias()->attach($guia->id);

        $this->assertSame('90.00', $liquidacion->refresh()->neto);

        $otraLiquidacion = LiquidacionCod::create(['cliente_id' => $cliente->id, 'desde' => now(), 'hasta' => now(), 'total_cobrado' => 10]);
        $this->expectException(QueryException::class);
        $otraLiquidacion->guias()->attach($guia->id);
    }
}
