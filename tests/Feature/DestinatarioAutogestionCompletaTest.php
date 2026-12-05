<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Calificacion;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Direccion;
use App\Models\EnlaceDestinatario;
use App\Models\Factura;
use App\Models\Guia;
use App\Models\Pago;
use App\Models\Recargo;
use App\Models\SolicitudCambioEntrega;
use App\Support\Cli\CodigoAcceso;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\StageCli\StageCliTestCase;

/**
 * Autogestión del destinatario completa (DST-02 a DST-08): verificación por código de WhatsApp (y CI
 * en asegurados), cambio de dirección con recargo pagado por QR, retiro en sucursal, persona
 * autorizada, fechas disponibles y calificación de la entrega.
 */
class DestinatarioAutogestionCompletaTest extends StageCliTestCase
{
    private const CELULAR = '71230000';

    /** Santa Cruz con 2 zonas: la normal (con la dirección actual) y una extendida al lado (recargo Bs 10). */
    private function preparar(array $guia = []): array
    {
        return $this->tenant->run(function () use ($guia) {
            config(['services.qr.driver' => 'simulado']);
            $vvi = Ciudad::where('codigo', 'VVI')->first();
            $lpb = Ciudad::where('codigo', 'LPB')->first();
            $scz = Branch::create(['name' => 'Santa Cruz Centro', 'city' => 'Santa Cruz', 'address' => 'Av. Cañoto 100', 'ciudad_id' => $vvi->id]);
            $norte = Branch::create(['name' => 'Santa Cruz Norte', 'city' => 'Santa Cruz', 'address' => 'Av. Banzer km 5', 'ciudad_id' => $vvi->id]);
            $lpz = Branch::create(['name' => 'La Paz', 'city' => 'La Paz', 'address' => 'Prado', 'ciudad_id' => $lpb->id]);
            $zona = fn (string $cod, float $x0, bool $ext, int $suc) => DB::table('zona_reparto')->insertGetId([
                'sucursal_id' => $suc, 'codigo' => $cod, 'nombre' => "Zona {$cod}", 'es_extendida' => $ext, 'activa' => true,
                'area' => DB::raw(sprintf("ST_Multi(ST_GeomFromText('POLYGON((%F -17.80, %F -17.80, %F -17.70, %F -17.70, %F -17.80))', 4326))::geography", $x0, $x0 + 0.1, $x0 + 0.1, $x0, $x0)),
            ]);
            $zona('Z1', -63.20, false, $scz->id);
            $zona('Z2', -63.10, true, $scz->id);
            $zona('LP1', -68.20, false, $lpz->id);
            Recargo::create(['codigo' => 'ZEXT', 'nombre' => 'Zona extendida', 'tipo' => 'MONTO', 'valor' => 10, 'condicion' => ['zona_extendida' => true]]);

            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Carla Rojas', 'canal_alta' => 'MOSTRADOR']);
            $dir = Direccion::create(['cliente_id' => $cliente->id, 'ciudad_id' => $vvi->id, 'calle' => 'Calle Junín', 'numero' => '45', 'punto' => [-63.15, -17.75]]);
            $g = Guia::create([
                'cliente_id' => $cliente->id, 'remitente' => ['nombre' => 'Carla Rojas'],
                'destinatario' => ['nombre' => 'Ana Flores', 'documento' => '4567891', 'telefono' => self::CELULAR],
                'sucursal_origen_id' => $scz->id, 'sucursal_destino_id' => $scz->id, 'direccion_entrega_id' => $dir->id,
                'ciudad_origen_id' => $vvi->id, 'ciudad_destino_id' => $vvi->id, 'modalidad_pago' => 'PREPAGO', 'importe_flete' => 30,
                ...$guia,
            ]);
            [, $token] = EnlaceDestinatario::generarPara($g, self::CELULAR);

            return ['guia' => $g->id, 'token' => $token, 'norte' => $norte->id, 'lpz' => $lpz->id];
        });
    }

