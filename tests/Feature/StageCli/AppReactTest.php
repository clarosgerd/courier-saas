<?php

namespace Tests\Feature\StageCli;

use Tests\Feature\StageAdmin\StageAdminTestCase;

/** StageCLI en React: `{empresa}/cliente/...` devuelve la app compilada y el sitio público enlaza a ella. */
class AppReactTest extends StageAdminTestCase
{
    public function test_sirve_la_app_en_el_dominio_de_la_empresa(): void
    {
        $this->empresa('test-cli-react');
        $index = public_path('stagecli/index.html');
        $creado = false;
        if (! is_file($index)) {
            @mkdir(dirname($index), 0777, true);
            file_put_contents($index, '<!doctype html><div id="root"></div>');
            $creado = true;
        }

        try {
            $web = str_replace('/api', '', $this->base);
            foreach (['/cliente', '/cliente/ingreso', '/cliente/envios/12'] as $ruta) {
                $this->get($web.$ruta)->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
                    ->assertSee('<div id="root"></div>', false);
            }
            // La API del portal sigue siendo la API (no la atrapa la app).
            $this->getJson("{$this->base}/cli/me")->assertUnauthorized();
        } finally {
            if ($creado) {
                unlink($index);
            }
        }
    }

    public function test_sin_compilar_avisa_como_hacerlo(): void
    {
        $this->empresa('test-cli-react-sin');
        $index = public_path('stagecli/index.html');
        $guardado = is_file($index) ? file_get_contents($index) : null;
        if ($guardado !== null) {
            unlink($index);
        }

        try {
            $this->get(str_replace('/api', '', $this->base).'/cliente')
                ->assertStatus(503)->assertSee('npm run stagecli:build');
        } finally {
            if ($guardado !== null) {
                file_put_contents($index, $guardado);
            }
        }
    }

    public function test_el_sitio_publico_enlaza_al_ingreso_y_al_registro(): void
    {
        $this->empresa('test-cli-react-web');
        $web = str_replace('/api', '', $this->base);

        $this->get($web.'/')->assertOk()
            ->assertSee($web.'/cliente/ingreso', false)
            ->assertSee($web.'/cliente/registro', false);
    }
}
