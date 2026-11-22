<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pieza;
use App\Support\Guias\ResuelveUbicacionGuia;
use App\Support\Tarifas\TarifaResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * T52 del plan: endpoints publicos (sin login) para que la landing/WebAPP
 * cotice y rastree sin necesitar una cuenta. Fase 2b: retyped a Guia/Pieza;
 * fase 3: motor de tarifas real (TarifaResolver).
 */
class PublicController extends Controller
{
    /**
     * Cotiza con el motor de tarifas real (fase 3) sin crear ningún envío --
     * ni guía ni pieza: se arman en memoria con setRelation() para que
     * TarifaResolver pueda leer ciudad/peso/medidas sin que nada exista en
     * la BD (una Guia sin guardar no tiene id, así que piezas() real no
     * encontraría nada).
     */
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

        $ubicacion = new ResuelveUbicacionGuia;

        $guiaSinGuardar = new Guia([
            'cliente_id' => $data['cliente_id'] ?? null,
            'servicio_id' => $data['servicio_id'] ?? null,
            'ciudad_origen_id' => $ubicacion->ciudadId($data['origin_city'], 'cotizador'),
            'ciudad_destino_id' => $ubicacion->ciudadId($data['destination_city'], 'cotizador'),
        ]);
        $guiaSinGuardar->setRelation('piezas', collect([new Pieza([
            'peso_kg' => $data['weight_kg'] ?? null,
            'largo_cm' => $data['length_cm'] ?? null,
            'ancho_cm' => $data['width_cm'] ?? null,
            'alto_cm' => $data['height_cm'] ?? null,
        ])]));
        if (! empty($data['cliente_id'])) {
            $guiaSinGuardar->setRelation('cliente', Cliente::find($data['cliente_id']));
        }

        $calculo = (new TarifaResolver)->resolve($guiaSinGuardar);
        $precio = $calculo['flete'] > 0 ? $calculo['flete'] + $calculo['recargos'] : null;

        return response()->json([
            'data' => [
                'origin_city' => $data['origin_city'],
                'destination_city' => $data['destination_city'],
                'price' => $precio,
                'tiene_tarifa_configurada' => $precio !== null,
            ],
        ]);
    }

    /**
     * Rastreo público por número de guía o código de pieza -- solo lo que un
     * cliente necesita ver, nada interno (4.7 del documento guía: "consulta
     * por número de guía o pieza").
     */
    public function tracking(string $numero): JsonResponse
    {
        $numero = trim($numero);

        if (ctype_digit($numero)) {
            $guia = Guia::with('ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre')
                ->where('numero', (int) $numero)->where('tipo', 'COURRIER')->first();

            if ($guia) {
                return response()->json([
                    'data' => [
                        'numero' => $guia->numero,
                        'digito_verif' => $guia->digito_verif,
                        'estado' => $guia->estado,
                        'origin_city' => $guia->ciudadOrigen?->nombre,
                        'destination_city' => $guia->ciudadDestino?->nombre,
                        // Sin telefonos/direcciones completas ni quien causo cada evento
                        // (staff interno) -- esto es publico, sin login.
                        'recipient_name' => $this->abreviarNombre($guia->destinatario['nombre'] ?? null),
                        'events' => $guia->eventos()->get(['estado', 'ocurrido_en'])->map(fn ($e) => [
                            'estado' => $e->estado,
                            'ocurrido_en' => $e->ocurrido_en,
                        ]),
                        // Para armar la "tabla por pieza" cuando una guia con varias piezas
                        // tiene estados que difieren entre si (spec de pantallas, TRK-01).
                        'piezas' => $guia->piezas->map(fn ($p) => [
                            'codigo' => $p->codigo,
                            'estado' => $p->estado,
                        ]),
                    ],
                ]);
            }
        }

        // No matcheo como guia (o el string no era puramente numerico) -- se
        // prueba como codigo de pieza. whereHas('guia', tipo COURRIER) evita
        // que una pieza de un AWB se filtre por este endpoint.
        $pieza = Pieza::with('guia.ciudadOrigen:id,nombre', 'guia.ciudadDestino:id,nombre')
            ->whereHas('guia', fn ($q) => $q->where('tipo', 'COURRIER'))
            ->where('codigo', $numero)->first();

        if ($pieza) {
            $guia = $pieza->guia;

            return response()->json([
                'data' => [
                    'numero' => $guia->numero,
                    'digito_verif' => $guia->digito_verif,
                    // Estado/eventos de la PIEZA, no de la guia -- cada pieza puede
                    // estar en un punto distinto del recorrido.
                    'estado' => $pieza->estado,
                    'origin_city' => $guia->ciudadOrigen?->nombre,
                    'destination_city' => $guia->ciudadDestino?->nombre,
                    'recipient_name' => $this->abreviarNombre($guia->destinatario['nombre'] ?? null),
                    'events' => $pieza->eventos()->get(['estado', 'ocurrido_en'])->map(fn ($e) => [
                        'estado' => $e->estado,
                        'ocurrido_en' => $e->ocurrido_en,
                    ]),
                    'pieza_codigo' => $pieza->codigo,
                ],
            ]);
        }

        return response()->json(['message' => 'No se encontró ninguna guía o pieza con ese número.'], 404);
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

    /** "Ana Fernández López" -> "Ana F." -- nunca el nombre completo en un endpoint publico. */
    private function abreviarNombre(?string $nombre): ?string
    {
        if (! $nombre) {
            return $nombre;
        }

        $palabras = array_values(array_filter(explode(' ', trim($nombre))));

        if (count($palabras) < 2) {
            return $nombre;
        }

        return $palabras[0].' '.mb_strtoupper(mb_substr($palabras[1], 0, 1)).'.';
    }
}
