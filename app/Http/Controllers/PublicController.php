<?php

namespace App\Http\Controllers;

use App\Support\Plataforma\VersionApp;
use App\Support\Publico\CotizacionPublicaResolver;
use App\Support\Publico\TrackingPublicoResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * T52 del plan: endpoints publicos (sin login) para que la landing/WebAPP
 * cotice y rastree sin necesitar una cuenta. Fase 2b: retyped a Guia/Pieza;
 * fase 3: motor de tarifas real (TarifaResolver). La lógica real de
 * `quote()`/`tracking()` vive en `App\Support\Publico\*Resolver` -- este
 * controller es solo la capa HTTP, para que las islas Livewire de StageWeb
 * (cotizador/tracking embebido) llamen exactamente la misma lógica sin
 * pasar por un request HTTP interno.
 */
class PublicController extends Controller
{
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'origin_city' => ['required', 'string'],
            'destination_city' => ['required', 'string'],
            'cliente_id' => ['nullable', 'integer', 'exists:cliente,id'],
            'servicio_id' => ['nullable', 'integer', 'exists:servicio,id'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'length_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
        ]);

        return response()->json(['data' => (new CotizacionPublicaResolver)->cotizar($data)]);
    }

    /**
     * Rastreo público por número de guía o código de pieza -- solo lo que un
     * cliente necesita ver, nada interno (4.7 del documento guía: "consulta
     * por número de guía o pieza").
     */
    public function tracking(string $numero): JsonResponse
    {
        $resultado = (new TrackingPublicoResolver)->buscar($numero);

        if (! $resultado) {
            return response()->json(['message' => 'No se encontró ninguna guía o pieza con ese número.'], 404);
        }

        return response()->json(['data' => $resultado]);
    }

    /**
     * Branding/dominio de la empresa actual (resuelta por dominio, sin login)
     * -- para una futura landing (4.6, "mini-sitio", F3). `branding_config`/
     * `custom_domain` ya son columnas reales de `Tenant`, nada sensible (eso
     * vive en `sin_credentials`/`qr_gateway_config`, que nunca se exponen
     * aca). `tenant($clave)` en vez de `tenant()->only()`: mas seguro sobre
     * un modelo con columnas "virtuales" via stancl/virtualcolumn.
     */
    public function branding(): JsonResponse
    {
        return response()->json([
            'data' => [
                'name' => tenant('name'),
                'custom_domain' => tenant('custom_domain'),
                'branding_config' => tenant('branding_config'),
            ],
        ]);
    }

    /**
     * Versión vigente de una app móvil (`nc-messenger`) y de dónde descargar el APK -- la usa la
     * pantalla de actualización y el chequeo al abrir la app. Con `X-App-Version` (o `?version=`)
     * responde además `actualizacion`: AL_DIA, OPCIONAL (solo cambió el parche: sigue con aviso) u
     * OBLIGATORIA (cambió la versión mayor o menor: no puede trabajar hasta actualizar).
     */
    public function versionApp(Request $request, string $app): JsonResponse
    {
        $config = VersionApp::app($app);
        abort_unless($config, 404, 'App desconocida.');

        $instalada = $request->query('version') ?? $request->header('X-App-Version');

        return response()->json(['data' => VersionApp::estado($config, $instalada)]);
    }
}
