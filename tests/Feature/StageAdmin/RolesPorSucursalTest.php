<?php

namespace Tests\Feature\StageAdmin;

use App\Actions\CreateGuiaAction;
use App\Models\Arqueo;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Excepcion;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use App\Models\User;

/** ADM-04 roles por sucursal: un rol adicional que vale solo en una sucursal. */
class RolesPorSucursalTest extends StageAdminTestCase
{
    public function test_un_rol_adicional_limitado_a_una_sucursal(): void
    {
        $this->empresa('test-sa-rol-sucursal');
        $this->usuario('admin@sa-rs.test');
        $ope = $this->usuario('ope@sa-rs.test', 'operador');
        $caja = $this->usuario('caja@sa-rs.test', 'cajero');
        [$scz, $lpz, $arqScz, $arqLpz, $excScz, $excLpz] = $this->tenant->run(function () use ($ope) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            User::find($ope)->sucursales()->sync([$scz->id, $lpz->id]);
            $arqueo = fn (Branch $s) => Arqueo::create(['sucursal_id' => $s->id, 'responsable_id' => $ope, 'realizado_por' => $ope, 'importe_esperado' => 10,
                'importe_entregado' => 10, 'estado' => 'DECLARADO', 'declarado_en' => now(), 'realizado_en' => now()])->id;
            $excepcion = fn (?Branch $s) => Excepcion::create(['tipo' => 'DANO', 'severidad' => 'MEDIA', 'sucursal_id' => $s?->id, 'detalle' => 'x', 'detectada_en' => now()])->id;
            $excepcion(null); // sin sucursal: la ven todos los que gestionan excepciones

            return [$scz->id, $lpz->id, $arqueo($scz), $arqueo($lpz), $excepcion($scz), $excepcion($lpz)];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-rs.test');
        $u = "{$this->base}/admin/usuarios";

        // El operador además es cajero, pero solo en La Paz. El admin no se limita a una sucursal.
        $this->como($admin)->patchJson("{$u}/{$ope}", ['roles_adicionales' => [['codigo' => 'admin', 'sucursal_id' => $lpz]]])
            ->assertUnprocessable()->assertJsonValidationErrors('roles_adicionales');
        $this->como($admin)->patchJson("{$u}/{$ope}", ['roles_adicionales' => [['codigo' => 'cajero', 'sucursal_id' => 999]]])
            ->assertUnprocessable()->assertJsonValidationErrors('roles_adicionales.0.sucursal_id');
        $this->como($admin)->patchJson("{$u}/{$ope}", ['roles_adicionales' => [['codigo' => 'cajero', 'sucursal_id' => $lpz]]])->assertOk()
            ->assertJsonPath('data.roles_adicionales', [['codigo' => 'cajero', 'sucursal' => ['id' => $lpz, 'abreviatura' => 'LPZ']]]);
        $tOpe = $this->token('ope@sa-rs.test');
        // /me dice qué permisos valen solo en algunas sucursales (los del operador valen en todas).
        $limitados = $this->como($tOpe)->getJson("{$this->base}/me")->assertOk()->json('permisos_por_sucursal');
        $this->assertSame([$lpz], $limitados['caja.gestionar']);
        $this->assertArrayNotHasKey('guia.ver', $limitados);

        // Caja: en La Paz sí, en Santa Cruz no; la bandeja solo trae La Paz.
        $this->como($tOpe)->getJson("{$this->base}/caja/dia?sucursal_id={$lpz}")->assertOk();
        $this->como($tOpe)->getJson("{$this->base}/caja/dia?sucursal_id={$scz}")->assertForbidden()
            ->assertJsonPath('codigo', 'SIN_PERMISO')->assertJsonPath('permiso', 'caja.gestionar');
        $this->como($tOpe)->getJson("{$this->base}/caja/bandeja")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $arqLpz);
        $this->como($tOpe)->postJson("{$this->base}/caja/arqueos/{$arqScz}/confirmar")->assertForbidden()->assertJsonPath('sucursal_id', $scz);
        $this->como($tOpe)->postJson("{$this->base}/caja/arqueos/{$arqLpz}/confirmar")->assertOk();
        // Lo de su rol principal (operador) sigue valiendo en todas.
        $this->como($tOpe)->getJson("{$this->base}/mostrador/caja?sucursal_id={$scz}")->assertOk();

        // El cajero, además despachador solo en Santa Cruz: excepciones de Santa Cruz y sin sucursal.
        $this->como($admin)->patchJson("{$u}/{$caja}", ['roles_adicionales' => [['codigo' => 'despachador', 'sucursal_id' => $scz]]])->assertOk();
        $tCaja = $this->token('caja@sa-rs.test');
        $this->como($tCaja)->getJson("{$this->base}/excepciones")->assertOk()->assertJsonCount(2, 'data');
        $this->como($tCaja)->getJson("{$this->base}/excepciones/{$excScz}")->assertOk();
        $this->como($tCaja)->getJson("{$this->base}/excepciones/{$excLpz}")->assertForbidden();
        $this->como($tCaja)->postJson("{$this->base}/excepciones/{$excLpz}/resolver", ['resolucion' => 'ENCONTRADA'])->assertForbidden();

        // Mostrador con la sucursal implícita (una sola asignada): el adicional de otra sucursal no alcanza.
        $this->tenant->run(fn () => User::find($caja)->sucursales()->sync([$lpz]));
        tenancy()->end();
        $this->como($admin)->patchJson("{$u}/{$caja}", ['role' => 'despachador', 'roles_adicionales' => [['codigo' => 'operador', 'sucursal_id' => $scz]]])->assertOk();
        $tCaja = $this->token('caja@sa-rs.test');
        $this->como($tCaja)->getJson("{$this->base}/mostrador/caja")->assertForbidden()->assertJsonPath('sucursal_id', $lpz);

        // El mismo rol en dos sucursales; en todas = sin sucursal.
        $this->como($admin)->patchJson("{$u}/{$ope}", ['roles_adicionales' => [['codigo' => 'cajero', 'sucursal_id' => $lpz], ['codigo' => 'cajero', 'sucursal_id' => $scz]]])->assertOk()
            ->assertJsonCount(2, 'data.roles_adicionales');
        $this->como($tOpe)->getJson("{$this->base}/caja/dia?sucursal_id={$scz}")->assertOk();
        $this->assertSame([min($scz, $lpz), max($scz, $lpz)], $this->como($tOpe)->getJson("{$this->base}/me")->json('permisos_por_sucursal')['caja.gestionar']);
        $this->como($admin)->patchJson("{$u}/{$ope}", ['roles_adicionales' => ['cajero']])->assertOk()
            ->assertJsonPath('data.roles_adicionales', [['codigo' => 'cajero', 'sucursal' => null]]);
        // Sin roles limitados: objeto vacío (no lista).
        $this->assertStringContainsString('"permisos_por_sucursal":{}', $this->como($tOpe)->getJson("{$this->base}/me")->getContent());
    }

