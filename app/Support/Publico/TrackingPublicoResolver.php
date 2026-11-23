<?php

namespace App\Support\Publico;

use App\Models\Guia;
use App\Models\Pieza;

/**
 * Extraído de `PublicController::tracking()` (charter 4.7: "consulta por número de guía o pieza")
 * para que el endpoint JSON y la isla Livewire de StageWeb (tracking embebido) llamen exactamente
 * la misma lógica -- cero cambio de comportamiento, `PublicEndpointsTest.php` es la regresión que
 * lo confirma. `null` cuando no se encontró nada, el caller decide qué hacer con eso (404 JSON en
 * el controller, un mensaje en la isla Livewire).
 */
class TrackingPublicoResolver
{
    public function buscar(string $numero): ?array
    {
        $numero = trim($numero);

        if (ctype_digit($numero)) {
            $guia = Guia::with('ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre')
                ->where('numero', (int) $numero)->where('tipo', 'COURRIER')->first();

            if ($guia) {
                return [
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
                ];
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

            return [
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
            ];
        }

        return null;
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
