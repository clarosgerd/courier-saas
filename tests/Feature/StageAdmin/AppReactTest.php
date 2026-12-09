<?php

namespace Tests\Feature\StageAdmin;

/** StageADMIN en React: `{empresa}/admin/...` devuelve la app compilada; el dominio central no. */
class AppReactTest extends StageAdminTestCase
{
    public function test_sirve_la_app_en_el_dominio_de_la_empresa(): void
    {
        $this->empresa('test-sa-react');
        $index = public_path('stageadmin/index.html');
        $creado = false;
        if (! is_file($index)) {
            @mkdir(dirname($index), 0777, true);
            file_put_contents($index, '<!doctype html><div id="root"></div>');
            $creado = true;
        }

        try {
            $web = str_replace('/api', '', $this->base);
            foreach (['/admin', '/admin/clientes/12'] as $ruta) {
                $this->get($web.$ruta)->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
                    ->assertSee('<div id="root"></div>', false);
            }
            // La API sigue siendo la API (no la atrapa la app).
            $this->getJson("{$this->base}/admin/tablero")->assertUnauthorized();
        } finally {
            if ($creado) {
                unlink($index);
            }
        }
    }
}
