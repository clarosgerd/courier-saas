<?php

namespace App\Http\Controllers\StageAdmin;

use App\Http\Controllers\Controller;
use App\Support\Integraciones\ProbadorIntegraciones;
use App\Support\ParametrosEmpresa;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * StageADMIN · ADM-02 Empresa y parámetros (solo admin).
 *
 * Nombre, logo y color primario viven en el tenant central (`name`, `branding_config`) porque
 * también los usan StageWeb y StageBACK; razón social, NIT y los parámetros de operación y de
 * alta de clientes viven en `parametro` de la BD de la empresa (`ParametrosEmpresa`). La sigla
 * es de solo lectura (se deriva del subdominio, ver `Tenant::siglaOperativa()`).
 */
#[Group('ADM-02 Empresa y parámetros', weight: 2)]
class EmpresaController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->datos()]);
    }

    /** Actualización parcial: solo se toca lo que viene en el cuerpo. */
    public function update(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:150'],
            'color_primario' => ['sometimes', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            ...ParametrosEmpresa::reglas(),
        ], ['color_primario.regex' => 'El color primario tiene que ser hexadecimal, por ejemplo #0F4C81.']);

        $tenant = tenant();
        if (array_key_exists('nombre', $datos)) {
            $tenant->name = $datos['nombre'];
        }
        if (array_key_exists('color_primario', $datos)) {
            $tenant->branding_config = [...($tenant->branding_config ?? []), 'color_primario' => $datos['color_primario'] ? Str::upper($datos['color_primario']) : null];
        }
        $tenant->save();

        ParametrosEmpresa::guardar($datos);

        return response()->json(['data' => $this->datos()]);
    }

    /** Sube o reemplaza el logo. Se guarda en el almacenamiento propio de la empresa. SVG no: puede llevar scripts. */
    public function subirLogo(Request $request): JsonResponse
    {
        $request->validate(['logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000']]);

        $tenant = tenant();
        $anterior = $tenant->branding_config['logo_path'] ?? null;
        $ruta = $request->file('logo')->storeAs('branding', 'logo-'.Str::lower(Str::random(10)).'.'.$request->file('logo')->extension(), 'public');

        $tenant->branding_config = [...($tenant->branding_config ?? []), 'logo_path' => $ruta];
        $tenant->save();

        if ($anterior) {
            Storage::disk('public')->delete($anterior);
        }

        return response()->json(['data' => $this->datos()]);
    }

    /**
     * Pestaña Integraciones: ERPbo, QR, WhatsApp y mapas, con si están configuradas y el resultado de
     * la última prueba (estado OK / ERROR / SIMULADO / NO_CONFIGURADA, detalle, quién y cuándo).
     */
    public function integraciones(ProbadorIntegraciones $probador): JsonResponse
    {
        return response()->json(['data' => $probador->estados()]);
    }

    /** "Probar conexión": prueba la integración ahora y guarda el resultado. */
    public function probarIntegracion(Request $request, ProbadorIntegraciones $probador, string $integracion): JsonResponse
    {
        abort_unless(array_key_exists($integracion, ProbadorIntegraciones::INTEGRACIONES), 404, 'Integración desconocida.');

        return response()->json(['data' => $probador->probar($integracion, $request->user())]);
    }

    public function quitarLogo(): JsonResponse
    {
        $tenant = tenant();
        if ($ruta = $tenant->branding_config['logo_path'] ?? null) {
            Storage::disk('public')->delete($ruta);
            $tenant->branding_config = [...$tenant->branding_config, 'logo_path' => null];
            $tenant->save();
        }

        return response()->json(['data' => $this->datos()]);
    }

    private function datos(): array
    {
        $tenant = tenant();
        $branding = $tenant->branding_config ?? [];
        $plan = $tenant->plan;

        return [
            'id' => $tenant->id,
            'nombre' => $tenant->name,
            'sigla' => $tenant->siglaOperativa(),
            'dominio' => $tenant->dominioPrincipal(),
            'estado' => $tenant->status,
            'plan' => $plan ? ['nombre' => $plan->name, 'guias_incluidas' => $plan->included_shipments] : null,
            // asset() con tenancy inicializada apunta a /tenancy/assets/... del dominio de la empresa.
            'logo_url' => ($branding['logo_path'] ?? null) ? asset($branding['logo_path']) : null,
            'color_primario' => $branding['color_primario'] ?? null,
            ...ParametrosEmpresa::todos(),
            // Solo si están configuradas; las credenciales nunca salen de acá.
            'integraciones' => [
                'facturacion_sin' => filled($tenant->sin_credentials),
                'qr' => filled($tenant->qr_gateway_config),
                // Hoy WhatsApp es de la plataforma (no por empresa): "log" = no envía de verdad.
                'whatsapp' => config('services.whatsapp.driver') !== 'log' && filled(config('services.whatsapp.meta.token')),
            ],
        ];
    }
}
