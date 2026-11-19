# Guía de demo — Courier SaaS Bolivia (Backend API Core)

**Alcance real de esta demo**: hoy no hay ninguna pantalla visual (Admin Courier, Admin SaaS, app
móvil, landing, WebAPP son trabajo de Frontend que todavía no arrancó). Esta demo muestra el
**Backend real funcionando de punta a punta** — multi-tenant real, Postgres real, colas reales,
notificaciones en tiempo real, PDFs reales — a través de la documentación interactiva (Swagger/
OpenAPI) y algunos comandos puntuales. Es honesto decirlo así de entrada: ningún dato es
inventado, todo lo que se muestra pega contra infraestructura real.

## 0. Antes de la demo — checklist de arranque

Si esta sesión ya terminó y hay que levantar todo de nuevo:

```bash
cd C:\xampp\htdocs\courier-saas

# Reverb (notificaciones en tiempo real) -- necesita REVERB_SERVER_PORT=8081 en .env
# (si falta, intenta escuchar en 8080 por default y nunca coincide con lo que
# espera el resto de la app -- bug real encontrado preparando esta demo).
php artisan reverb:start &

# Worker de cola (notificaciones, etiquetas PDF, webhooks)
php artisan queue:work --sleep=1 &
```

Confirmar que ambos quedaron arriba:

```bash
netstat -ano | findstr :8081          # Reverb escuchando
php artisan queue:monitor redis:default  # cola en 0, sin atascos
```

## 1. Credenciales del tenant demo (`empresa-demo.courier-saas.test`)

Todas las contraseñas son `password` (entorno de desarrollo, nunca así en producción).

| Rol | Email | Para qué |
|---|---|---|
| Admin | `admin@empresa-demo.test` | ventanilla, liquidaciones, auditoría |
| Despachador | `despachador@empresa-demo.test` | recibe la notificación de "guía nueva" |
| Mensajero | `juan@empresa-demo.test` | recibe/entrega guías (app móvil simulada) |
| Cajero | `cajero@empresa-demo.test` | crea liquidaciones COD |
| Comercio | `tienda@empresa-demo.test` | API de comercios, Shopify/WooCommerce |

El comercio demo (**Tienda La Cosecha**) ya tiene configurado: dirección de recojo (Santa Cruz),
`webhook_token` fijo (`demo-webhook-token-2026`) y los secrets de Shopify/WooCommerce — no hace
falta configurar nada en vivo para esa parte.

## 2. Abrir la documentación interactiva

**Importante**: abrir por el subdominio del tenant, no por `courier-saas.test` a secas — así el
botón "Try it" ejecuta los requests contra los datos reales de este tenant.

```
http://empresa-demo.courier-saas.test/docs/api
```

Ahí se ve el contrato completo (OpenAPI 3.1, generado automáticamente de las rutas reales, nunca
escrito a mano) y se puede ejecutar cualquier endpoint en vivo, con respuesta real.

## 3. Guion sugerido (≈15-20 min)

### A. Cotizador público (sin login) — 1 min
`POST /api/public/quote` con `origin_city=Santa Cruz`, `destination_city=Santa Cruz` → devuelve
Bs 15 (tarifa de zona real configurada). Probar también `Santa Cruz → La Paz` con `weight_kg=3`
→ tarifa interdepartamental por kilo (Bs 12/kg real). Mostrar que sin login nadie ve datos
internos, solo el precio.

### B. Ventanilla: admitir una guía nueva — 3 min
1. `POST /api/login` con el admin → copiar el `token`.
2. En el panel "Authorize" de la doc, pegar el token.
3. `POST /api/shipments` — una guía real (remitente/destinatario/ciudades, `courier_id` del
   mensajero Juan para que quede asignada desde el vamos).
4. Mostrar la respuesta: `tracking_number` generado solo, `shipping_fee` calculado solo por el
   motor de tarifas (Strategy: plana por comercio → interdepartamental → volumétrica → zona).
5. `GET /api/shipments/{id}/label` → el PDF con QR real (generado en cola, puede tardar 1-2
   segundos la primera vez — si da `202` es que todavía se está generando, reintentar).

### C. Mensajero: ciclo de vida de la guía — 3 min
1. Login como Juan (mensajero).
2. `POST /api/shipments/{id}/record-event` con `status: picked_up`, después `in_transit`,
   después `delivered` (con `pod_photo_url`/`lat`/`lng` reales de ejemplo) — header
   `Idempotency-Key` con cualquier valor nuevo en cada llamada.
