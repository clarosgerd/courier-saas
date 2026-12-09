<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * StageADMIN en React (`frontend/stageadmin`): en `{empresa}/admin/...` se devuelve el index.html
 * compilado en `public/stageadmin/` (`npm run stageadmin:build`); la app resuelve sus rutas y habla
 * con `/api` del mismo dominio. Sin compilar, avisa cómo hacerlo.
 */
class StageAdminAppController extends Controller
{
    public function __invoke(): Response
    {
        $index = public_path('stageadmin/index.html');
        if (! is_file($index)) {
            return response('StageADMIN no está compilado: ejecutá `npm run stageadmin:build`.', 503)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return response((string) file_get_contents($index))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate');
    }
}
