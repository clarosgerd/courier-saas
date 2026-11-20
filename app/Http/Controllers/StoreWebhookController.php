<?php

namespace App\Http\Controllers;

use App\Actions\ImportStoreOrderAction;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * T67 del plan -- intake público (sin login, Shopify/WooCommerce no pueden
 * autenticarse como un usuario) de webhooks "pedido nuevo". El `webhookToken`
 * en la URL identifica al comercio (nunca su `id` real -- adivinable); la
 * firma HMAC de cada plataforma confirma que el request vino de verdad de
 * Shopify/WooCommerce y no de cualquiera que haya visto esa URL.
 */
class StoreWebhookController extends Controller
{
    public function shopify(Request $request, string $webhookToken, ImportStoreOrderAction $action): JsonResponse
    {
        $comercio = $this->comercioPara($webhookToken);
        $this->verificarFirma($request, $comercio->shopify_webhook_secret, 'X-Shopify-Hmac-Sha256');

        return $this->procesar($action, $comercio, 'shopify', $this->normalizarShopify($request->json()->all()));
    }

    public function woocommerce(Request $request, string $webhookToken, ImportStoreOrderAction $action): JsonResponse
    {
        $comercio = $this->comercioPara($webhookToken);
        $this->verificarFirma($request, $comercio->woocommerce_webhook_secret, 'X-WC-Webhook-Signature');

        return $this->procesar($action, $comercio, 'woocommerce', $this->normalizarWooCommerce($request->json()->all()));
    }

    private function procesar(ImportStoreOrderAction $action, User $comercio, string $plataforma, array $pedido): JsonResponse
    {
        Validator::make($pedido, [
            'recipient_address' => ['required', 'string'],
            'destination_city' => ['required', 'string'],
            'external_order_id' => ['required', 'string'],
        ])->validate();

        $guia = $action->handle($comercio, $plataforma, $pedido);

        return response()->json(['data' => ['codigo' => $guia->loadMissing('piezas')->piezas->first()->codigo]], 201);
    }

    private function comercioPara(string $webhookToken): User
    {
        $comercio = User::where('webhook_token', $webhookToken)->where('role', 'merchant')->first();

        if (! $comercio) {
            throw new HttpException(404, 'Token de integración inválido.');
        }

        return $comercio;
    }

    private function verificarFirma(Request $request, ?string $secret, string $header): void
    {
        $firma = $request->header($header);

        if (! $secret || ! $firma) {
            throw new HttpException(401, 'Falta configurar el secret de esta integración o el webhook no trae firma.');
        }

        $firmaEsperada = base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true));

        if (! hash_equals($firmaEsperada, $firma)) {
            throw new HttpException(401, 'Firma inválida.');
        }
    }

    /** @return array{recipient_name: string, recipient_phone: ?string, recipient_address: string, destination_city: string, cod_amount: float, payment_type: string, external_order_id: string} */
    private function normalizarShopify(array $payload): array
    {
        $envio = $payload['shipping_address'] ?? [];
        $cliente = $payload['customer'] ?? [];
        $pagado = ($payload['financial_status'] ?? null) === 'paid';

        return [
            'recipient_name' => trim(($envio['first_name'] ?? $cliente['first_name'] ?? '').' '.($envio['last_name'] ?? $cliente['last_name'] ?? '')) ?: 'Cliente',
            'recipient_phone' => $envio['phone'] ?? $cliente['phone'] ?? null,
            'recipient_address' => trim(($envio['address1'] ?? '').' '.($envio['address2'] ?? '')),
            'destination_city' => $envio['city'] ?? '',
            'cod_amount' => $pagado ? 0.0 : (float) ($payload['total_price'] ?? 0),
            'payment_type' => $pagado ? 'prepaid' : 'cod',
            'external_order_id' => (string) ($payload['id'] ?? ''),
        ];
    }

    private function normalizarWooCommerce(array $payload): array
    {
        $facturacion = $payload['billing'] ?? [];
        $envio = $payload['shipping'] ?? [];
        $pagado = in_array($payload['status'] ?? '', ['processing', 'completed'], true);

        return [
            'recipient_name' => trim(($envio['first_name'] ?? $facturacion['first_name'] ?? '').' '.($envio['last_name'] ?? $facturacion['last_name'] ?? '')) ?: 'Cliente',
            'recipient_phone' => $facturacion['phone'] ?? null,
            'recipient_address' => trim($envio['address_1'] ?? $facturacion['address_1'] ?? ''),
            'destination_city' => $envio['city'] ?? $facturacion['city'] ?? '',
            'cod_amount' => $pagado ? 0.0 : (float) ($payload['total'] ?? 0),
            'payment_type' => $pagado ? 'prepaid' : 'cod',
            'external_order_id' => (string) ($payload['id'] ?? ''),
        ];
    }
}
