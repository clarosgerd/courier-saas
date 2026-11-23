<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Servicio;
use Illuminate\View\View;

/**
 * StageWeb (4.6, F3): el mini-sitio público de CADA empresa courier (resuelto por su dominio/
 * subdominio, mismo middleware que `/api/public/*`), no un sitio del SaaS en sí -- esto es lo que
 * completa el ciclo "alta en StageBACK → la empresa ya tiene su sitio público funcionando".
 *
 * Solo contenido real, nada inventado: `Servicio`/`Branch` ya existen en la BD del tenant (no se
 * fabrica "Quiénes somos"/contacto/stats de marketing que no tienen ningún dato real detrás, ni
 * un botón "Acceso clientes" que no lleva a nada -- StageCLI todavía no existe).
 */
class StageWebController extends Controller
{
    public function home(): View
    {
        return view('stageweb.home', [
            'servicios' => Servicio::where('visible_cliente', true)->where('activo', true)->orderBy('nombre')->get(),
            'sucursales' => Branch::orderBy('name')->get(),
        ]);
    }
}
