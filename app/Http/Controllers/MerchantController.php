<?php

namespace App\Http\Controllers;

use App\Actions\CreateGuiaAction;
use App\Jobs\ProcessMerchantBulkUpload;
use App\Models\BulkUploadLog;
use App\Models\Cliente;
use App\Models\Guia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * T62 del plan -- API para comercios (`user` con `role=merchant`). Fase 2b:
 * el comercio ahora opera sobre `guia` vía su `cliente` (resuelto desde el
 * propio `Auth::id()`, nunca de lo que venga en el request -- un comercio
 * jamás debe poder ver/tocar datos de otro).
 */
class MerchantController extends Controller
{
    /** Guías del propio comercio, mas recientes primero. */
    public function shipments(): JsonResponse
    {
        $guias = Guia::where('cliente_id', $this->clienteId())
            ->with('ciudadOrigen:id,nombre', 'ciudadDestino:id,nombre')
            ->latest()
            ->get(['id', 'numero', 'digito_verif', 'destinatario', 'ciudad_origen_id', 'ciudad_destino_id', 'estado', 'monto_cod', 'created_at']);

        return response()->json(['data' => $guias]);
    }

    /**
     * `direccion_recojo_id` dispara `fn_confirmar_preguia()` (fase 5) dentro
     * de `CreateGuiaAction` -- scoped a las propias direcciones del comercio
     * (nunca una de otro cliente). Solo tiene sentido acá, no en
     * `GuiaController::apiStore` (mostrador): ese canal es MOSTRADOR, la
     * guía arranca en REC porque el cliente ya trajo el paquete, y la
     * función rechaza pedir recojo para una guía que no está en PRE.
     */
    public function storeShipment(Request $request, CreateGuiaAction $action): JsonResponse
    {
        $clienteId = $this->clienteId();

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
            'direccion_recojo_id' => ['nullable', 'integer', Rule::exists('direccion', 'id')->where('cliente_id', $clienteId)],
            'recojo_ventana_desde' => ['required_with:direccion_recojo_id', 'date'],
            'recojo_ventana_hasta' => ['required_with:direccion_recojo_id', 'date', 'after:recojo_ventana_desde'],
        ]);

        $guia = $action->handle([...$data, 'merchant_user_id' => Auth::id(), 'canal' => 'API']);

        return response()->json(['data' => $guia], 201);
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
        $base = Guia::where('cliente_id', $this->clienteId())->where('modalidad_pago', 'COD');

        return response()->json(['data' => [
            'total_guias' => (clone $base)->count(),
            'entregadas' => (clone $base)->where('estado', 'ENT')->count(),
            'en_transito' => (clone $base)->whereIn('estado', ['PRE', 'RAS', 'REC', 'ALO', 'CON', 'DES', 'VUE', 'HUB', 'ARR', 'ALD', 'RUT'])->count(),
            'cod_recaudado' => (clone $base)->where('estado', 'ENT')->sum('monto_cod'),
            'cod_pendiente' => (clone $base)->whereNotIn('estado', ['ENT', 'ANU', 'DEV'])->sum('monto_cod'),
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

    /** El comercio autenticado siempre tiene un Cliente (fase 1: backfill; fase 2b: CreateGuiaAction lo crea si falta). */
    private function clienteId(): int
    {
        return Cliente::firstOrCreate(
            ['user_id' => Auth::id()],
            ['tipo_persona' => 'CORPORATIVO', 'nombre' => Auth::user()->name, 'razon_social' => Auth::user()->name, 'canal_alta' => 'ADMIN'],
        )->id;
    }
}