    public function test_facturacion_por_sucursal(): void
    {
        $this->empresa('test-sa-fact-suc');
        $this->usuario('admin@sa-fs.test');
        $this->usuario('caja@sa-fs.test', 'cajero');
        $ope = $this->usuario('ope@sa-fs.test', 'operador');
        [$scz, $lpz, $fScz, $fLpz, $fEmpresa, $cliente, $servicio, $vvi] = $this->tenant->run(function () use ($ope) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            User::find($ope)->sucursales()->sync([$lpz->id]);
            $factura = fn (?Branch $s, string $tipo) => Factura::create(['sucursal_id' => $s?->id, 'nit_ci' => '0', 'razon_social' => 'S/N', 'tipo' => $tipo,
                'importe_total' => 10, 'estado' => 'EMITIDA', 'periodo' => $tipo === 'AGRUPADA' ? now()->startOfMonth() : null])->id;
            $servicio = Servicio::create(['codigo' => 'STD', 'nombre' => 'Estándar', 'ambito' => 'NACIONAL', 'factor_volumetrico' => 5000, 'max_dias_reprogramar' => 5]);
            $t = Tarifario::create(['nombre' => 'General', 'servicio_id' => $servicio->id, 'metodo' => 'MATRIZ', 'vigente_desde' => now()->toDateString()]);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $lpb->id, 'ciudad_destino_id' => $vvi->id, 'peso_desde' => 0, 'importe_base' => 40, 'importe_kg_adicional' => 0]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Ana', 'celular' => '70000001', 'canal_alta' => 'ADMIN']);

            return [$scz->id, $lpz->id, $factura($scz, 'INDIVIDUAL'), $factura($lpz, 'INDIVIDUAL'), $factura(null, 'AGRUPADA'), $cliente->id, $servicio->id, $vvi->id];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-fs.test');
        $f = "{$this->base}/facturas";

        // El cajero de la empresa ve todas y filtra por sucursal.
        $tCaja = $this->token('caja@sa-fs.test');
        $this->como($tCaja)->getJson($f)->assertOk()->assertJsonCount(3, 'data');
        $this->como($tCaja)->getJson("{$f}?sucursal_id={$scz}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sucursal', ['id' => $scz, 'abreviatura' => 'SCZ']);

        // El operador, cajero solo en La Paz: solo las de La Paz; ni otra sucursal ni las de toda la empresa.
        $this->como($admin)->patchJson("{$this->base}/admin/usuarios/{$ope}", ['roles_adicionales' => [['codigo' => 'cajero', 'sucursal_id' => $lpz]]])->assertOk();
        $tOpe = $this->token('ope@sa-fs.test');
        $this->como($tOpe)->getJson($f)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $fLpz);
        $this->como($tOpe)->getJson("{$f}?sucursal_id={$scz}")->assertForbidden();
        $this->como($tOpe)->getJson("{$f}/{$fLpz}")->assertOk();
        $this->como($tOpe)->getJson("{$f}/{$fScz}")->assertForbidden()->assertJsonPath('sucursal_id', $scz);
        $this->como($tOpe)->getJson("{$f}/{$fEmpresa}")->assertForbidden()->assertJsonPath('sucursal_id', null);
        $this->como($tOpe)->postJson("{$f}/{$fScz}/anular", ['motivo' => 'x'])->assertForbidden();

        // La factura del mostrador queda en la sucursal donde se cobró.
        $this->como($tOpe)->postJson("{$this->base}/mostrador/admisiones", [
            'cliente_id' => $cliente, 'servicio_id' => $servicio, 'ciudad_destino_id' => $vvi, 'modalidad_pago' => 'PREPAGO',
            'destinatario' => ['nombre' => 'Pedro', 'celular' => '76543210', 'direccion' => 'Calle 1'], 'piezas' => [['peso_kg' => 1]],
            'cobro' => ['medio' => 'EFECTIVO', 'recibido' => 40],
        ])->assertCreated();
        $this->como($tOpe)->getJson($f)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.sucursal.abreviatura', 'LPZ');

        // Facturas viejas (sin sucursal): la migración les pone la del cobro del flete; la agrupada sigue de la empresa.
        $this->tenant->run(function () use ($lpz, $fEmpresa) {
            $nueva = Factura::where('tipo', 'INDIVIDUAL')->latest('id')->first();
            $nueva->update(['sucursal_id' => null]);
            (require database_path('migrations/tenant/2026_11_25_190000_add_sucursal_to_factura.php'))->rellenar();
            $this->assertSame($lpz, $nueva->fresh()->sucursal_id);
            $this->assertNull(Factura::find($fEmpresa)->sucursal_id);
        });
        tenancy()->end();
    }

