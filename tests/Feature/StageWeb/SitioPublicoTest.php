<?php

namespace Tests\Feature\StageWeb;

use App\Actions\CreateGuiaAction;
use App\Actions\RecordGuiaEventoAction;
use App\Models\Branch;
use App\Models\Ciudad;
use App\Models\Cliente;
use App\Models\Guia;
use App\Models\HorarioAtencion;
use App\Models\IntentoEntrega;
use App\Models\Servicio;
use App\Models\TarifaRango;
use App\Models\Tarifario;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageWEB (API pública) y StageADMIN · ADM-23 mensajes de contacto. */
class SitioPublicoTest extends StageAdminTestCase
{
    public function test_sitio_publico_rastreo_contacto_y_bandeja(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        // Martes 1/12/2026, 10:00 en La Paz.
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-stageweb');
        $this->usuario('admin@web.test');
        $f = $this->tenant->run(function () {
            $c = fn ($cod) => Ciudad::where('codigo', $cod)->value('id');
            $scz = Branch::create(['abreviatura' => 'SCZ', 'name' => 'Oficina Santa Cruz', 'city' => 'Santa Cruz', 'ciudad_id' => $c('VVI'), 'address' => 'Av. Cañoto 100', 'tipo' => 'OFICINA']);
            $cbb = Branch::create(['abreviatura' => 'CBB', 'name' => 'Oficina Cochabamba', 'city' => 'Cochabamba', 'ciudad_id' => $c('CBB'), 'address' => 'Av. Heroínas 5', 'tipo' => 'OFICINA']);
            HorarioAtencion::create(['branch_id' => $scz->id, 'dia_semana' => 2, 'hora_desde' => '08:00', 'hora_hasta' => '18:00']);
            HorarioAtencion::create(['branch_id' => $cbb->id, 'dia_semana' => 2, 'hora_desde' => '14:00', 'hora_hasta' => '19:00']);
            $s = Servicio::create(['codigo' => 'EXP', 'nombre' => 'Express', 'ambito' => 'NACIONAL', 'horas_compromiso' => 24, 'visible_cliente' => true]);
            $t = Tarifario::create(['nombre' => 'Nacional', 'servicio_id' => $s->id, 'metodo' => 'MATRIZ']);
            TarifaRango::create(['tarifario_id' => $t->id, 'ciudad_origen_id' => $c('VVI'), 'ciudad_destino_id' => $c('CBB'), 'importe_base' => 25]);
            DB::table('banner_web')->insert(['titulo' => 'Navidad', 'imagen_url' => 'sitio/b.jpg', 'vigente_desde' => '2026-11-01', 'orden' => 1, 'activo' => true]);
            DB::table('pagina_web')->where('slug', 'nosotros')->update(['publicada' => true, 'contenido' => '## Somos BC Plus']);
            DB::table('pregunta_frecuente')->insert([['categoria' => 'Envíos', 'pregunta' => '¿Cuánto tarda?', 'respuesta' => '24 h.', 'orden' => 1, 'activa' => true],
                ['categoria' => 'Pagos', 'pregunta' => '¿Aceptan QR?', 'respuesta' => 'Sí.', 'orden' => 1, 'activa' => true]]);
            $cliente = Cliente::create(['tipo_persona' => 'NATURAL', 'nombre' => 'Marco Quispe', 'nro_documento' => '6543210', 'celular' => '70000000', 'canal_alta' => 'ADMIN']);
            $g = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id, 'sender_name' => 'Marco', 'sender_phone' => '70000000',
                'sender_address' => 'x', 'recipient_name' => 'Ana Fernández López', 'recipient_phone' => '71111111', 'recipient_address' => 'Calle 1', 'recipient_doc' => '7788990',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'Cochabamba', 'piezas' => [['peso_kg' => 2]]]);
            foreach (['ALO', 'RUT', 'ENT'] as $e) {
                app(RecordGuiaEventoAction::class)->handle($g->fresh(), ['estado' => $e]);
            }
            IntentoEntrega::create(['modo' => 'VENTANILLA', 'sucursal_id' => $cbb->id, 'guia_id' => $g->id, 'resultado' => 'ENTREGADO', 'receptor_nombre' => 'Ana Fernández López', 'receptor_doc' => '7788990', 'ocurrido_en' => now()]);
            $g2 = app(CreateGuiaAction::class)->handle(['canal' => 'MOSTRADOR', 'cliente_id' => $cliente->id, 'branch_id' => $scz->id, 'sender_name' => 'Marco', 'sender_phone' => '70000000',
                'sender_address' => 'x', 'recipient_name' => 'Beto', 'recipient_phone' => '72222222', 'recipient_address' => 'y', 'recipient_doc' => '5555555',
                'origin_city' => 'Santa Cruz', 'destination_city' => 'Cochabamba', 'piezas' => [['peso_kg' => 1]]]);
            $fid = DB::table('factura')->insertGetId(['cliente_id' => $cliente->id, 'sucursal_id' => $scz->id, 'nit_ci' => '6543210', 'razon_social' => 'Marco Quispe', 'tipo' => 'INDIVIDUAL',
                'importe_total' => 25, 'estado' => 'EMITIDA', 'erp_numero' => '000123', 'emitida_en' => now(), 'created_at' => now()]);
            DB::table('factura_guia')->insert(['factura_id' => $fid, 'guia_id' => $g->id, 'importe' => 25]);

            return ['scz' => $scz->id, 'cbb' => $cbb->id, 'vvi' => $c('VVI'), 'cbbc' => $c('CBB'), 'guia' => (string) $g->numero, 'guia2' => (string) Guia::find($g2->id)->numero];
        });
        tenancy()->end();
        $w = "{$this->base}/web";

        // WEB-01 inicio, WEB-03 servicios, WEB-02 cotizador.
        $this->getJson("{$w}/inicio")->assertOk()->assertJsonCount(1, 'data.banners')->assertJsonPath('data.servicios.0.codigo', 'EXP')
            ->assertJsonPath('data.servicios.0.desde', 25)->assertJsonPath('data.servicios.0.plazo', 'Entrega en 24 h')
            ->assertJsonPath('data.cobertura.sucursales', 2)->assertJsonPath('data.cobertura.ciudades', 2)->assertJsonPath('data.menu.0.slug', 'nosotros')
            ->assertJsonPath('data.casillero', false)->assertJsonPath('data.marca.colores.primario.hex', '#0F4C81');
        $this->getJson("{$w}/servicios/exp")->assertOk()->assertJsonPath('data.rutas.0.origen', 'Santa Cruz')->assertJsonPath('data.rutas.0.desde', 25);
        $this->getJson("{$w}/servicios/NADA")->assertNotFound();
        $this->postJson("{$w}/cotizar", ['origen' => ['ciudad_id' => $f['vvi']], 'destino' => ['ciudad_id' => $f['cbbc']], 'piezas' => [['peso_kg' => 2]]])->assertOk()
            ->assertJsonPath('data.0.disponible', true)->assertJsonPath('data.0.total', 25);

        // WEB-04 sucursales con "abierta ahora"; WEB-07 preguntas; WEB-08 páginas.
        $this->getJson("{$w}/sucursales")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("{$w}/sucursales?abiertas=1")->assertJsonCount(1, 'data')->assertJsonPath('data.0.nombre', 'Oficina Santa Cruz')->assertJsonPath('data.0.abierta_hasta', '18:00');
        $this->getJson("{$w}/sucursales?q=cochabamba")->assertJsonCount(1, 'data')->assertJsonPath('data.0.abierta_ahora', false);
        $this->getJson("{$w}/preguntas")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("{$w}/preguntas?q=QR")->assertJsonCount(1, 'data')->assertJsonPath('data.0.categoria', 'Pagos');
        $this->getJson("{$w}/paginas/nosotros")->assertOk()->assertJsonPath('data.contenido', '## Somos BC Plus');
        $this->getJson("{$w}/paginas/terminos")->assertNotFound();
        $this->getJson("{$w}/casillero")->assertNotFound();

        // TRK-01: detalle sin datos personales (receptor abreviado) y varios a la vez.
        $r = $this->getJson("{$w}/rastreo/{$f['guia']}")->assertOk()->assertJsonPath('data.estado.nombre', 'Entregado')->assertJsonPath('data.paso_actual', 5)
            ->assertJsonPath('data.receptor', 'Ana F.')->assertJsonPath('data.destino', 'Cochabamba')->assertJsonCount(1, 'data.linea_de_tiempo');
        $this->assertStringNotContainsString('71111111', $r->getContent());
        $this->assertStringNotContainsString('7788990', $r->getContent());
        $this->assertStringNotContainsString('Calle 1', $r->getContent());
        $this->getJson("{$w}/rastreo?numeros={$f['guia']},{$f['guia2']},999999")->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.encontrado', true)->assertJsonPath('data.2.encontrado', false);
        $this->getJson("{$w}/rastreo/999999")->assertNotFound()->assertJsonPath('codigo', 'NO_ENCONTRADO');

        // WEB-09 factura: por guía o número de factura; sin factura todavía; datos que no coinciden.
        $this->postJson("{$w}/facturas/consulta", ['documento' => '6543210', 'numero' => $f['guia']])->assertOk()->assertJsonPath('data.numero', '000123')->assertJsonPath('data.importe', 25);
        $this->postJson("{$w}/facturas/consulta", ['documento' => '5555555', 'numero' => $f['guia2']])->assertOk()->assertJsonPath('data.estado', 'SIN_FACTURA');
        $this->postJson("{$w}/facturas/consulta", ['documento' => '0000000', 'numero' => $f['guia']])->assertUnprocessable()
            ->assertJsonPath('errors.numero.0', 'No encontramos una factura con esos datos.');

        // WEB-06 contáctenos (con trampa anti-robots) y WEB-05 cuenta corporativa.
        $contacto = ['asunto' => 'RECLAMO', 'nombre' => 'Marco Quispe', 'celular' => '70000000', 'guia_numero' => $f['guia'], 'mensaje' => 'Llegó tarde.', 'acepta_privacidad' => true];
        $this->postJson("{$w}/contacto", $contacto + ['sitio_web' => 'http://spam'])->assertUnprocessable()->assertJsonValidationErrors('sitio_web');
        $this->postJson("{$w}/contacto", ['acepta_privacidad' => false] + $contacto)->assertUnprocessable()->assertJsonValidationErrors('acepta_privacidad');
        $m1 = $this->post("{$w}/contacto", $contacto + ['adjunto' => UploadedFile::fake()->image('foto.jpg')], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.codigo', 'MSG-000001')->assertJsonPath('data.sugerir_reclamo_formal', true)->json('data.codigo');
        $this->postJson("{$w}/empresas", ['razon_social' => 'Tienda Kantuta SRL', 'nit' => '102030405', 'nombre' => 'Lía Rojas', 'email' => 'lia@kantuta.bo',
            'celular' => '76543210', 'ciudad' => 'La Paz', 'envios_mes' => '51-200'])->assertCreated()->assertJsonPath('data.codigo', 'MSG-000002');

        // ADM-23 la bandeja: cliente identificado, guía con su estado, alta corporativa, responder y cerrar.
        $t = $this->token('admin@web.test');
        $a = "{$this->base}/admin/mensajes";
        $lista = $this->como($t)->getJson($a)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.nuevos', 2)->json('data');
        $reclamo = collect($lista)->firstWhere('codigo', $m1)['id'];
        $corp = collect($lista)->firstWhere('asunto', 'CUENTA_CORPORATIVA')['id'];
        $this->como($t)->getJson("{$a}/{$reclamo}")->assertOk()->assertJsonPath('data.cliente.nombre', 'Marco Quispe')
            ->assertJsonPath('data.guia.nombre_publico', 'Entregado')->assertJsonPath('data.tiene_adjunto', true);
        $this->como($t)->get("{$a}/{$reclamo}/adjunto")->assertOk();
        $this->como($t)->getJson("{$a}/{$corp}")->assertJsonPath('data.alta_cliente.nit', '102030405')->assertJsonPath('data.alta_cliente.tipo_persona', 'CORPORATIVO');
        $this->como($t)->postJson("{$a}/{$corp}/responder", ['canal' => 'EMAIL', 'texto' => 'Hola Lía, te llamamos mañana.'])->assertOk()
            ->assertJsonPath('data.estado', 'RESPONDIDO')->assertJsonPath('data.respuestas.0.canal', 'EMAIL')->assertJsonPath('data.responsable', 'Admin');
        $this->como($t)->postJson("{$a}/{$reclamo}/responder", ['canal' => 'EMAIL', 'texto' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('canal');
        $this->como($t)->postJson("{$a}/{$reclamo}/responder", ['canal' => 'WHATSAPP', 'texto' => 'Lo revisamos y te avisamos.'])->assertOk();
        $this->como($t)->postJson("{$a}/{$reclamo}/estado", ['estado' => 'SPAM'])->assertOk();
        $this->como($t)->getJson($a)->assertJsonCount(1, 'data')->assertJsonPath('meta.promedio_respuesta_horas', 0);
        $this->como($t)->getJson("{$a}?estado=SPAM")->assertJsonCount(1, 'data');
    }
}
