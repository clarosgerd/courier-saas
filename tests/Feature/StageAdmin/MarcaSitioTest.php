<?php

namespace Tests\Feature\StageAdmin;

use App\Models\Tenant;
use App\Support\Web\Marca;
use App\Support\Web\VerificadorDominio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** StageADMIN · ADM-25 identidad de marca (borrador, publicar, restaurar, contraste) y ADM-22 sitio web. */
class MarcaSitioTest extends StageAdminTestCase
{
    public function test_marca_con_versiones_y_contraste(): void
    {
        Storage::fake('public');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $this->empresa('test-marca-sitio');
        $this->usuario('admin@marca.test');
        $t = $this->token('admin@marca.test');
        $m = "{$this->base}/admin/marca";

        $this->como($t)->getJson($m)->assertOk()->assertJsonPath('data.borrador', null)->assertJsonPath('data.historial', [])
            ->assertJsonPath('data.publicada.colores.primario.hex', '#0F4C81');

        // Borrador: un amarillo que no se lee en textos → tono sugerido más oscuro.
        $this->como($t)->patchJson($m, ['color_primario' => 'amarillo'])->assertUnprocessable()->assertJsonValidationErrors('color_primario');
        $b = $this->como($t)->patchJson($m, ['nombre_comercial' => 'BC Plus', 'color_primario' => '#f2c200', 'tipografia' => 'POPPINS', 'estilo_bordes' => 'REDONDEADO',
            'historia' => 'Desde 2010 llevamos envíos a toda Bolivia.'])->assertOk()
            ->assertJsonPath('data.borrador.colores.primario.hex', '#F2C200')->assertJsonPath('data.borrador.colores.primario.legible', false)
            ->assertJsonPath('data.borrador.tipografia', 'POPPINS')->assertJsonPath('data.publicada.nombre_comercial', '')->json('data.borrador');
        $sugerido = $b['colores']['primario']['para_textos'];
        $this->assertNotSame('#F2C200', $sugerido);
        $this->assertGreaterThanOrEqual(4.5, Marca::contraste($sugerido));
        $this->como($t)->getJson("{$m}/contraste?color=%230F4C81")->assertOk()->assertJsonPath('data.legible', true)->assertJsonPath('data.para_textos', '#0F4C81');

        // Logos: el isotipo tiene que ser cuadrado y de 512 px o más (el favicon sale de él).
        $this->como($t)->post("{$m}/archivos/isotipo", ['archivo' => UploadedFile::fake()->image('iso.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('errors.archivo.0', 'El isotipo tiene que ser cuadrado y de al menos 512 × 512 px.');
        $this->como($t)->post("{$m}/archivos/isotipo", ['archivo' => UploadedFile::fake()->image('iso.png', 600, 600)], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.borrador.favicon_url', fn ($u) => str_contains((string) $u, '/storage/branding/isotipo-'));
        $this->como($t)->post("{$m}/archivos/logo_horizontal", ['archivo' => UploadedFile::fake()->image('logo.png', 800, 200)], ['Accept' => 'application/json'])->assertOk();
        $this->como($t)->post("{$m}/archivos/otro", ['archivo' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertNotFound();

        // Publicar: se aplica en todas las aplicaciones (y en lo que ya leían StageWeb y StageBACK).
        $this->como($t)->postJson("{$m}/publicar")->assertOk()->assertJsonPath('data.publicada.nombre_comercial', 'BC Plus')
            ->assertJsonPath('data.borrador', null)->assertJsonCount(1, 'data.historial')->assertJsonPath('data.historial.0.vigente', true);
        $this->como($t)->postJson("{$m}/publicar")->assertUnprocessable()->assertJsonValidationErrors('marca');
        $branding = fn () => Tenant::find('test-marca-sitio')->branding_config;
        $this->assertSame('#F2C200', $branding()['color_primario']);
        $this->assertStringStartsWith('branding/logo_horizontal-', $branding()['logo_path']);

        // Otra versión y "Restaurar marca anterior".
        $this->como($t)->patchJson($m, ['color_primario' => '#0F4C81'])->assertOk();
        $this->como($t)->postJson("{$m}/publicar")->assertOk()->assertJsonPath('data.publicada.colores.primario.hex', '#0F4C81')->assertJsonCount(2, 'data.historial');
        $this->como($t)->postJson("{$m}/restaurar")->assertOk()->assertJsonPath('data.publicada.colores.primario.hex', '#F2C200')
            ->assertJsonCount(3, 'data.historial')->assertJsonPath('data.historial.0.publicada_por', 'Admin');
        $this->assertSame('#F2C200', $branding()['color_primario']);
    }

    public function test_sitio_web_dominio_banners_paginas_y_preguntas(): void
    {
        Storage::fake('public');
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00'));
        $dns = new class extends VerificadorDominio
        {
            public array $registros = [];

            public function txt(string $host): array
            {
                return $this->registros[$host] ?? [];
            }
        };
        $this->app->instance(VerificadorDominio::class, $dns);
        $this->empresa('test-sitio-web');
        $this->usuario('admin@sitio.test');
        $t = $this->token('admin@sitio.test');
        $s = "{$this->base}/admin/sitio";

        $this->como($t)->getJson($s)->assertOk()->assertJsonPath('data.subdominio', 'test-sitio-web.courier-saas.test')
            ->assertJsonPath('data.publicado', false)->assertJsonCount(4, 'data.portada.accesos');
        $this->como($t)->patchJson($s, ['redes' => ['facebook' => 'no es url']])->assertUnprocessable()->assertJsonValidationErrors('redes.facebook');
        $this->como($t)->patchJson($s, ['titulo' => 'BC Plus Courier', 'whatsapp' => '70012345', 'redes' => ['facebook' => 'https://facebook.com/bcplus'],
            'portada' => ['titulo' => 'Tus envíos a toda Bolivia', 'accesos' => ['enviar', 'cotizar'], 'secciones' => ['rastreo', 'servicios', 'banners']], 'publicado' => true])
            ->assertOk()->assertJsonPath('data.redes.facebook', 'https://facebook.com/bcplus')->assertJsonPath('data.portada.accesos', ['enviar', 'cotizar'])
            ->assertJsonPath('data.publicado', true);
        $this->como($t)->post("{$s}/portada", ['imagen' => UploadedFile::fake()->image('fondo.jpg', 1600, 600)], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.portada.imagen_url', fn ($u) => str_contains((string) $u, '/storage/sitio/portada-'));

        // Dominio propio: instrucciones de DNS y verificación por el TXT.
        $this->como($t)->postJson("{$s}/dominio/verificar")->assertUnprocessable()->assertJsonValidationErrors('dominio_propio');
        $inst = $this->como($t)->patchJson($s, ['dominio_propio' => 'www.bcplus.bo'])->assertOk()->assertJsonPath('data.dominio_estado', 'PENDIENTE')
            ->assertJsonPath('data.dominio_instrucciones.1.nombre', '_stagecargo.www.bcplus.bo')->json('data.dominio_instrucciones');
        $this->como($t)->postJson("{$s}/dominio/verificar")->assertUnprocessable();
        $dns->registros['_stagecargo.www.bcplus.bo'] = [$inst[1]['valor']];
        $this->como($t)->postJson("{$s}/dominio/verificar")->assertOk()->assertJsonPath('data.dominio_estado', 'VERIFICADO');
        $this->assertTrue(Tenant::find('test-sitio-web')->domains()->where('domain', 'www.bcplus.bo')->exists());
        $this->assertSame('www.bcplus.bo', Tenant::find('test-sitio-web')->custom_domain);

        // Banners con vigencia y orden.
        $b1 = $this->como($t)->post("{$s}/banners", ['titulo' => 'Envíos navideños', 'imagen' => UploadedFile::fake()->image('b1.jpg'), 'boton_texto' => 'Cotizar',
            'boton_enlace' => '/cotizar'], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.visible', true)->json('data.id');
        $b2 = $this->como($t)->post("{$s}/banners", ['titulo' => 'Enero', 'imagen' => UploadedFile::fake()->image('b2.jpg'), 'vigente_desde' => '2027-01-01'],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.visible', false)->json('data.id');
        $this->como($t)->patchJson("{$s}/banners/{$b1}", ['vigente_hasta' => '2026-11-30', 'vigente_desde' => '2026-11-01'])->assertOk()->assertJsonPath('data.visible', false);
        $this->como($t)->postJson("{$s}/banners/orden", ['ids' => [$b2, $b1]])->assertOk()->assertJsonPath('data', [$b2, $b1]);
        $this->como($t)->deleteJson("{$s}/banners/{$b2}")->assertOk();
        $this->como($t)->getJson("{$s}/banners")->assertJsonCount(1, 'data');

        // Páginas: las 5 de partida, editarlas y publicarlas; nuevas con slug único.
        $paginas = collect($this->como($t)->getJson("{$s}/paginas")->assertOk()->assertJsonCount(5, 'data')->json('data'));
        $nosotros = $paginas->firstWhere('slug', 'nosotros')['id'];
        $this->como($t)->patchJson("{$s}/paginas/{$nosotros}", ['contenido' => '## Quiénes somos', 'publicada' => true])->assertOk()->assertJsonPath('data.publicada', true);
        $this->como($t)->postJson("{$s}/paginas", ['slug' => 'nosotros', 'titulo' => 'Otra', 'contenido' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->como($t)->postJson("{$s}/paginas", ['slug' => 'Mal Slug', 'titulo' => 'Otra', 'contenido' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->como($t)->postJson("{$s}/paginas", ['slug' => 'envios-internacionales', 'titulo' => 'Envíos internacionales', 'contenido' => 'Texto'])->assertCreated()
            ->assertJsonPath('data.tipo', 'OTRA');

        // Preguntas frecuentes por categoría.
        $q1 = $this->como($t)->postJson("{$s}/preguntas", ['categoria' => 'Envíos', 'pregunta' => '¿Cuánto tarda?', 'respuesta' => '24 a 48 h.'])->assertCreated()->json('data.id');
        $q2 = $this->como($t)->postJson("{$s}/preguntas", ['categoria' => 'Envíos', 'pregunta' => '¿Qué no puedo enviar?', 'respuesta' => 'Ver artículos prohibidos.'])->assertCreated()
            ->assertJsonPath('data.orden', 2)->json('data.id');
        $this->como($t)->patchJson("{$s}/preguntas/{$q1}", ['activa' => false])->assertOk()->assertJsonPath('data.activa', false);
        $this->como($t)->postJson("{$s}/preguntas/orden", ['ids' => [$q2, $q1]])->assertOk();
        $this->como($t)->deleteJson("{$s}/preguntas/{$q2}")->assertOk();
        $this->como($t)->getJson("{$s}/preguntas")->assertJsonCount(1, 'data');
    }
}