    public function test_cuentas_corrientes_por_sucursal(): void
    {
        $this->empresa('test-sa-cc-suc');
        $this->usuario('admin@sa-cs.test');
        $this->usuario('caja@sa-cs.test', 'cajero');
        $ope = $this->usuario('ope@sa-cs.test', 'operador');
        [$scz, $lpz, $a, $b, $c, $d] = $this->tenant->run(function () use ($ope) {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => Ciudad::where('codigo', 'LPB')->value('id'), 'address' => 'y']);
            User::find($ope)->sucursales()->sync([$lpz->id]);
            $cliente = fn (string $nombre, ?Branch $s) => Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => $nombre, 'canal_alta' => 'ADMIN',
                'modalidad_pago' => 'CREDITO', 'limite_credito' => 1000, 'dias_credito' => 30, 'sucursal_id' => $s?->id])->id;
            // D sin sucursal pero con guías de Santa Cruz: la migración se la completa.
            $d = $cliente('Dora', null);
            Guia::create(['cliente_id' => $d, 'remitente' => ['nombre' => 'D'], 'destinatario' => ['nombre' => 'X'], 'sucursal_origen_id' => $scz->id,
                'sucursal_destino_id' => $scz->id, 'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'modalidad_pago' => 'CREDITO']);

            return [$scz->id, $lpz->id, $cliente('Ana', $scz), $cliente('Beto', $lpz), $cliente('Ceci', null), $d];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-cs.test');
        $cc = "{$this->base}/cuentas-corrientes";

        // El cajero de la empresa ve todas y filtra por la sucursal del cliente.
        $tCaja = $this->token('caja@sa-cs.test');
        $this->como($tCaja)->getJson($cc)->assertOk()->assertJsonCount(4, 'data');
        $this->como($tCaja)->getJson("{$cc}?sucursal_id={$scz}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sucursal', ['id' => $scz, 'abreviatura' => 'SCZ']);
        $this->como($tCaja)->getJson("{$cc}/cortes?periodo=".now()->format('Y-m'))->assertOk();

        // Cajero solo en La Paz: las cuentas de clientes de La Paz; ni otra sucursal, ni de toda la empresa, ni el corte.
        $this->como($admin)->patchJson("{$this->base}/admin/usuarios/{$ope}", ['roles_adicionales' => [['codigo' => 'cajero', 'sucursal_id' => $lpz]]])->assertOk();
        $tOpe = $this->token('ope@sa-cs.test');
        $this->como($tOpe)->getJson($cc)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cliente.id', $b);
        $this->como($tOpe)->getJson("{$cc}/{$b}")->assertOk();
        $this->como($tOpe)->getJson("{$cc}/{$a}")->assertForbidden();
        $this->como($tOpe)->getJson("{$cc}/{$c}")->assertForbidden()->assertJsonPath('sucursal_id', null);
        $this->como($tOpe)->postJson("{$cc}/{$b}/abonos", ['importe' => 100, 'medio' => 'EFECTIVO', 'sucursal_id' => $lpz])->assertCreated();
        $this->como($tOpe)->postJson("{$cc}/{$b}/abonos", ['importe' => 100, 'medio' => 'EFECTIVO', 'sucursal_id' => $scz])->assertForbidden();
        $this->como($tOpe)->getJson("{$cc}/cortes/previsualizar?periodo=".now()->format('Y-m'))->assertForbidden();

        // Pasar a Ana a La Paz (desde Clientes) la suma a sus cuentas; el alta del mostrador queda en su sucursal.
        $this->como($admin)->patchJson("{$this->base}/admin/clientes/{$a}", ['sucursal_id' => $lpz])->assertOk()->assertJsonPath('data.sucursal_id', $lpz);
        $this->como($tOpe)->getJson($cc)->assertOk()->assertJsonCount(2, 'data');
        $nuevo = $this->como($tOpe)->postJson("{$this->base}/mostrador/clientes", [
            'tipo_persona' => 'NATURAL', 'nombre' => 'Eva', 'celular' => '70000009', 'tipo_documento_codigo' => 'CI', 'nro_documento' => '9988776',
        ])->assertCreated()->json('data.id');
        $this->assertSame($lpz, $this->tenant->run(fn () => Cliente::find($nuevo)->sucursal_id));

        // Clientes viejos sin sucursal: la de origen de la mayoría de sus guías.
        $this->tenant->run(function () use ($d, $c, $scz) {
            (require database_path('migrations/tenant/2026_11_25_200000_add_sucursal_to_cliente.php'))->rellenar();
            $this->assertSame($scz, Cliente::find($d)->sucursal_id);
            $this->assertNull(Cliente::find($c)->sucursal_id); // sin guías: sigue de toda la empresa
        });
        tenancy()->end();
    }

    public function test_liquidaciones_cod_por_sucursal(): void
    {
        $this->empresa('test-sa-liq-suc');
        $this->usuario('admin@sa-ls.test');
        $this->usuario('caja@sa-ls.test', 'cajero');
        $ope = $this->usuario('ope@sa-ls.test', 'operador');
        [$scz, $lpz, $tSur, $tNorte, $tEmpresa] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => 'La Paz', 'ciudad_id' => Ciudad::where('codigo', 'LPB')->value('id'), 'address' => 'y']);
            $comercio = function (string $nombre, ?Branch $s) {
                $c = Cliente::create(['tipo_persona' => 'CORPORATIVO', 'nombre' => $nombre, 'razon_social' => $nombre, 'nit' => (string) random_int(1000, 9999), 'canal_alta' => 'ADMIN', 'sucursal_id' => $s?->id]);
                $guia = (new CreateGuiaAction)->handle([
                    'cliente_id' => $c->id, 'sender_name' => $nombre, 'sender_phone' => '7', 'sender_address' => 'x', 'recipient_name' => 'D', 'recipient_phone' => '7',
                    'recipient_address' => 'y', 'origin_city' => 'Santa Cruz', 'destination_city' => 'Santa Cruz', 'payment_type' => 'cod', 'cod_amount' => 100,
                ]);
                $guia->update(['estado' => 'ENT']);
                Pago::create(['cliente_id' => $c->id, 'guia_id' => $guia->id, 'concepto' => 'COD', 'medio' => 'EFECTIVO', 'importe' => 100, 'estado' => 'CONFIRMADO', 'pagado_en' => now()->subDay()]);

                return $c->id;
            };

            return [$scz->id, $lpz->id, $comercio('Tienda Sur', $scz), $comercio('Bazar Norte', $lpz), $comercio('Mayorista', null)];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-ls.test');
        $l = "{$this->base}/liquidaciones-cod";
        $periodo = ['desde' => now()->subDays(7)->toDateString(), 'hasta' => now()->toDateString()];

        // El cajero de la empresa ve lo pendiente de los tres comercios y filtra por sucursal.
        $tCaja = $this->token('caja@sa-ls.test');
        $this->como($tCaja)->getJson("{$l}/pendientes")->assertOk()->assertJsonCount(3, 'data');
        $this->como($tCaja)->getJson("{$l}/pendientes?sucursal_id={$scz}")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sucursal.abreviatura', 'SCZ');

        // Cajero solo en La Paz: pendiente, lote, generar y gestionar solo lo de comercios de La Paz.
        $this->como($admin)->patchJson("{$this->base}/admin/usuarios/{$ope}", ['roles_adicionales' => [['codigo' => 'cajero', 'sucursal_id' => $lpz]]])->assertOk();
        $tOpe = $this->token('ope@sa-ls.test');
        $this->como($tOpe)->getJson("{$l}/pendientes")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cliente.id', $tNorte);
        $this->como($tOpe)->postJson($l, ['cliente_id' => $tSur, ...$periodo])->assertForbidden();
        $this->como($tOpe)->postJson($l, ['cliente_id' => $tEmpresa, ...$periodo])->assertForbidden();
        $this->como($tOpe)->postJson("{$l}/lote", $periodo)->assertCreated()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cliente.id', $tNorte)->assertJsonPath('data.0.sucursal.abreviatura', 'LPZ');
        $this->como($tOpe)->getJson($l)->assertOk()->assertJsonCount(1, 'data');

        // El cajero de la empresa genera las otras; el de La Paz no las puede ver ni aprobar.
        $sur = $this->como($tCaja)->postJson($l, ['cliente_id' => $tSur, ...$periodo])->assertCreated()->json('data.id');
        $this->como($tCaja)->getJson($l)->assertOk()->assertJsonCount(2, 'data');
        $this->como($tCaja)->getJson("{$l}?sucursal_id={$lpz}")->assertOk()->assertJsonCount(1, 'data');
        $this->como($tOpe)->getJson("{$l}/{$sur}")->assertForbidden();
        $this->como($tOpe)->postJson("{$l}/{$sur}/aprobar")->assertForbidden();
        $this->como($tCaja)->postJson("{$l}/{$sur}/aprobar")->assertOk();
    }

    public function test_tablero_y_reportes_por_sucursal(): void
    {
        $this->empresa('test-sa-rep-suc');
        $this->usuario('admin@sa-rp.test');
        $una = $this->usuario('una@sa-rp.test', 'operador');
        $dos = $this->usuario('dos@sa-rp.test', 'operador');
        [$scz, $lpz] = $this->tenant->run(function () {
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Santa Cruz', 'city' => $vvi->nombre, 'ciudad_id' => $vvi->id, 'address' => 'x']);
            $lpz = Branch::create(['abreviatura' => 'LPZ', 'name' => 'La Paz', 'city' => $lpb->nombre, 'ciudad_id' => $lpb->id, 'address' => 'y']);
            // Una guía con origen en cada sucursal, más una local de Santa Cruz (las otras dos van de una a otra).
            foreach ([[$scz, $vvi, $lpb], [$lpz, $lpb, $vvi], [$scz, $vvi, $vvi]] as [$s, $o, $d]) {
                (new CreateGuiaAction)->handle(['branch_id' => $s->id, 'sender_name' => 'A', 'sender_phone' => '7', 'sender_address' => 'x',
                    'recipient_name' => 'B', 'recipient_phone' => '7', 'recipient_address' => 'y', 'origin_city' => $o->nombre, 'destination_city' => $d->nombre]);
            }

            return [$scz->id, $lpz->id];
        });
        tenancy()->end();
        $admin = $this->token('admin@sa-rp.test');
        // Rol propio "gerencia" (tablero y reportes): "una" solo en La Paz, "dos" en las dos sucursales.
        $this->como($admin)->postJson("{$this->base}/admin/roles", ['codigo' => 'gerencia', 'nombre' => 'Gerencia', 'permisos' => ['tablero.ver']])->assertCreated();
        $this->como($admin)->patchJson("{$this->base}/admin/usuarios/{$una}", ['roles_adicionales' => [['codigo' => 'gerencia', 'sucursal_id' => $lpz]]])->assertOk();
        $this->como($admin)->patchJson("{$this->base}/admin/usuarios/{$dos}", ['roles_adicionales' => [['codigo' => 'gerencia', 'sucursal_id' => $lpz], ['codigo' => 'gerencia', 'sucursal_id' => $scz]]])->assertOk();
        $t = "{$this->base}/admin/tablero";
        $r = "{$this->base}/admin/reportes";

        // La empresa entera para el admin; una sola sucursal (la suya, sola) para "una": lo que sale y lo que llega a La Paz.
        $this->como($admin)->getJson($t)->assertOk()->assertJsonPath('data.kpis.envios.valor', 3);
        $tUna = $this->token('una@sa-rp.test');
        $this->como($tUna)->getJson($t)->assertOk()->assertJsonPath('data.kpis.envios.valor', 2);
        $this->como($tUna)->getJson("{$t}?sucursal_id={$scz}")->assertForbidden();
        $this->como($tUna)->getJson("{$r}/envios-periodo")->assertOk()->assertJsonCount(2, 'data.filas');
        $this->como($tUna)->get("{$r}/envios-periodo/exportar?sucursal_id={$scz}")->assertForbidden();

        // Con varias sucursales hay que elegir una.
        $tDos = $this->token('dos@sa-rp.test');
        $this->como($tDos)->getJson($t)->assertUnprocessable()->assertJsonValidationErrors('sucursal_id');
        $this->como($tDos)->getJson("{$t}?sucursal_id={$scz}")->assertOk()->assertJsonPath('data.kpis.envios.valor', 3);
        $this->como($tDos)->getJson("{$r}/envios-periodo")->assertUnprocessable()->assertJsonValidationErrors('sucursal_id');

        // Programados: el de "una" queda en La Paz; no ve ni toca los de toda la empresa.
        $p = "{$r}/programados";
        $global = $this->como($admin)->postJson($p, ['reporte' => 'envios-periodo', 'frecuencia' => 'DIARIA', 'destinatarios' => ['a@x.test']])->assertCreated()->json('data.id');
        $this->como($tUna)->postJson($p, ['reporte' => 'envios-periodo', 'frecuencia' => 'DIARIA', 'destinatarios' => ['g@x.test'], 'filtros' => ['sucursal_id' => $scz]])->assertForbidden();
        $suyo = $this->como($tUna)->postJson($p, ['reporte' => 'envios-periodo', 'frecuencia' => 'DIARIA', 'destinatarios' => ['g@x.test']])->assertCreated()
            ->assertJsonPath('data.filtros.sucursal_id', $lpz)->json('data.id');
        $this->como($tUna)->getJson($p)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $suyo);
        $this->como($tUna)->deleteJson("{$p}/{$global}")->assertForbidden();
        $this->como($admin)->getJson($p)->assertOk()->assertJsonCount(2, 'data');
    }
}
