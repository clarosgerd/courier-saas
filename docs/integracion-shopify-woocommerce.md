# Integración con Shopify / WooCommerce

Guía para que un comercio conecte su tienda Shopify o WooCommerce: cada pedido nuevo genera
automáticamente una guía de envío, sin que nadie la cargue a mano.

## 1. Iniciar sesión como comercio

```
POST /api/login
{ "email": "...", "password": "..." }
```

Guardá el `token` que devuelve — lo necesitás para el paso siguiente (no para el webhook en sí).

## 2. Configurar la dirección de recojo y el secret de la plataforma

```
PATCH /api/merchant/integrations
Authorization: Bearer {token}

{
  "pickup_city": "Santa Cruz",
  "pickup_address": "Av. Principal 123",
  "shopify_webhook_secret": "el-secret-que-figura-en-tu-admin-de-Shopify"
}
```

La primera vez que llamás a este endpoint se genera un `webhook_token` único para tu cuenta (no
cambia en llamadas posteriores). La respuesta trae las URLs completas:

```json
{
  "data": {
    "pickup_city": "Santa Cruz",
    "pickup_address": "Av. Principal 123",
    "shopify_webhook_url": "https://tuempresa.courier-saas.test/api/webhooks/shopify/{webhookToken}",
    "woocommerce_webhook_url": "https://tuempresa.courier-saas.test/api/webhooks/woocommerce/{webhookToken}"
  }
}
```

**Importante**: sin `pickup_city` y `pickup_address` configurados, cualquier pedido que llegue por
webhook es rechazado (422) — no hay de dónde recoger el paquete ni con qué ciudad cotizar el flete.

## 3a. Configurar el webhook en Shopify

1. Admin de Shopify → **Settings → Notifications → Webhooks**.
2. **Create webhook**, evento `Order creation`, formato `JSON`.
3. URL: pegar el `shopify_webhook_url` del paso 2.
4. El **Signing secret** que Shopify te muestra ahí es el mismo valor que mandaste como
   `shopify_webhook_secret` — si tu tienda ya tenía uno generado por Shopify, usá ese mismo valor
   en el paso 2 en lugar de inventar uno.

## 3b. Configurar el webhook en WooCommerce

1. WooCommerce → **Settings → Advanced → Webhooks → Add webhook**.
2. Topic: `Order created`.
3. Delivery URL: pegar el `woocommerce_webhook_url` del paso 2.
4. Secret: el mismo valor que mandaste como `woocommerce_webhook_secret`.

## Cómo se mapea un pedido a una guía

| Guía | Shopify | WooCommerce |
|---|---|---|
| `recipient_name` | `shipping_address.first_name` + `last_name` | `shipping.first_name`/`billing.first_name` + `last_name` |
| `recipient_phone` | `shipping_address.phone` o `customer.phone` | `billing.phone` |
| `recipient_address` | `shipping_address.address1` + `address2` | `shipping.address_1` o `billing.address_1` |
| `destination_city` | `shipping_address.city` | `shipping.city` o `billing.city` |
| `payment_type` / `cod_amount` | `financial_status == 'paid'` → `prepaid`, `$0`; si no → `cod`, `total_price` | `status in [processing, completed]` → `prepaid`, `$0`; si no → `cod`, `total` |
| `sender_name` / `sender_phone` / `origin_city` / `sender_address` | tu nombre/teléfono de cuenta y la dirección de recojo configurada en el paso 2 | ídem |

## Reintentos

Shopify y WooCommerce reintentan un webhook si no reciben una respuesta `2xx` a tiempo. El id real
del pedido (`id`) es la clave de idempotencia: un reintento exacto **no genera una segunda guía**,
devuelve el `tracking_number` de la que ya se creó.

## Seguridad

Cada request se verifica con una firma HMAC-SHA256 sobre el cuerpo crudo del request, calculada
con el secret que configuraste:

- Shopify: header `X-Shopify-Hmac-Sha256`, firma en `base64`.
- WooCommerce: header `X-WC-Webhook-Signature`, firma en `base64`.

Un webhook sin firma, con firma inválida, o para un `webhookToken` que no existe, se rechaza con
`401`/`404` sin tocar nada.
