<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Guia;
use App\Models\Servicio;
use App\Models\Tarifario;
use Illuminate\View\View;

/**
 * Panel mínimo de la empresa -- solo datos reales que ya existen en su BD. Es el punto de entrada
 * después del login; las pantallas de gestión (servicios, tarifas, sucursales) vienen después.
 */
class PanelController extends Controller
{
    public function __invoke(): View
    {
        return view('empresa.panel', [
            'conteos' => [
                ['icon' => 'local_shipping', 'label' => 'Servicios activos', 'valor' => Servicio::where('activo', true)->count()],
                ['icon' => 'request_quote', 'label' => 'Tarifarios vigentes', 'valor' => Tarifario::vigente()->count()],
                ['icon' => 'storefront', 'label' => 'Sucursales', 'valor' => Branch::count()],
                ['icon' => 'inventory_2', 'label' => 'Guías', 'valor' => Guia::count()],
            ],
        ]);
    }
}
