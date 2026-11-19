<?php

namespace App\Http\Controllers;

use App\Actions\CreateShipmentAction;
use App\Jobs\ProcessMerchantBulkUpload;
use App\Models\BulkUploadLog;
use App\Models\Shipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * T62 del plan -- API para comercios (`user` con `role=merchant`, T62 retrofit
 * sobre merchant_code de T17). Todo acá queda scoped al propio comercio
 * autenticado: nunca confía en un `merchant_id` que venga en el request, usa
 * siempre `Auth::id()` -- un comercio jamás debe poder ver/tocar datos de otro.
 */
class MerchantController extends Controller
{
    /** Guías del propio comercio, mas recientes primero. */
    public function shipments(): JsonResponse
    {
        $shipments = Shipment::where('merchant_id', Auth::id())
            ->latest()
            ->get(['id', 'tracking_number', 'recipient_name', 'origin_city', 'destination_city', 'status', 'cod_amount', 'created_at']);

        return response()->json(['data' => $shipments]);
    }

    public function storeShipment(Request $request, CreateShipmentAction $action): JsonResponse
    {
        $data = $request->validate([
            'sender_name' => ['required', 'string'],
            'sender_phone' => ['required', 'string'],
            'sender_address' => ['required', 'string'],
            'recipient_name' => ['required', 'string'],
            'recipient_phone' => ['required', 'string'],
            'recipient_address' => ['required', 'string'],
            'origin_city' => ['required', 'string'],
            'destination_city' => ['required', 'string'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'length_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            'cod_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $shipment = $action->handle([...$data, 'merchant_id' => Auth::id()]);

        return response()->json(['data' => $shipment], 201);
    }

    /** T62: carga masiva CSV -- se procesa en cola (ProcessMerchantBulkUpload), no bloquea el request. */
    public function bulkUpload(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $file = $request->file('file');
        $storedPath = $file->storeAs('bulk-uploads', Str::uuid().'.csv', 'local');

        ProcessMerchantBulkUpload::dispatch(Auth::id(), $storedPath, $file->getClientOriginalName());

        return response()->json([
            'message' => 'Archivo recibido, procesando en segundo plano.',
        ], 202);
    }

    /** Resultado de cargas masivas anteriores -- fila por fila de lo que falló. */
    public function bulkUploads(): JsonResponse
    {
        $uploads = BulkUploadLog::where('merchant_id', Auth::id())->latest()->get();

        return response()->json(['data' => $uploads]);
    }

    /** T62: "estado de cuenta COD" -- lo que el comercio recaudó contra entrega y lo que sigue en tránsito. */
    public function accountStatement(): JsonResponse
    {
        $base = Shipment::where('merchant_id', Auth::id())->where('payment_type', 'cod');

        return response()->json(['data' => [
            'total_guias' => (clone $base)->count(),
            'entregadas' => (clone $base)->where('status', 'delivered')->count(),
            'en_transito' => (clone $base)->whereIn('status', ['pending', 'picked_up', 'in_transit'])->count(),
            'cod_recaudado' => (clone $base)->where('status', 'delivered')->sum('cod_amount'),
            'cod_pendiente' => (clone $base)->whereNotIn('status', ['delivered', 'cancelled', 'failed'])->sum('cod_amount'),
        ]]);
    }

    public function updateWebhook(Request $request): JsonResponse
    {
        $data = $request->validate([
            'webhook_url' => ['nullable', 'url'],
        ]);

        Auth::user()->update($data);

        return response()->json(['data' => ['webhook_url' => $data['webhook_url'] ?? null]]);
    }

    /** API keys (Sanctum) propias -- separadas del token de login, pensadas para integraciones (Shopify/WooCommerce, T67). */
    public function apiKeys(): JsonResponse
    {
        return response()->json([
            'data' => Auth::user()->tokens()->get(['id', 'name', 'last_used_at', 'created_at']),
        ]);
    }

    public function storeApiKey(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $token = Auth::user()->createToken($data['name']);

        return response()->json([
            'data' => ['id' => $token->accessToken->id, 'name' => $data['name'], 'token' => $token->plainTextToken],
        ], 201);
    }

    public function destroyApiKey(int $tokenId): JsonResponse
    {
        Auth::user()->tokens()->where('id', $tokenId)->delete();

        return response()->json(['message' => 'API key revocada.']);
    }

    /**
     * T67 del plan -- configura la integración Shopify/WooCommerce: genera el
     * `webhook_token` (una sola vez, si no existe) que identifica al comercio
     * en la URL pública del webhook, guarda los secrets que firman cada
     * plataforma, y la dirección/ciudad de recojo (sin esto, ImportStoreOrderAction
     * rechaza cualquier pedido entrante). Devuelve las URLs completas listas
     * para pegar en el admin de Shopify/WooCommerce.
     */
    public function updateIntegrations(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shopify_webhook_secret' => ['nullable', 'string'],
            'woocommerce_webhook_secret' => ['nullable', 'string'],
            'pickup_city' => ['nullable', 'string'],
            'pickup_address' => ['nullable', 'string'],
        ]);

        $comercio = Auth::user();
        if (! $comercio->webhook_token) {
            $data['webhook_token'] = Str::random(40);
        }

        $comercio->update($data);
        $comercio->refresh();

        return response()->json(['data' => [
            'pickup_city' => $comercio->pickup_city,
            'pickup_address' => $comercio->pickup_address,
            'shopify_webhook_url' => route('tenant.webhooks.shopify', $comercio->webhook_token),
            'woocommerce_webhook_url' => route('tenant.webhooks.woocommerce', $comercio->webhook_token),
        ]]);
    }
}