3. **Mientras tanto**, mostrar la bandeja de notificaciones de Juan (`GET
   /api/me` no la trae, pero se puede ver en la BD o mencionar que en una app real sería la
   campanita) — y el correo de confirmación (`storage/logs/laravel.log`, `MAIL_MAILER=log`).
4. `GET /api/public/tracking/{trackingNumber}` (sin login) → la línea de tiempo pública, lo que
   vería el destinatario.

### D. Comercio: API propia + Shopify en vivo — 5 min
1. Login como `tienda@empresa-demo.test`.
2. `GET /api/merchant/account-statement` → totales reales de COD.
3. `GET /api/merchant/shipments` → sus propias guías (nunca las de otro comercio).
4. **El momento fuerte**: simular un pedido real de Shopify entrando por webhook. Desde una
   terminal (no desde la doc, Shopify firma el cuerpo crudo):

   ```bash
   cd /ruta/al/pedido-de-ejemplo
   SIG=$(openssl dgst -sha256 -hmac "demo-shopify-secret" -binary pedido.json | base64)
   curl -X POST "http://empresa-demo.courier-saas.test/api/webhooks/shopify/demo-webhook-token-2026" \
     -H "Content-Type: application/json" \
     -H "X-Shopify-Hmac-Sha256: $SIG" \
     --data-binary @pedido.json
   ```

   Contenido de `pedido.json` (pedido contra-entrega, pendiente de pago):
   ```json
   {"id": 555000111, "financial_status": "pending", "total_price": "120.00",
    "shipping_address": {"first_name": "Cliente", "last_name": "Demo",
    "address1": "Calle Demo 1", "city": "La Paz", "phone": "70000000"}}
   ```

   Mostrar la respuesta (`201`, con el `tracking_number` nuevo) y después `GET
   /api/merchant/shipments` de nuevo — el pedido de Shopify ya es una guía real, sin que nadie la
   haya cargado a mano.
5. Mandar el **mismo** curl de nuevo (mismo `id` de pedido) → mismo `tracking_number`, no se
   duplica — así se comportan Shopify/WooCommerce reintentando un webhook de verdad.
6. Cambiar el estado de esa guía (como admin o despachador, paso C) y mostrar
   `webhook-received.log` (si se dejó el receptor local corriendo) — el webhook SALIENTE hacia la
   tienda, con el payload real llegando.

### E. Liquidación COD + auditoría — 3 min
1. Login como cajero.
2. `POST /api/settlements` con el mensajero Juan y un rango de fechas que cubra hoy → junta las
   guías COD entregadas y sin liquidar (la guía histórica `GU-DEMO-HIST1`, Bs 95, ya está lista
   para esto).
3. Login como admin → `POST /api/settlements/{id}/approve`.
4. `GET /api/audit-logs?entidad=settlement` → quién aprobó, cuándo, con qué datos — auditoría
   inmutable real (nadie puede editar ni borrar esto).

### F. Cierre — 1 min
Mencionar sin ejecutar en vivo (es destructivo sobre datos de la demo):
- `logs:archive` — archivado automático de logs viejos a almacenamiento frío, con tarea
  programada diaria.
- Lo que falta: Admin SaaS/Admin Courier visuales (Inertia.js + Vue 3, charter actualizado — ya
  no es Filament), app móvil, landing, WebAPP. Todo lo de hoy es la base que esas pantallas van a
  consumir.

## 4. Si algo no responde

- **`docs/api` no abre o "Try it" tira error de CORS/red**: confirmar que se abrió por
  `empresa-demo.courier-saas.test`, no por `localhost` ni por el dominio central.
- **Un endpoint devuelve `419`/CSRF**: no debería pasar (la API es stateless con Sanctum), pero si
  pasa, confirmar que el header es `Authorization: Bearer {token}`, no una cookie.
- **La notificación no parece "en tiempo real"**: sin un cliente WebSocket real conectado
  (Reverb), lo único verificable en vivo es que `queue:work` procesa el job sin error — para
  *ver* el mensaje llegar de verdad hace falta un pequeño cliente Pusher-JS conectado al canal
  del usuario, que no existe todavía (es trabajo de Frontend). Alternativa rápida: mostrar
  `storage/logs/laravel.log` o `notification_logs` (vía `GET /api/audit-logs` no las trae, pero
  se puede consultar por `tinker`) con el registro real de cada envío.
- **Un endpoint de `/merchant/*` da `403`**: confirmar que se está logueado con
  `tienda@empresa-demo.test`, no con el admin.
