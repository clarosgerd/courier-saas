<?php

namespace App\Actions;

use App\Models\Shipment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * T67 del plan -- convierte un pedido normalizado de Shopify/WooCommerce en
 * una guía real. La protección contra duplicados es el par
 * (external_platform, external_order_id), no un header "Idempotency-Key":
 * Shopify/WooCommerce reintentan el mismo webhook tal cual si no reciben un
 * 2xx a tiempo, y ninguna de las dos manda ese header -- lo que SÍ mandan
 * siempre es el id real del pedido, que es la clave de idempotencia natural
 * acá (constraint único real en la BD, no solo un chequeo en memoria).
 */
class ImportStoreOrderAction
{
    /**
     * @param  array{
     *     recipient_name: string, recipient_phone: ?string, recipient_address: string,
     *     destination_city: string, cod_amount: float, payment_type: string, external_order_id: string,
     * }  $pedido
     */
    public function handle(User $comercio, string $plataforma, array $pedido): Shipment
    {
        $existente = Shipment::where('external_platform', $plataforma)
            ->where('external_order_id', $pedido['external_order_id'])
            ->first();

        if ($existente) {
            return $existente;
        }

        // Sin esto no hay de dónde recoger el pedido ni con qué ciudad cotizar
        // el flete -- mejor rechazar el webhook (Shopify/WooCommerce reintentan
        // solo) que inventar una ciudad/dirección.
        if (! $comercio->pickup_city || ! $comercio->pickup_address) {
            throw ValidationException::withMessages([
                'pickup' => ['El comercio todavía no configuró su dirección de recojo (PATCH /merchant/integrations).'],
            ]);
        }

        return (new CreateShipmentAction)->handle([
            'merchant_id' => $comercio->id,
            'sender_name' => $comercio->name,
            'sender_phone' => $comercio->phone ?? '-',
            'sender_address' => $comercio->pickup_address,
            'recipient_name' => $pedido['recipient_name'],
            'recipient_phone' => $pedido['recipient_phone'] ?? '-',
            'recipient_address' => $pedido['recipient_address'],
            'origin_city' => $comercio->pickup_city,
            'destination_city' => $pedido['destination_city'],
            'cod_amount' => $pedido['cod_amount'],
            'payment_type' => $pedido['payment_type'],
            'external_platform' => $plataforma,
            'external_order_id' => $pedido['external_order_id'],
        ]);
    }
}
