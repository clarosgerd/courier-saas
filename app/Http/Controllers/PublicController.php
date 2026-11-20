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

    /** Rastreo público por número de guía -- solo lo que un cliente necesita ver, nada interno. */
    public function tracking(string $numero): JsonResponse
    {
        $guia = Guia::with('ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre')
            ->where('numero', (int) $numero)->where('tipo', 'COURRIER')->first();

        if (! $guia) {
            return response()->json(['message' => 'No se encontró ninguna guía con ese número.'], 404);
        }

        return response()->json([
            'data' => [
                'numero' => $guia->numero,
                'digito_verif' => $guia->digito_verif,
                'estado' => $guia->estado,
                'origin_city' => $guia->ciudadOrigen?->nombre,
                'destination_city' => $guia->ciudadDestino?->nombre,
                // Sin telefonos/direcciones completas ni quien causo cada evento
                // (staff interno) -- esto es publico, sin login.
                'recipient_name' => $guia->destinatario['nombre'] ?? null,
                'events' => $guia->eventos()->get(['estado', 'ocurrido_en'])->map(fn ($e) => [
                    'estado' => $e->estado,
                    'ocurrido_en' => $e->ocurrido_en,
                ]),
            ],
        ]);
    }
}