    private function verificar(string $url, ?string $ci = null): void
    {
        $this->travel(CodigoAcceso::REENVIO_SEG + 1)->seconds();
        $solicitud = $this->postJson("{$url}/verificacion")->assertCreated()->json('data.solicitud');
        $this->postJson("{$url}/verificacion/confirmar", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo(self::CELULAR), 'ci_ultimos' => $ci])
            ->assertOk()->assertJsonPath('data.verificado', true);
    }

    public function test_cambio_de_direccion_verificado_con_recargo_pagado_por_qr(): void
    {
        $this->empresa('test-dst-direccion');
        $p = $this->preparar();
        $url = "{$this->base}/destinatario/{$p['token']}";

        $this->getJson($url)->assertOk()->assertJsonPath('data.remitente', 'Carla Rojas')->assertJsonPath('data.verificado', false)
            ->assertJsonPath('data.puede_pedir_cambios', true)->assertJsonPath('data.permite_autorizado', true)
            ->assertJsonCount(5, 'data.fechas_disponibles');

        $nueva = ['tipo' => 'DIRECCION', 'calle' => 'Av. Beni', 'numero' => '800', 'referencia' => 'Portón verde', 'lat' => -17.75, 'lng' => -63.05];
        // Sin verificar: no se puede cambiar el lugar.
        $this->postJson("{$url}/cambios", $nueva)->assertForbidden()->assertJsonPath('codigo', 'VERIFICACION_REQUERIDA');

        // DST-03: el código llega al celular del enlace; uno incorrecto descuenta intentos.
        $solicitud = $this->postJson("{$url}/verificacion")->assertCreated()->assertJsonPath('data.pide_ci', false)->json('data.solicitud');
        $codigo = $this->ultimoCodigo(self::CELULAR);
        $this->assertNotNull($codigo);
        $this->postJson("{$url}/verificacion")->assertStatus(429)->assertJsonPath('codigo', 'OTP_REENVIO');
        $this->postJson("{$url}/verificacion/confirmar", ['solicitud' => $solicitud, 'codigo' => $codigo === '000000' ? '111111' : '000000'])
            ->assertUnprocessable()->assertJsonPath('codigo', 'OTP_INCORRECTO')->assertJsonPath('intentos_restantes', 2);
        $this->postJson("{$url}/verificacion/confirmar", ['solicitud' => $solicitud, 'codigo' => $codigo])->assertOk();
        $this->getJson($url)->assertJsonPath('data.verificado', true);

        // Fuera de las zonas, o en otra ciudad: no.
        $this->postJson("{$url}/cambios", [...$nueva, 'lng' => -60.0])->assertUnprocessable()->assertJsonPath('codigo', 'FUERA_DE_COBERTURA');
        $this->postJson("{$url}/cambios", [...$nueva, 'lng' => -68.15, 'lat' => -17.75])->assertUnprocessable()->assertJsonPath('codigo', 'OTRA_CIUDAD');

        // Zona extendida: recargo Bs 10 → PENDIENTE_PAGO con QR.
        $r = $this->postJson("{$url}/cambios", $nueva)->assertCreated()
            ->assertJsonPath('data.estado', 'PENDIENTE_PAGO')->assertJsonPath('data.recargo', 10)
            ->assertJsonPath('data.antes.lugar', 'Calle Junín 45')->assertJsonPath('data.ahora.lugar', 'Av. Beni 800')
            ->assertJsonPath('data.pago.estado', 'ESPERANDO')->assertJsonPath('data.pago.monto', 10);
        $cambio = $r->json('data.id');
        $this->getJson($url)->assertJsonPath('data.cambio_pendiente.estado', 'PENDIENTE_PAGO');
        $this->getJson("{$url}/cambios/{$cambio}/pago")->assertOk()->assertJsonPath('data.pago.estado', 'ESPERANDO');

        // Pagado: el cambio se aplica solo, con su pago y su factura a nombre del destinatario.
        config(['services.qr.driver' => 'simulado']);
        $this->postJson("{$url}/cambios/{$cambio}/pago/simular")->assertOk()
            ->assertJsonPath('data.cambio.estado', 'APLICADA')->assertJsonPath('data.pago.estado', 'PAGADO');

        $this->tenant->run(function () use ($p, $cambio) {
            $c = SolicitudCambioEntrega::find($cambio);
            $this->assertTrue($c->verificado_otp);
            $this->assertSame('WEB', $c->canal);
            $g = Guia::find($p['guia']);
            $this->assertSame($c->nueva_direccion_id, $g->direccion_entrega_id);
            $this->assertTrue((bool) DB::table('zona_reparto')->where('id', $g->zona_entrega_id)->value('es_extendida'));
            $pago = Pago::find($c->pago_id);
            $this->assertSame('CAMBIO_ENTREGA', $pago->concepto);
            $this->assertNull($pago->cliente_id);
            $f = Factura::whereHas('guias', fn ($q) => $q->where('guia.id', $g->id))->latest('id')->first();
            $this->assertSame('4567891', $f->nit_ci);
            $this->assertSame('Ana Flores', $f->razon_social);
        });

        // Otro QR para un cambio ya pagado: no.
        $this->postJson("{$url}/cambios/{$cambio}/pago")->assertUnprocessable()->assertJsonPath('codigo', 'SIN_RECARGO');
    }

    public function test_asegurado_pide_ci_no_admite_autorizado_y_el_retiro_queda_para_aprobar(): void
    {
        $this->empresa('test-dst-asegurado');
        $p = $this->preparar(['asegurado' => true, 'valor_declarado' => 900]);
        $url = "{$this->base}/destinatario/{$p['token']}";

        $this->getJson($url)->assertJsonPath('data.permite_autorizado', false)->assertJsonPath('data.verificacion_pide_ci', true);
        $this->getJson("{$url}/sucursales")->assertOk()->assertJsonCount(2, 'data.sucursales')->assertJsonPath('data.dias_para_retirar', 3);

        // CI equivocado: el código se consume y hay que pedir otro.
        $solicitud = $this->postJson("{$url}/verificacion")->assertCreated()->assertJsonPath('data.pide_ci', true)->json('data.solicitud');
        $this->postJson("{$url}/verificacion/confirmar", ['solicitud' => $solicitud, 'codigo' => $this->ultimoCodigo(self::CELULAR), 'ci_ultimos' => '000'])
            ->assertUnprocessable()->assertJsonPath('codigo', 'CI_INCORRECTO');
        $this->getJson($url)->assertJsonPath('data.verificado', false);
        $this->verificar($url, '891');

        // Asegurado: solo recibe el destinatario (lo dice la base).
        $this->postJson("{$url}/cambios", ['tipo' => 'AUTORIZADO', 'nombre' => 'Luis Flores', 'documento' => '555', 'relacion' => 'FAMILIAR'])
            ->assertUnprocessable()->assertJsonPath('codigo', 'REGLA_DE_NEGOCIO');

        // Retiro en otra ciudad: no; en una sucursal de la ciudad: pendiente de aprobación del remitente.
        $this->postJson("{$url}/cambios", ['tipo' => 'RETIRO_SUCURSAL', 'sucursal_id' => $p['lpz']])->assertUnprocessable()->assertJsonPath('codigo', 'OTRA_CIUDAD');
        $this->postJson("{$url}/cambios", ['tipo' => 'RETIRO_SUCURSAL', 'sucursal_id' => $p['norte']])->assertCreated()
            ->assertJsonPath('data.estado', 'PENDIENTE_APROBACION')->assertJsonPath('data.ahora.lugar', 'Retiro en Santa Cruz Norte')
            ->assertJsonPath('data.mensaje', 'Le pedimos autorización al remitente; te avisaremos.')->assertJsonPath('data.pago', null);
        $this->getJson($url)->assertJsonPath('data.cambio_pendiente.estado', 'PENDIENTE_APROBACION');
    }

    public function test_fecha_autorizado_instrucciones_y_calificacion(): void
    {
        $this->empresa('test-dst-fecha-calif');
        $p = $this->preparar();
        $url = "{$this->base}/destinatario/{$p['token']}";
        $fechas = $this->getJson($url)->json('data.fechas_disponibles');
        foreach ($fechas as $f) {
            $this->assertFalse(Carbon::parse($f)->isSunday());
        }

        // Fecha: solo una de las disponibles, con franja.
        $this->postJson("{$url}/cambios", ['tipo' => 'FECHA', 'nueva_fecha' => now()->addDays(30)->toDateString()])
            ->assertUnprocessable()->assertJsonPath('codigo', 'FECHA_NO_DISPONIBLE');
        $this->postJson("{$url}/cambios", ['tipo' => 'FECHA', 'nueva_fecha' => $fechas[1], 'franja' => 'TARDE'])->assertCreated()
            ->assertJsonPath('data.estado', 'APLICADA')->assertJsonPath('data.ahora.franja', 'TARDE');
        $this->getJson($url)->assertJsonPath('data.fecha_elegida.fecha', $fechas[1])->assertJsonPath('data.fecha_elegida.franja', 'TARDE');

        // Instrucciones: hasta 200 caracteres, sin verificación.
        $this->postJson("{$url}/cambios", ['tipo' => 'INSTRUCCION', 'instrucciones' => str_repeat('x', 201)])->assertUnprocessable();
        $this->postJson("{$url}/cambios", ['tipo' => 'INSTRUCCION', 'instrucciones' => 'Dejar con el portero'])->assertCreated();

        // Autorizado: con verificación.
        $this->verificar($url);
        $this->postJson("{$url}/cambios", ['tipo' => 'AUTORIZADO', 'nombre' => 'Luis Flores', 'documento' => '5551234', 'relacion' => 'VECINO', 'celular' => '70011122'])
            ->assertCreated()->assertJsonPath('data.estado', 'APLICADA')->assertJsonPath('data.antes.persona', 'Ana Flores');

        // DST-08: antes de la entrega no; después, una vez, y cuenta para el mensajero que la entregó.
        $this->postJson("{$url}/calificacion", ['estrellas' => 5])->assertUnprocessable()->assertJsonPath('codigo', 'AUN_NO_ENTREGADA');
        $mensajero = $this->usuario('juan@dst.test', 'mensajero');
        // En la ruta de un mensajero: ya no se cambia la fecha, pero sí se dejan instrucciones.
        $tarea = $this->tenant->run(fn () => DB::table('tarea')->insertGetId(['tipo' => 'ENTREGA', 'guia_id' => $p['guia'], 'user_id' => $mensajero,
            'estado' => 'ASIGNADA', 'punto' => DB::raw("ST_GeogFromText('POINT(-63.15 -17.75)')")]));
        tenancy()->end();
        $this->getJson($url)->assertJsonPath('data.puede_pedir_cambios', false)
            ->assertJsonPath('data.motivo_cambios_cerrados', 'Tu entrega ya está en la ruta de un mensajero. Podés dejar instrucciones o hablar con tu mensajero.');
        $this->postJson("{$url}/cambios", ['tipo' => 'FECHA', 'nueva_fecha' => $fechas[0]])->assertUnprocessable()->assertJsonPath('codigo', 'CAMBIOS_CERRADOS');
        $this->postJson("{$url}/cambios", ['tipo' => 'INSTRUCCION', 'instrucciones' => 'Tocar el timbre 3B'])->assertCreated();

        $this->tenant->run(function () use ($p, $mensajero, $tarea) {
            DB::table('tarea')->where('id', $tarea)->update(['estado' => 'COMPLETADA']);
            DB::table('intento_entrega')->insert(['tarea_id' => $tarea, 'guia_id' => $p['guia'], 'atendido_por' => $mensajero, 'resultado' => 'ENTREGADO', 'receptor_nombre' => 'Ana Flores', 'ocurrido_en' => now()]);
            DB::table('guia')->where('id', $p['guia'])->update(['estado' => 'ENT']);
        });
        tenancy()->end();
        $this->getJson($url)->assertJsonPath('data.puede_calificar', true)->assertJsonPath('data.puede_pedir_cambios', false);
        $this->postJson("{$url}/cambios", ['tipo' => 'FECHA', 'nueva_fecha' => $fechas[0]])->assertUnprocessable()->assertJsonPath('codigo', 'CAMBIOS_CERRADOS');
        $this->postJson("{$url}/calificacion", ['estrellas' => 2, 'etiquetas' => ['LLEGO_TARDE', 'NO_AVISARON'], 'comentario' => 'Nadie avisó'])
            ->assertCreated()->assertJsonPath('data.sugerir_reclamo', true);
        $this->postJson("{$url}/calificacion", ['estrellas' => 5])->assertStatus(409)->assertJsonPath('codigo', 'YA_CALIFICADA');
        $this->getJson($url)->assertJsonPath('data.puede_calificar', false)->assertJsonPath('data.calificacion.estrellas', 2);

        $this->tenant->run(function () use ($mensajero) {
            $c = Calificacion::where('origen', 'DESTINATARIO')->first();
            $this->assertSame($mensajero, $c->user_id);
            $this->assertNotNull($c->tarea_id);
            $this->assertSame(['LLEGO_TARDE', 'NO_AVISARON'], $c->etiquetas);
        });
    }
}
