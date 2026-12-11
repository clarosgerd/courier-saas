<?php

namespace Tests\Feature\StageAdmin;

use App\Jobs\EnviarFacturaErp;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Factura;
use App\Models\Parametro;
use App\Support\Facturacion\ColaFacturas;
use App\Support\Facturacion\EstadoSin;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\RepresentacionGrafica;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * ERPbo (bloque 5): contingencia.
 *
 * - Talonarios CAFC de la empresa y registro de la factura manual entregada en lugar de una
 *   pendiente; se regulariza con `api_facturar_cafc`. Ese servicio no está publicado en el entorno
 *   de pruebas de ERPbo (404, `facturar_cafc_no_habilitado.json`): la respuesta validada se supone
 *   igual a la de `api_facturar`.
 * - SIN fuera de línea (`api_consulta_estado_servicios` distinto de 730): las facturas esperan en
 *   cola sin gastar intentos y salen todas cuando vuelve. La respuesta "fuera de línea" tampoco se
 *   pudo ver (el SIN estaba en línea): se supone con otro código.
 */
class FacturacionCafcTest extends StageAdminTestCase
{
    private const URL = 'https://erpbo.test';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.erpbo.url' => self::URL, 'services.facturacion.driver' => 'erpbo']);
    }

    private static function fixture(string $nombre): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/erpbo/{$nombre}.json")), true);
    }

    /** Supuesta respuesta de una factura de contingencia regularizada (ver el comentario de la clase). */
    private static function cafcValidada(): array
    {
        $r = self::fixture('facturar');
        $r['facturaElectronicaCompraVenta']['cabecera'] = [...$r['facturaElectronicaCompraVenta']['cabecera'], 'numeroFactura' => '7', 'cafc' => '101BBC9CEC2E', 'cuf' => 'CUF-CAFC-7'];

        return $r;
    }

    private static function fueraDeLinea(): array
    {
        return ['TRANSACCION' => false, 'DESCRIPCION' => '(!) SERVICIOS DE FACTURACION FUERA DE LINEA.', 'CODIGO' => 731];
    }

    private function empresaLista(string $id): int
    {
        $this->empresa($id);
        $this->usuario("admin@{$id}.test");

        return $this->tenant->run(function () {
            tenant()->update(['sin_credentials' => json_encode(['nit' => '403519029', 'usuario' => 'user.demo', 'password' => 'secreta', 'imeimac' => 'AA:BB'])]);
            Parametro::create(['clave' => 'facturacion.actividad', 'valor' => '620100']);
            Parametro::create(['clave' => 'facturacion.codigo_producto_sin', 'valor' => 99100]);
            Parametro::create(['clave' => 'datos.email', 'valor' => 'facturas@empresa.test']);
            $vvi = Ciudad::where('codigo', 'VVI')->first();

            return Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x',
                'sin_codigo_sucursal' => 0, 'sin_punto_venta' => 0])->id;
        });
    }

    private function factura(int $sucursal, array $extra = []): Factura
    {
        $f = Factura::create(['nit_ci' => '4844775', 'razon_social' => 'PRUEBA STAGE CARGO', 'tipo' => 'INDIVIDUAL', 'importe_total' => 35,
            'sucursal_id' => $sucursal, 'tipo_documento' => 'CI', 'medio_pago' => 'EFECTIVO', ...$extra]);
        $f->agregarLinea('FLETE', 35, referencia: 'G-1');

        return $f;
    }

    private static function enviados(string $endpoint)
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), "/{$endpoint}?"))->map(fn ($p) => $p[0]->data())->values();
    }

    public function test_talonarios_cafc_y_factura_manual_de_contingencia(): void
    {
        $sucursal = $this->empresaLista('test-sa-fac-cafc');
        $admin = $this->token('admin@test-sa-fac-cafc.test');
        $c = "{$this->base}/admin/empresa/facturacion-sin/cafc";
        $f = "{$this->base}/facturas";

        // Talonarios: código del SIN (en mayúsculas), rango válido, sin repetir.
        $this->como($admin)->postJson($c, ['codigo' => '101bbc9cec2e', 'numero_desde' => 50, 'numero_hasta' => 1])->assertUnprocessable()->assertJsonValidationErrors('numero_hasta');
        $this->como($admin)->postJson($c, ['codigo' => 'x-1', 'numero_desde' => 1, 'numero_hasta' => 50])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $cafc = $this->como($admin)->postJson($c, ['codigo' => '101bbc9cec2e', 'descripcion' => 'Talonario SCZ', 'sucursal_id' => $sucursal, 'numero_desde' => 1, 'numero_hasta' => 50])
            ->assertCreated()->assertJsonPath('data.codigo', '101BBC9CEC2E')->assertJsonPath('data.siguiente', 1)->assertJsonPath('data.sucursal.abreviatura', 'SCZ')->json('data.id');
        $this->como($admin)->postJson($c, ['codigo' => '101BBC9CEC2E', 'numero_desde' => 1, 'numero_hasta' => 5])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $otraSucursal = $this->tenant->run(fn () => Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'address' => 'x', 'sin_codigo_sucursal' => 1])->id);
        tenancy()->end();
        $deOtra = $this->como($admin)->postJson($c, ['codigo' => 'AAAA1111', 'sucursal_id' => $otraSucursal, 'numero_desde' => 1, 'numero_hasta' => 5])->assertCreated()->json('data.id');

        [$pendiente, $otra, $emitida, $nota] = $this->tenant->run(function () use ($sucursal) {
            $p = $this->factura($sucursal, ['error_tipo' => 'CONEXION', 'ultimo_error' => 'ERPbo no responde']);
            $o = $this->factura($sucursal);
            $e = $this->factura($sucursal, ['estado' => 'EMITIDA', 'erp_cuf' => 'CUF-1', 'erp_numero' => '1']);
            $n = Factura::create(['nit_ci' => '4844775', 'razon_social' => 'X', 'tipo' => 'NOTA_CREDITO', 'factura_origen_id' => $e->id, 'importe_total' => 5, 'sucursal_id' => $sucursal]);

            return [$p->id, $o->id, $e->id, $n->id];
        });
        tenancy()->end();

        $this->como($admin)->getJson("{$f}/cafc")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.codigo', '101BBC9CEC2E');

        Http::fake([
            self::URL.'/token' => Http::response(self::fixture('token')),
            self::URL.'/api_facturar_cafc*' => Http::sequence()->push(self::fixture('facturar_cafc_no_habilitado'), 404)->push(self::cafcValidada()),
        ]);

        // Solo una factura sin emitir y que no sea nota; número del rango, talonario de su sucursal, fecha no futura.
        $manual = ['cafc_id' => $cafc, 'numero' => 1, 'fecha' => '2026-12-11 09:30'];
        $this->como($admin)->postJson("{$f}/{$emitida}/contingencia", $manual)->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->como($admin)->postJson("{$f}/{$nota}/contingencia", $manual)->assertUnprocessable()->assertJsonValidationErrors('factura');
        $this->como($admin)->postJson("{$f}/{$pendiente}/contingencia", [...$manual, 'numero' => 51])->assertUnprocessable()->assertJsonValidationErrors('numero');
        $this->como($admin)->postJson("{$f}/{$pendiente}/contingencia", [...$manual, 'cafc_id' => $deOtra])->assertUnprocessable()->assertJsonValidationErrors('cafc_id');
        $this->como($admin)->postJson("{$f}/{$pendiente}/contingencia", [...$manual, 'fecha' => now()->addDay()->toDateTimeString()])->assertUnprocessable()->assertJsonValidationErrors('fecha');
        $this->assertCount(0, self::enviados('api_facturar_cafc'));

        // Registrada: sale a regularizar. ERPbo sin el servicio (404) → pendiente por configuración, no rechazada.
        $this->como($admin)->postJson("{$f}/{$pendiente}/contingencia", $manual)->assertOk()
            ->assertJsonPath('data.contingencia.cafc', '101BBC9CEC2E')->assertJsonPath('data.contingencia.numero', 1)
            ->assertJsonPath('data.contingencia.fecha', '2026-12-11T13:30:00+00:00');
        $cab = self::enviados('api_facturar_cafc')[0]['factura']['cabecera'];
        $this->assertSame(['101BBC9CEC2E', '2026-12-11 09:30:00.000', 1, 1], [$cab['cafc'], $cab['fechaCafc'], $cab['numeroFacturaCafc'], $cab['codigoDocumentoSector']]);
        $this->assertCount(0, self::enviados('api_facturar'));
        $this->como($admin)->getJson("{$f}/{$pendiente}")->assertOk()->assertJsonPath('data.estado', 'PENDIENTE')->assertJsonPath('data.error_tipo', 'CONFIGURACION')
            ->assertJsonPath('data.ultimo_error', fn ($e) => str_contains($e, 'no tiene habilitada la regularización de facturas de contingencia'));

        // El mismo número no se repite en el talonario.
        $this->como($admin)->postJson("{$f}/{$otra}/contingencia", $manual)->assertUnprocessable()->assertJsonValidationErrors('numero');

        // Reintento con el servicio habilitado: emitida con su número.
        $this->como($admin)->postJson("{$f}/{$pendiente}/reintentar")->assertStatus(202);
        $this->como($admin)->getJson("{$f}/{$pendiente}")->assertOk()->assertJsonPath('data.estado', 'EMITIDA')->assertJsonPath('data.numero', '7')->assertJsonPath('data.cuf', 'CUF-CAFC-7');
        $this->tenant->run(function () use ($pendiente) {
            $pdf = app(RepresentacionGrafica::class)->datos(Factura::find($pendiente));
            $this->assertSame(['cafc' => '101BBC9CEC2E', 'numero' => 1, 'fecha' => '11/12/2026 09:30 AM'], $pdf['contingencia']);
        });
        tenancy()->end();
        $this->como($admin)->deleteJson("{$f}/{$pendiente}/contingencia")->assertUnprocessable();

        // El talonario: usado 1, sigue el 2; no se achica por debajo de lo usado ni se borra (se desactiva).
        $this->como($admin)->getJson($c)->assertOk()->assertJsonPath('data.0.usados', 1)->assertJsonPath('data.0.siguiente', 2);
        $this->como($admin)->patchJson("{$c}/{$cafc}", ['numero_desde' => 2])->assertUnprocessable()->assertJsonValidationErrors('numero_desde');
        $this->como($admin)->patchJson("{$c}/{$cafc}", ['codigo' => 'OTRO1234'])->assertUnprocessable()->assertJsonValidationErrors('codigo');
        $this->como($admin)->deleteJson("{$c}/{$cafc}")->assertUnprocessable();
        $this->como($admin)->patchJson("{$c}/{$cafc}", ['activo' => false, 'numero_hasta' => 100])->assertOk()->assertJsonPath('data.activo', false)->assertJsonPath('data.numero_hasta', 100);
        $this->como($admin)->deleteJson("{$c}/{$deOtra}")->assertNoContent();
        $this->como($admin)->getJson("{$f}/cafc")->assertOk()->assertJsonCount(0, 'data');

        // Desactivado: no se usa para registrar; quitar la contingencia de una no emitida sí se puede.
        $this->como($admin)->postJson("{$f}/{$otra}/contingencia", [...$manual, 'numero' => 2])->assertUnprocessable()->assertJsonValidationErrors('cafc_id');
    }

    public function test_sin_fuera_de_linea_deja_las_facturas_en_cola(): void
    {
        $sucursal = $this->empresaLista('test-sa-fac-sin');
        $admin = $this->token('admin@test-sa-fac-sin.test');

        Http::fake([
            self::URL.'/token' => Http::response(self::fixture('token')),
            self::URL.'/api_consulta_estado_servicios*' => Http::sequence()->push(self::fueraDeLinea(), 403)->push(self::fueraDeLinea(), 403)->push(self::fixture('estado_servicios'))->whenEmpty(Http::response('', 502)),
            self::URL.'/api_facturar?*' => Http::response(self::fixture('facturar')),
        ]);

        $id = $this->tenant->run(function () use ($sucursal) {
            $f = $this->factura($sucursal);

            // El barrido ve el SIN fuera de línea: no manda nada.
            $r = app(ColaFacturas::class)->barrer();
            $this->assertFalse($r['sin_en_linea']);
            $this->assertTrue(app(EstadoSin::class)->fueraDeLinea());

            // Una factura nueva ni se intenta: queda en cola por conexión, sin gastar intentos.
            (new EnviarFacturaErp($f->id))->handle(app(FacturadorElectronico::class));
            $f->refresh();
            $this->assertSame(['PENDIENTE', 'CONEXION', 0], [$f->estado, $f->error_tipo, $f->intentos]);
            $this->assertStringContainsString('FUERA DE LINEA', $f->ultimo_error);
            $this->assertCount(0, self::enviados('api_facturar'));

            return $f->id;
        });
        tenancy()->end();

        $this->como($admin)->getJson("{$this->base}/facturas")->assertOk()->assertJsonPath('meta.sin_fuera_de_linea', true)
            ->assertJsonPath('meta.sin_estado.mensaje', '(!) SERVICIOS DE FACTURACION FUERA DE LINEA.');

        $this->tenant->run(function () use ($id) {
            // Sigue fuera: el barrido no la manda.
            app(ColaFacturas::class)->barrer();
            $this->assertSame('PENDIENTE', Factura::find($id)->estado);
            $desde = app(EstadoSin::class)->ultimo()['desde'];

            // Vuelve: se mandan todas las que esperaban, sin esperar su turno.
            $this->travel(5)->minutes();
            $r = app(ColaFacturas::class)->barrer();
            $this->assertTrue($r['sin_en_linea']);
            $this->assertSame('EMITIDA', Factura::find($id)->estado);
            $this->assertNotSame($desde, app(EstadoSin::class)->ultimo()['desde']);

            // Un dato viejo no frena nada.
            app(EstadoSin::class)->registrar(false, 'fuera', 731);
            $this->travel(EstadoSin::MINUTOS_VIGENCIA + 1)->minutes();
            $this->assertFalse(app(EstadoSin::class)->fueraDeLinea());
        });
        tenancy()->end();
        $this->como($admin)->getJson("{$this->base}/facturas")->assertOk()->assertJsonPath('meta.sin_fuera_de_linea', false)->assertJsonPath('meta.sin_estado', null);

        // ERPbo sin respuesta también cuenta como fuera de línea.
        $this->tenant->run(function () {
            $this->assertFalse(app(ColaFacturas::class)->barrer()['sin_en_linea']);
            $this->assertStringStartsWith('ERPbo no responde', app(EstadoSin::class)->ultimo()['mensaje']);
        });
    }
}
