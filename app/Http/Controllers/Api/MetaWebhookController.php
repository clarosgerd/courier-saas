<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcesarWebhookMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * ADM-15 · Webhook de Meta (WhatsApp Cloud API), en el dominio CENTRAL: el número de WhatsApp es
 * uno para toda la plataforma y Meta llama a una sola URL (se configura una vez en la app de Meta:
 * `https://{dominio}/api/webhooks/meta/whatsapp`, campos `messages` y
 * `message_template_status_update`).
 *
 * - GET: verificación de la suscripción (hub.verify_token = WHATSAPP_META_VERIFY_TOKEN).
 * - POST: aviso firmado con `X-Hub-Signature-256` (HMAC-SHA256 del cuerpo con el app secret,
 *   WHATSAPP_META_APP_SECRET). Sin firma válida → 401. Se responde 200 enseguida y el aviso se
 *   procesa en cola (ProcesarWebhookMeta): Meta reintenta si no recibe 200.
 */
class MetaWebhookController extends Controller
{
    /** @unauthenticated */
    public function verificar(Request $request): Response
    {
        $token = (string) config('services.whatsapp.meta.verify_token');
        if ($token !== '' && $request->query('hub_mode') === 'subscribe' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
        }

        return response('Token de verificación inválido.', 403);
    }

    /** @unauthenticated */
    public function recibir(Request $request): JsonResponse
    {
        $secreto = (string) config('services.whatsapp.meta.app_secret');
        if ($secreto === '') {
            Log::warning('Webhook Meta recibido sin WHATSAPP_META_APP_SECRET configurado: se descarta.');

            return response()->json(['message' => 'Webhook no configurado.'], 503);
        }
        $firma = (string) $request->header('X-Hub-Signature-256');
        $esperada = 'sha256='.hash_hmac('sha256', $request->getContent(), $secreto);
        if (! hash_equals($esperada, $firma)) {
            return response()->json(['message' => 'Firma inválida.'], 401);
        }

        $payload = $request->json()->all();
        if (($payload['object'] ?? null) === 'whatsapp_business_account') {
            ProcesarWebhookMeta::dispatch($payload);
        }

        return response()->json(['ok' => true]);
    }
}
