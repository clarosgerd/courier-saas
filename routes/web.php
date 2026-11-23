<?php

use App\Livewire\Producto\Registro;
use App\Livewire\StageBack\Auth\Login;
use App\Livewire\StageBack\Catalogos\Index as CatalogosIndex;
use App\Livewire\StageBack\Empresas\CrearWizard as EmpresaCrearWizard;
use App\Livewire\StageBack\Empresas\Index as EmpresasIndex;
use App\Livewire\StageBack\Empresas\Show as EmpresaShow;
use App\Livewire\StageBack\Monitoreo\Index as MonitoreoIndex;
use App\Livewire\StageBack\Planes\Index as PlanesIndex;
use App\Livewire\StageBack\Solicitudes\Index as SolicitudesIndex;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mapa de dominios (mismo esquema que rentsalon-pro)
|--------------------------------------------------------------------------
|
|   courier-saas.test              -> landing del producto + registro de empresas (este archivo)
|   admin.courier-saas.test        -> StageBACK, backoffice del super admin (este archivo)
|   {empresa}.courier-saas.test    -> StageWeb de cada empresa (routes/tenant.php)
|
| Todo lo de acá va con Route::domain() explícito -- sin eso, estas rutas
| "roban" el request de cualquier subdominio de tenant antes de que
| routes/tenant.php lo vea. La API central (routes/api.php) sigue en el
| dominio pelado, sin cambios.
|
*/
$dominioCentral = parse_url(config('app.url'), PHP_URL_HOST);

Route::domain($dominioCentral)->name('producto.')->group(function () {
    Route::view('/', 'producto.landing')->name('landing');
    Route::get('/registro', Registro::class)->name('registro');
});

Route::domain('admin.'.$dominioCentral)->name('stageback.')->group(function () {
    Route::get('/login', Login::class)->middleware('guest:super_admin_web')->name('login');
    Route::post('/logout', function () {
        Auth::guard('super_admin_web')->logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('stageback.login');
    })->middleware('auth:super_admin_web')->name('logout');

    Route::middleware('auth:super_admin_web')->group(function () {
        Route::redirect('/', '/empresas');
        Route::get('/empresas', EmpresasIndex::class)->name('empresas.index');
        Route::get('/empresas/nueva', EmpresaCrearWizard::class)->name('empresas.crear');
        Route::get('/empresas/{tenant}', EmpresaShow::class)->name('empresas.show');
        Route::get('/solicitudes', SolicitudesIndex::class)->name('solicitudes.index');
        Route::get('/planes', PlanesIndex::class)->name('planes.index');
        Route::get('/monitoreo', MonitoreoIndex::class)->name('monitoreo.index');
        Route::get('/catalogos', CatalogosIndex::class)->name('catalogos.index');
    });
});
