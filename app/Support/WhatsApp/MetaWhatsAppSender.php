<?php

namespace App\Support\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta Cloud API real -- `POST /{api_version}/{phone_number_id}/messages`
 * (Graph API). El token/phone_number_id vienen de una cuenta de WhatsApp
 * Business verificada + Meta for Developers (`config('services.whatsapp.meta')`).
 */
class MetaWhatsAppSender implements WhatsAppSender
{
    public function __construct(
        private string $token,
        private string $phoneNumberId,
        private string $apiVersion = 'v21.0',
        private string $baseUrl = 'https://graph.facebook.com',
    ) {}

    public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): void
    {
        $respuesta = Http::withToken($this->token)
            ->post("{$this->baseUrl}/{$this->apiVersion}/{$this->phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $this->normalizarCelular($celular),
                'type' => 'template',
                'template' => [
                    'name' => $plantilla,
                    'language' => ['code' => 'es'],
                    ...($parametros ? ['components' => [[
                        'type' => 'body',
                        'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $parametros),
                    ]]] : []),
                ],
            ]);

        if ($respuesta->failed()) {
            Log::error('WhatsApp (Meta Cloud API): fallo el envio', [
                'celular' => $celular, 'plantilla' => $plantilla, 'status' => $respuesta->status(), 'body' => $respuesta->json(),
            ]);
        }
    }

    /**
     * Meta exige el número completo en formato E.164 sin el "+" (ej.
     * "59170000000"). Los celulares de este proyecto se guardan como el
     * mensajero los tipea (8 dígitos, sin código de país, caso real de
     * Bolivia) -- se le antepone 591 si no lo trae ya. Hardcodeado a
     * Bolivia a propósito, igual que el resto de este proyecto.
     */
    private function normalizarCelular(string $celular): string
    {
        $digitos = preg_replace('/\D/', '', $celular);

        return str_starts_with($digitos, '591') ? $digitos : '591'.$digitos;
    }
}
