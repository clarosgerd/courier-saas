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

    public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): EnvioWhatsApp
    {
        return $this->enviar($celular, $plantilla, $parametros ? [[
            'type' => 'body',
            'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $parametros),
        ]] : []);
    }

    /** Plantilla de autenticación: el código en el cuerpo y en el botón de copiar (índice 0, sub_type url). */
    public function enviarCodigo(string $celular, string $plantilla, string $codigo): EnvioWhatsApp
    {
        return $this->enviar($celular, $plantilla, [
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $codigo]]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $codigo]]],
        ]);
    }

    /** @param  list<array<string, mixed>>  $componentes */
    private function enviar(string $celular, string $plantilla, array $componentes): EnvioWhatsApp
    {
        $respuesta = Http::withToken($this->token)
            ->post("{$this->baseUrl}/{$this->apiVersion}/{$this->phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => self::normalizarCelular($celular),
                'type' => 'template',
                'template' => [
                    'name' => $plantilla,
                    'language' => ['code' => 'es'],
                    ...($componentes ? ['components' => $componentes] : []),
                ],
            ]);

        if ($respuesta->failed()) {
            Log::error('WhatsApp (Meta Cloud API): fallo el envio', [
                'celular' => $celular, 'plantilla' => $plantilla, 'status' => $respuesta->status(), 'body' => $respuesta->json(),
            ]);

            return new EnvioWhatsApp(ok: false, error: (string) ($respuesta->json('error.message') ?? "HTTP {$respuesta->status()}"));
        }

        // wamid del mensaje: el webhook de Meta informa su estado (entregado, leído, fallido) con este id.
        return new EnvioWhatsApp(ok: true, id: $respuesta->json('messages.0.id'));
    }

    /**
     * Meta exige el número completo en formato E.164 sin el "+" (ej.
     * "59170000000"). Los celulares de este proyecto se guardan como el
     * mensajero los tipea (8 dígitos, sin código de país, caso real de
     * Bolivia) -- se le antepone 591 si no lo trae ya. Hardcodeado a
     * Bolivia a propósito, igual que el resto de este proyecto.
     */
    public static function normalizarCelular(string $celular): string
    {
        $digitos = preg_replace('/\D/', '', $celular);

        return str_starts_with($digitos, '591') ? $digitos : '591'.$digitos;
    }
}
