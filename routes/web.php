<?php

use App\Livewire\StageBack\Auth\Login;
use App\Livewire\StageBack\Catalogos\Index as CatalogosIndex;
use App\Livewire\StageBack\Empresas\CrearWizard as EmpresaCrearWizard;
use App\Livewire\StageBack\Empresas\Index as EmpresasIndex;
use App\Livewire\StageBack\Empresas\Show as EmpresaShow;
use App\Livewire\StageBack\Monitoreo\Index as MonitoreoIndex;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| StageBACK -- frontend del backoffice central (4.6 del documento guía)
|--------------------------------------------------------------------------
|
| Igual que routes/api.php, restringido al dominio central -- sin esto,
| esta ruta "roba" el request de cualquier subdominio de tenant antes de
| que routes/tenant.php lo vea (StageWeb vive ahí, no acá).
|
*/
Route::domain(parse_url(config('app.url'), PHP_URL_HOST))->name('stageback.')->group(function () {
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
        Route::get('/monitoreo', MonitoreoIndex::class)->name('monitoreo.index');
        Route::get('/catalogos', CatalogosIndex::class)->name('catalogos.index');
    });
});
