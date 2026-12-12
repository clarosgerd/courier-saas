<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\SendWhatsAppPlantilla;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/** StageADMIN · ADM-24 Cupones: emisión, uso en el mostrador y en ventanilla, anulación e indicadores. */
class CuponesTest extends StageAdminTestCase
{
    public function test_cupones_emision_uso_en_mostrador_y_anulacion(): void
    {
        $this->aMediodiaEnBolivia();
        Bus::fake([SendWhatsAppPlantilla::class]);
        $this->empresa('test-sa-cupones');
        $this->usuario('admin@cup.test');
        $ope = $this->usuario('ope@cup.test', 'operador');
        $caja = $this->usuario('caja@cup.test', 'cajero');
        [$lpz, $servicio, $kantuta, $otro, $lpb] = $this->tenant->run(function () use ($ope, $caja) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'Av. Cañoto 1']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'Av. Arce 2']);
            User::find($ope)->sucursales()->sync([$scz->id]);
            User::find($caja)->sucursales()->sync([$lpz->id]);
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 50, 'importe_kg_adicional' => 0]);
            $kantuta = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => 'Tienda Kantuta', 'razon_social' => 'Tienda Kantuta SRL', 'nit' => '102030405', 'canal_alta' => 'ADMIN']);
            $otro = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Carla Rojas', 'nro_documento' => '5566778', 'canal_alta' => 'ADMIN']);

            return [$lpz->id, $servicio->id, $kantuta->id, $otro->id, $lpb->id];
        });
        tenancy()->end();
        $t = $this->token('admin@cup.test');
        $a = "{$this->base}/admin/cupones";
        $hoy = now()->toDateString();

        // Nuevo cupón: saldo Bs 80 vendido a Kantuta; descuento 10 % de bienvenida (una vez por cliente); código repetido o mal escrito.
        $saldo = $this->como($t)->postJson($a, ['tipo' => 'SALDO', 'valor' => 80, 'cliente_id' => $kantuta, 'vigente_desde' => $hoy, 'precio_venta' => 80, 'codigo' => 'prepago-80'])
            ->assertCreated()->assertJsonPath('data.codigo', 'PREPAGO-80')->assertJsonPath('data.modo_facturacion', 'VENTA')->assertJsonPath('data.valor_texto', 'Bs 80,00')
            ->assertJsonPath('data.saldo', 80)->assertJsonPath('data.cliente.nombre', 'Tienda Kantuta')->json('data.id');
        $bienvenida = $this->como($t)->postJson($a, ['tipo' => 'DESCUENTO', 'porcentaje' => 10, 'usos_max_por_cliente' => 1, 'vigente_desde' => $hoy, 'codigo' => 'BIENVENIDA10'])
            ->assertCreated()->assertJsonPath('data.modo_facturacion', 'DESCUENTO')->assertJsonPath('data.valor_texto', '10 %')->json('data.id');
        $this->como($t)->postJson($a, ['tipo' => 'SALDO', 'valor' => 10, 'vigente_desde' => $hoy, 'codigo' => 'BIENVENIDA10'])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($t)->postJson($a, ['tipo' => 'DESCUENTO', 'valor' => 5, 'porcentaje' => 10, 'vigente_desde' => $hoy])->assertUnprocessable()->assertJsonValidationErrors('valor');
        $this->como($t)->postJson($a, ['tipo' => 'ENVIO', 'vigente_desde' => $hoy])->assertUnprocessable()->assertJsonValidationErrors('envios_incluidos');
        $auto = $this->como($t)->postJson($a, ['tipo' => 'SALDO', 'valor' => 20, 'vigente_desde' => $hoy, 'modo_facturacion' => 'USO'])->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', $auto['codigo']);

        // Emitir lote: 3 cupones de 1 envío, Excel y vales.
        $lote = $this->como($t)->postJson("{$a}/lotes", ['tipo' => 'ENVIO', 'envios_incluidos' => 1, 'vigente_desde' => $hoy, 'cantidad' => 3, 'prefijo' => 'NAV26-', 'descripcion' => 'Navidad'])
            ->assertCreated()->assertJsonPath('data.lote', 'NAV26')->assertJsonPath('data.codigos', ['NAV26-0001', 'NAV26-0002', 'NAV26-0003'])->json('data');
        $this->como($t)->postJson("{$a}/lotes", ['tipo' => 'ENVIO', 'envios_incluidos' => 1, 'vigente_desde' => $hoy, 'cantidad' => 2, 'prefijo' => 'NAV26-'])
            ->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($t)->get("{$a}/lotes/NAV26/excel")->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->como($t)->get("{$a}/lotes/NAV26/vales")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->como($t)->getJson("{$a}?lote=NAV26")->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.valor_texto', '1 envío');
        $this->assertStringEndsWith('/api/admin/cupones/lotes/NAV26/vales', $lote['enlaces']['vales']);

        // Factura de la venta del cupón prepagado (una sola vez).
        $this->como($t)->postJson("{$a}/{$saldo}/factura-venta")->assertOk()->assertJsonPath('data.factura_id', fn ($f) => $f > 0);
        $this->como($t)->postJson("{$a}/{$saldo}/factura-venta")->assertUnprocessable();
        $this->como($t)->postJson("{$a}/{$bienvenida}/factura-venta")->assertUnprocessable();

        // Mostrador: Kantuta paga Bs 50 con su cupón (sin otro medio); la venta ya se facturó → no hay factura del envío.
        $tOpe = $this->token('ope@cup.test');
        $m = "{$this->base}/mostrador";
        $envio = fn (int $cliente, array $extra = []) => array_replace_recursive(['cliente_id' => $cliente, 'servicio_id' => $servicio,
            'destinatario' => ['nombre' => 'Pedro Mamani', 'celular' => '76543210', 'documento' => '998877', 'direccion' => 'Calle 1'],
            'ciudad_destino_id' => $lpb, 'pieza' => ['peso_kg' => 2], 'modalidad_pago' => 'PREPAGO'], $extra);
        $g1 = $this->como($tOpe)->postJson("{$m}/admisiones", $envio($kantuta, ['cobro' => ['cupon' => 'prepago-80']]))->assertCreated()
            ->assertJsonPath('data.cupon.importe', 50)->assertJsonPath('data.cobro', null)->assertJsonPath('data.factura', null)->json('data.guia.id');
        // Segundo envío: el cupón cubre los Bs 30 que le quedan; los Bs 20, en efectivo (y solo eso se factura).
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($kantuta, ['cobro' => ['cupon' => 'PREPAGO-80']]))->assertUnprocessable()->assertJsonValidationErrors('cobro.medio');
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($kantuta, ['cobro' => ['cupon' => 'PREPAGO-80', 'medio' => 'EFECTIVO', 'recibido' => 25]]))->assertCreated()
            ->assertJsonPath('data.cupon.importe', 30)->assertJsonPath('data.cobro.importe', 20)->assertJsonPath('data.cobro.cambio', 5)
            ->assertJsonPath('data.factura.importe', 20);
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($kantuta, ['cobro' => ['cupon' => 'PREPAGO-80', 'medio' => 'QR']]))
            ->assertUnprocessable()->assertJsonPath('errors.cupon.0', 'El cupón PREPAGO-80 está agotado.');
        // De otro cliente, por cobrar, inexistente.
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($otro, ['cobro' => ['cupon' => $auto['codigo'], 'medio' => 'QR']]))->assertCreated();
        $this->como($t)->postJson($a, ['tipo' => 'SALDO', 'valor' => 50, 'cliente_id' => $kantuta, 'vigente_desde' => $hoy, 'codigo' => 'SOLO-KANTUTA'])->assertCreated();
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($otro, ['cobro' => ['cupon' => 'SOLO-KANTUTA', 'medio' => 'QR']]))
            ->assertUnprocessable()->assertJsonPath('errors.cupon.0', 'El cupón SOLO-KANTUTA es de otro cliente.');
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($otro, ['modalidad_pago' => 'COLLECT', 'cobro' => ['cupon' => 'NAV26-0001']]))->assertUnprocessable()->assertJsonValidationErrors('cobro.cupon');
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($otro, ['cobro' => ['cupon' => 'NOEXISTE', 'medio' => 'QR']]))->assertUnprocessable()->assertJsonPath('errors.cupon.0', 'El cupón NOEXISTE no existe.');
        // Descuento 10 %: Bs 5 y Bs 45 por QR; la factura rebaja el descuento; una vez por cliente.
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($otro, ['cobro' => ['cupon' => 'BIENVENIDA10', 'medio' => 'QR', 'referencia' => 'QR-77']]))->assertCreated()
            ->assertJsonPath('data.cupon.importe', 5)->assertJsonPath('data.cobro.importe', 45)->assertJsonPath('data.factura.importe', 45);
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($otro, ['cobro' => ['cupon' => 'BIENVENIDA10', 'medio' => 'QR']]))
            ->assertUnprocessable()->assertJsonPath('errors.cupon.0', 'Ya usaste el cupón BIENVENIDA10 el máximo de veces permitido.');
        // La caja no cuenta lo pagado con cupón: Bs 20 en efectivo y Bs 30 + 45 por QR (el de USO cubrió 20 de 50).
        $this->como($tOpe)->getJson("{$m}/caja")->assertOk()->assertJsonPath('data.efectivo', 20)->assertJsonPath('data.qr', 75);
        // El cupón de USO factura su parte al usarse.
        $this->assertSame([20.0, 30.0], $this->tenant->run(fn () => Factura::whereHas('guias', fn ($q) => $q->whereIn('guia_id', Pago::where('cupon_id', DB::table('cupon')->where('codigo', $auto['codigo'])->value('id'))->pluck('guia_id')))
            ->orderBy('importe_total')->pluck('importe_total')->map(fn ($v) => (float) $v)->all()));
        tenancy()->end();

        // Ventanilla: un "por cobrar" pagado con un cupón de 1 envío (sin otro medio).
        $collect = $this->como($tOpe)->postJson("{$m}/admisiones", $envio($otro, ['modalidad_pago' => 'COLLECT', 'retira_en_sucursal_id' => $lpz, 'destinatario' => ['direccion' => null]]))
            ->assertCreated()->json('data.guia');
        $this->tenant->run(function () use ($collect) {
            $g = Guia::with('piezas')->find($collect['id']);
            $g->eventos()->create(['pieza_id' => $g->piezas->first()->id, 'estado' => 'ALD', 'ocurrido_en' => now()]);
            $g->update(['estado' => 'ALD']);
        });
        tenancy()->end();
        $tCaja = $this->token('caja@cup.test');
        $this->como($tCaja)->postJson("{$m}/retiros/{$collect['id']}/entregar", ['receptor_nombre' => 'Pedro Mamani', 'receptor_doc' => '998877',
            'piezas' => $collect['piezas'], 'cobro' => ['cupon' => 'NAV26-0001']])->assertOk()
            ->assertJsonPath('data.cobros.0.medio', 'CUPON')->assertJsonPath('data.cobros.0.importe', 50)->assertJsonCount(1, 'data.cobros')->assertJsonPath('data.estado', 'ENT');

        // Detalle con usos; anular un uso devuelve el saldo y reactiva el cupón; no se anula el de una guía entregada.
        $detalle = $this->como($t)->getJson("{$a}/{$saldo}")->assertOk()->assertJsonPath('data.estado', 'AGOTADO')->assertJsonPath('data.saldo', 0)
            ->assertJsonCount(2, 'data.usos_detalle')->assertJsonPath('data.uso_por_dia.0.monto', 80)->json('data');
        $usoG1 = collect($detalle['usos_detalle'])->firstWhere('guia.id', $g1)['id'];
        $this->como($t)->postJson("{$a}/usos/{$usoG1}/anular", ['motivo' => 'Se cobró mal'])->assertOk()
            ->assertJsonPath('data.estado', 'ACTIVO')->assertJsonPath('data.saldo', 50)->assertJsonPath('data.usos_detalle.1.anulado', true);
        $this->assertSame('ANULADO', $this->tenant->run(fn () => Pago::where('guia_id', $g1)->where('medio', 'CUPON')->value('estado')));
        tenancy()->end();
        $nav = $this->como($t)->getJson("{$a}?lote=NAV26")->json('data');
        $usoNav = $this->como($t)->getJson("{$a}/".collect($nav)->firstWhere('codigo', 'NAV26-0001')['id'])->json('data.usos_detalle.0.id');
        $this->como($t)->postJson("{$a}/usos/{$usoNav}/anular", ['motivo' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('uso');

        // Anular el cupón; ya no se usa.
        $this->como($t)->postJson("{$a}/{$saldo}/anular", ['motivo' => 'Pedido del cliente'])->assertOk()->assertJsonPath('data.estado', 'ANULADO');
        $this->como($tOpe)->postJson("{$m}/admisiones", $envio($kantuta, ['cobro' => ['cupon' => 'PREPAGO-80', 'medio' => 'QR']]))
            ->assertUnprocessable()->assertJsonPath('errors.cupon.0', 'El cupón PREPAGO-80 está anulado.');

        // Lista con filtros e indicadores (saldo: AUTO 20 usado entero; SOLO-KANTUTA 50 sin usar; PREPAGO-80 anulado no cuenta).
        $this->como($t)->getJson("{$a}?tipo=SALDO&estado=ACTIVO")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.codigo', 'SOLO-KANTUTA')
            ->assertJsonPath('meta.monto_emitido', 70)->assertJsonPath('meta.saldo_pendiente', 50)->assertJsonPath('meta.monto_usado', 105);
        $this->como($t)->getJson("{$a}?estado=AGOTADO")->assertOk()->assertJsonCount(2, 'data');

        // Permiso: el operador no administra cupones.
        $this->como($tOpe)->getJson($a)->assertForbidden();
    }
}
