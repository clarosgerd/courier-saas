<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * Las apps React de la empresa (`frontend/`): en `{empresa}/admin/...` StageADMIN y en
 * `{empresa}/cliente/...` StageCLI. Se devuelve el index.html compilado en `public/{app}/`
 * (`npm run {app}:build`); la app resuelve sus rutas y habla con `/api` del mismo dominio.
 * Sin compilar, avisa cómo hacerlo.
 */
class AppReactController extends Controller
{
    private const NOMBRES = ['stageadmin' => 'StageADMIN', 'stagecli' => 'StageCLI'];

    public function stageadmin(): Response
    {
        return $this->servir('stageadmin');
    }

    public function stagecli(): Response
    {
        return $this->servir('stagecli');
    }

    private function servir(string $app): Response
    {
        $index = public_path("{$app}/index.html");
        if (! is_file($index)) {
            return response(self::NOMBRES[$app]." no está compilado: ejecutá `npm run {$app}:build`.", 503)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return response((string) file_get_contents($index))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate');
    }
}
