<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\Facturacion\FacturarCobroAction;
use App\Jobs\EnviarFacturaErp;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Parametro;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Support\Facturacion\CodigosSin;
use App\Support\Facturacion\FacturadorElectronico;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * ERPbo (bloque 2): datos del SIN. La factura guarda comprador, medio de pago y líneas por concepto;
 * la empresa configura actividad, producto SIN y sucursal/punto de venta (con los catálogos de
 * ERPbo), y sin eso la factura no viaja: queda PENDIENTE con lo que falta.
 */
class FacturacionSinTest extends StageAdminTestCase
{
    private function fixture(string $nombre): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/erpbo/{$nombre}.json")), true);
    }

    public function test_detalle_comprador_configuracion_sin_y_faltantes(): void
    {
        config(['services.facturacion.driver' => 'simulado', 'services.erpbo.url' => 'https://erpbo.test']);
        Cache::flush();
        $this->empresa('test-sa-fac-sin');
        $this->usuario('admin@sa-sin.test');
        [$cliente, $servicio, $destino, $scz] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            Parametro::create(['clave' => 'datos.email', 'valor' => 'facturas@empresa.test']);
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'G', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $lpb->id, 'peso_desde' => 0, 'importe_base' => 50, 'importe_kg_adicional' => 0]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Lucía Rojas', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '4455667',
                'complemento_doc' => '1A', 'email' => 'lucia@example.com', 'canal_alta' => 'ADMIN']);

            return [$cliente->id, $servicio->id, $lpb->id, $scz->id];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-sin.test');
        $admitir = fn (array $extra = []) => $this->como($admin)->postJson("{$this->base}/mostrador/admisiones", array_merge([
            'cliente_id' => $cliente, 'servicio_id' => $servicio, 'ciudad_destino_id' => $destino, 'sucursal_id' => $scz,
            'destinatario' => ['nombre' => 'Pedro', 'celular' => '7654321', 'direccion' => 'Calle 1'],
            'pieza' => ['peso_kg' => 1], 'modalidad_pago' => 'PREPAGO', 'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 50],
        ], $extra))->assertCreated();

        // Admisión: el comprador sale del cliente (CI con complemento, correo), con medio y línea de flete.
        $guia = $admitir()->json('data.guia.numero');
        $f = $this->tenant->run(fn () => Factura::latest('id')->first());
        tenancy()->end();
        $this->assertSame(['CI', '1A', 'lucia@example.com', 'EFECTIVO', 1, 0], [$f->tipo_documento, $f->complemento, $f->correo, $f->medio_pago, $f->documento_sector, $f->codigo_excepcion]);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $f->id_transaccion);
        $this->como($admin)->getJson("{$this->base}/facturas/{$f->id}")->assertOk()
            ->assertJsonPath('data.detalle.0.concepto', 'FLETE')
            ->assertJsonPath('data.detalle.0.descripcion', "SERVICIO DE ENVIO GUIA {$guia}")
            ->assertJsonPath('data.detalle.0.subtotal', 50)
            ->assertJsonPath('data.faltantes_sin', []); // simulado: no se controla

        // Otro NIT indicado al cobrar: su tipo es el indicado, no el del cliente.
        $admitir(['factura' => ['nit_ci' => '1020304050', 'razon_social' => 'Rojas SRL', 'tipo_documento' => 'NIT']]);
        $otra = $this->tenant->run(fn () => Factura::latest('id')->first());
        tenancy()->end();
        $this->assertSame(['NIT', null], [$otra->tipo_documento, $otra->complemento]);

        // Varios conceptos en una factura (entrega de un "por cobrar" con almacenaje); notas heredan del origen.
        $this->tenant->run(function () use ($f) {
            $g = Guia::where('numero', '<>', null)->first();
            $fa = app(FacturarCobroAction::class)->facturar($g, 65, null, ['cliente_id' => $g->cliente_id, 'nit_ci' => '4455667', 'razon_social' => 'Lucía Rojas'],
                null, $g->sucursal_origen_id, 'QR', ['FLETE' => 50, 'ALMACENAJE' => 15, 'COD' => 0]);
            $this->assertSame([['FLETE', '50.00'], ['ALMACENAJE', '15.00']], $fa->detalle()->get()->map(fn ($l) => [$l->concepto, $l->subtotal])->all());
            $nota = Factura::create(['cliente_id' => $f->cliente_id, 'nit_ci' => $f->nit_ci, 'razon_social' => $f->razon_social, 'tipo' => 'NOTA_CREDITO',
                'factura_origen_id' => $f->id, 'importe_total' => 10]);
            $this->assertSame([24, 'CI', 'EFECTIVO'], [$nota->documento_sector, $nota->tipo_documento, $nota->medio_pago]);
            // Sin detalle propio, las líneas salen de las guías.
            $this->assertSame('FLETE', $f->lineas()[0]->concepto);
        });
        tenancy()->end();

        // Configuración: faltan actividad, producto y el código de la sucursal.
        $c = "{$this->base}/admin/empresa/facturacion-sin";
        $this->como($admin)->getJson($c)->assertOk()
            ->assertJsonPath('data.erpbo_configurado', false)
            ->assertJsonPath('data.general.unidad_medida', 58)
            ->assertJsonPath('data.faltantes.0', 'Falta la actividad económica por defecto.')
            ->assertJsonPath('data.faltantes.1', 'Falta el producto del SIN por defecto.')
            ->assertJsonPath('data.faltantes.2', fn ($t) => str_starts_with($t, 'Sucursales sin su código de sucursal del SIN:') && str_contains($t, 'Santa Cruz'))
            ->assertJsonCount(5, 'data.conceptos_disponibles');

        // Con ERPbo activo y sin códigos, la factura no viaja: queda PENDIENTE con lo que falta.
        config(['services.facturacion.driver' => 'erpbo']);
        $pendiente = $this->tenant->run(function () use ($f) {
            tenant()->update(['sin_credentials' => json_encode(['nit' => '1', 'usuario' => 'u', 'password' => 'p', 'imeimac' => 'm'])]);
            $p = Factura::create(['nit_ci' => '4455667', 'razon_social' => 'X', 'tipo' => 'INDIVIDUAL', 'importe_total' => 50, 'sucursal_id' => $f->sucursal_id]);
            (new EnviarFacturaErp($p->id))->handle(app(FacturadorElectronico::class));
            $this->assertSame('PENDIENTE', $p->fresh()->estado);
            $this->assertStringStartsWith('No se puede facturar todavía: La sucursal Santa Cruz no tiene su código', $p->fresh()->ultimo_error);

            return $p->id;
        });
        tenancy()->end();

        // Se completa: valores por defecto, almacenaje con otro producto, flete del servicio con otra actividad.
        $this->como($admin)->putJson($c, ['conceptos' => [
            ['concepto' => 'FLETE', 'servicio_id' => $servicio, 'actividad' => '4923'], ['concepto' => 'FLETE', 'servicio_id' => $servicio],
        ]])->assertUnprocessable()->assertJsonValidationErrors('conceptos');
        $this->como($admin)->putJson($c, [
            'general' => ['actividad' => '492300', 'codigo_producto_sin' => 99100],
            'conceptos' => [
                ['concepto' => 'ALMACENAJE', 'codigo_producto_sin' => 67110, 'descripcion' => 'GUARDA {referencia}'],
                ['concepto' => 'FLETE', 'servicio_id' => $servicio, 'actividad' => '530000', 'codigo_producto' => 'STD'],
            ],
            'sucursales' => [['id' => $scz, 'sin_codigo_sucursal' => 1, 'sin_punto_venta' => 2]],
        ])->assertOk()->assertJsonPath('data.faltantes', [])
            ->assertJsonPath('data.sucursales.0.sin_codigo_sucursal', 1)
            ->assertJsonPath('data.conceptos.1.servicio.nombre', 'Estándar');
        $this->tenant->run(function () use ($servicio, $f) {
            $s = app(CodigosSin::class);
            $this->assertSame(['actividad' => '530000', 'codigo_producto_sin' => 99100, 'codigo_producto' => 'STD', 'unidad_medida' => 58,
                'plantilla' => 'SERVICIO DE ENVIO GUIA {referencia}'], $s->linea('FLETE', $servicio));
            $this->assertSame(['actividad' => '492300', 'codigo_producto_sin' => 67110, 'codigo_producto' => 'ALMACENAJE', 'unidad_medida' => 58,
                'plantilla' => 'GUARDA {referencia}'], $s->linea('ALMACENAJE', null));
            $this->assertSame(['sucursal' => 1, 'punto_venta' => 2, 'nombre' => 'Santa Cruz'], $s->puntoDeVenta($f));
            $this->assertSame(['sucursal' => 0, 'punto_venta' => 0, 'nombre' => 'casa matriz'], $s->puntoDeVenta(new Factura));
            $this->assertSame([1, 1], [$s->tipoDocumento($f), $s->metodoPago($f)]);
            $this->assertSame([5, 7, 5], [$s->tipoDocumento(new Factura(['nit_ci' => '1020304050'])), $s->metodoPago(new Factura(['medio_pago' => 'QR'])), $s->metodoPago(new Factura)]);
            $this->assertSame([], $s->faltantes($f));
        });
        tenancy()->end();

        // PATCH de los datos del comprador de una pendiente; la sucursal también expone sus códigos SIN.
        $this->como($admin)->patchJson("{$this->base}/facturas/{$pendiente}", ['tipo_documento' => 'XX'])->assertJsonValidationErrors('tipo_documento');
        $this->como($admin)->patchJson("{$this->base}/facturas/{$pendiente}", ['tipo_documento' => 'CI', 'complemento' => '2B', 'correo' => 'x@example.com'])->assertOk();
        $this->como($admin)->getJson("{$this->base}/facturas/{$pendiente}")->assertJsonPath('data.tipo_documento', 'CI')->assertJsonPath('data.complemento', '2B')
            ->assertJsonPath('data.faltantes_sin', []);
        $this->como($admin)->getJson("{$this->base}/admin/sucursales/{$scz}")->assertJsonPath('data.sin_punto_venta', 2);

        // Catálogos de ERPbo con las credenciales de la empresa; ERPbo caído → 502.
        Http::fake([
            'erpbo.test/token' => Http::response($this->fixture('token')),
            'erpbo.test/api_consulta_actividades_clientes*' => Http::sequence()->push($this->fixture('actividades'))->push('', 503),
        ]);
        $this->como($admin)->getJson("{$c}/catalogos/actividades")->assertOk()
            ->assertJsonFragment(['codigo' => '620100', 'descripcion' => 'ACTIVIDADES DE DISEÑO E IMPLEMENTACIÓN DE SISTEMAS INFORMÁTICOS']);
        $this->como($admin)->getJson("{$c}/catalogos/actividades?fresco=1")->assertStatus(502)->assertJsonPath('code', 'ERPBO_ERROR');
        $this->como($admin)->getJson("{$c}/catalogos/inventado")->assertNotFound();
        $this->tenant->run(fn () => tenant()->update(['sin_credentials' => null]));
        tenancy()->end();
        $this->como($admin)->getJson("{$c}/catalogos/motivos")->assertStatus(409)->assertJsonPath('code', 'ERPBO_NO_CONFIGURADO');
    }
}
