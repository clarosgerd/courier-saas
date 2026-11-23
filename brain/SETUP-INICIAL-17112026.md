# Setup inicial del proyecto — Courier SaaS Bolivia (17/11/2026)

Scaffold real de arranque, siguiendo `Charter SaaS Courier Bolivia v5.0` y la `Guía técnica de
instalación v5.0` (ambos en Claude Docs, no en este repo). Antes de este scaffold se validó el
stack completo (ver sesión del 16-17/11): Herd + PHP 8.4 corriendo en paralelo a XAMPP sin romper
ningún proyecto existente, y conectividad confirmada contra el Postgres remoto.

## Infraestructura decidida

- **Servidor de aplicaciones**: no XAMPP — [Laravel Herd](https://herd.laravel.com), PHP 8.4,
  proyecto en `C:\xampp\htdocs\courier-saas` pero **servido por Herd** (`herd link courier-saas`),
  no por Apache de XAMPP. XAMPP queda intacto (PHP 8.2 global, usado por elascenso/ApiRestEvent/
  etc. — ver [[project_herd_php84_courier_sin_afectar_xampp]] para el detalle de la prueba de
  compatibilidad hecha con `skuul` antes de tocar nada real).
- **Base de datos central**: Postgres remoto en `192.168.0.12:5432` (Raspberry Pi, Debian 13
  trixie, aarch64 — el mismo servidor que ya usa el proyecto LMS para `lms`), base `central_db`,
  usuario `postgres` (credenciales en `.env`, mismas que usa `lms-backend`).
- **PostGIS 3.5.2** habilitado en `central_db` (`CREATE EXTENSION postgis`) — paquete
  `postgresql-17-postgis-3` ya estaba instalado a nivel de sistema en ese Postgres (quedó de
  cuando se instaló `pgvector` para el LMS), solo faltaba habilitarlo en esta base. Pensado para
  `gps_coords` como `point`/`geography` en vez de JSONB (recomendación de la revisión técnica del
  charter).
- **Multi-tenancy**: `stancl/tenancy` v3.10.1. `central_db` tiene las tablas `tenants`/`domains`
  (migraciones propias del paquete) + las tablas base de Laravel (`users`, `cache`, `jobs`).
  Decisión de diseño real tomada acá, no en el charter: se creó `App\Models\Tenant` (extiende
  `Stancl\Tenancy\Database\Models\Tenant`, con `HasDatabase` + `HasDomains`) porque el modelo base
  del paquete **no** trae la relación `domains()` — sin esto, cualquier request a un dominio
  rompía con `BadMethodCallException: Call to undefined method ...Tenant::domains()`. Se registró
  en `config/tenancy.php` (`tenant_model`) y se agregó `courier-saas.test` a `central_domains`.
- **`routes/tenant.php`**: se borró la ruta demo (`/` devolviendo "This is your multi-tenant
  application...") que trae el instalador del paquete — competía por el mismo path `/` con
  `routes/web.php` y, al cargarse primero, hacía que CUALQUIER request a `courier-saas.test/`
  pasara por el middleware de identificación de tenant (y tirara 404 vía
  `PreventAccessFromCentralDomains`, que es justamente para dominios centrales como este). El
  grupo de middleware queda vacío, listo para las rutas reales de empresa-tenant.

## Verificado

- `http://courier-saas.test/` → `200`, sirve el welcome de Laravel (app central).
- `php artisan migrate` corrió limpio contra `central_db` (5 migraciones: users/cache/jobs +
  tenants/domains).
- `php artisan migrate:status` sin pendientes.

## Primer tenant real (17/11/2026, misma sesión, más tarde)

Pusheado a `https://github.com/clarosgerd/courier-saas.git` (`main`, commit `855156b`).

- Prefijo de BD de tenant cambiado a `tenant_` (con guion bajo) en `config/tenancy.php` —
  el default del paquete es `tenant` sin separador, no coincide con la convención `tenant_<id>`
  de la guía de instalación.
- **Bug real encontrado y corregido**: `App\Models\Tenant::create()` tiraba
  `TypeError: CreateDatabase::__construct(): Argument #1 ($tenant) must be of type
  Stancl\Tenancy\Contracts\TenantWithDatabase, App\Models\Tenant given` — el modelo propio
  (con `HasDatabase`/`HasDomains`) no declaraba implementar el contrato `TenantWithDatabase`
  que el paquete exige para la pipeline de creación de BD. Se agregó `implements
  TenantWithDatabase` a la clase. Quedó un tenant a medio crear en `central_db` por este fallo
  (fila en `tenants`/sin BD creada) — se limpió a mano antes de reintentar (`DB::table()->delete()`
  directo, sin pasar por el modelo, para no disparar el evento `TenantDeleted` que intenta borrar
  una BD que nunca llegó a existir).
- Creado el primer tenant real: `id = 'empresa-demo'` (slug placeholder — el usuario no tenía a
  mano todavía el nombre/slug real de ninguna de las 2 empresas de courier; renombrar cuando se
  sepa), dominio `empresa-demo.courier-saas.test`. Confirmado en el Postgres remoto:
  `tenant_empresa-demo` existe de verdad, con la tabla `migrations` ya corrida (sin migraciones
  de negocio todavía, esa carpeta sigue vacía).
- Verificado con `tenancy()->initialize($tenant)` / `tenancy()->end()` en tinker: la conexión
  activa cambia a `tenant_empresa-demo` y vuelve a central correctamente.

**Pendiente, bloqueado por permisos de esta sesión**: `http://empresa-demo.courier-saas.test/`
no resuelve (`curl` exit 6, DNS). Herd no wildcardea subdominios automáticamente en Windows —
escribe una entrada literal por sitio en `C:\Windows\System32\drivers\etc\hosts` (confirmado,
mismo patrón ya usado ahí para `rentsalon-pro.test` y sus subdominios). Agregar una línea ahí es
una edición de un archivo de sistema fuera del repo, y el modo automático de esta sesión la
bloqueó. **Falta agregar a mano** (o pedirlo de nuevo con permiso):
```
127.0.0.1 empresa-demo.courier-saas.test
```
Mientras tanto, el tenant funciona igual por dentro (confirmado arriba vía tinker), solo no se
puede probar todavía desde el navegador/curl por el nombre de dominio.

## Redis + Laravel Reverb (17/11/2026, misma sesión, más tarde)

- **No hay Redis nativo en esta máquina** (sin `redis-cli`, sin servicio Windows, Herd tampoco lo
  trae en este setup) — se usó Docker (ya instalado, el motor no estaba corriendo, se arrancó
  Docker Desktop). Contenedor `courier-saas-redis` (`redis:7-alpine`, puerto `6379`,
  `--restart unless-stopped` para que vuelva solo si se reinicia Docker). La extensión PHP
  `redis` (phpredis) ya venía habilitada en el PHP 8.4 de Herd, sin instalar nada aparte.
- `.env`: `SESSION_DRIVER`, `QUEUE_CONNECTION` y `CACHE_STORE` pasados de `database` a `redis`.
- `laravel/reverb` instalado vía `composer require`. El propio `artisan reverb:install
  --no-interaction` **no funciona** en este entorno (tira `TypeError` en un `select()` interactivo
  de Laravel Prompts que no respeta `--no-interaction` cuando no hay TTY) — se usó el comando real
  que hay detrás, `artisan install:broadcasting --reverb --no-interaction`, que sí completa bien
  (publica `config/broadcasting.php`/`routes/channels.php`, instala `laravel-echo`/`pusher-js` por
  npm, agrega las variables `REVERB_*`/`VITE_REVERB_*` a `.env` y pone `BROADCAST_CONNECTION=reverb`).
  Quedó un `BROADCAST_CONNECTION=log` duplicado de un intento previo fallido — se limpió a mano.
- **Bug real de entorno encontrado y corregido**: Reverb por default escucha en el puerto 8080,
  que en esta máquina ya lo tiene tomado el Apache de XAMPP (`EACCES` al intentar bindear) — nunca
  se tocó XAMPP, se cambió `REVERB_PORT` a `8081` en `.env` en su lugar. Ojo: `reverb:start` solo
  toma el puerto nuevo si se le pasa `--port=8081` explícito o se corre `config:clear` antes —
  con config cacheada sigue intentando el 8080 viejo.
- **Verificado de punta a punta**: `redis-cli ping` → `PONG` (dentro del contenedor);
  `reverb:start --port=8081` → `Starting server on 0.0.0.0:8081 (localhost)`, corriendo real
  (cortado manualmente, no se cayó solo); `Cache::put/get` sobre Redis funcionando; un job real
  encolado con `Queue::push()` y procesado con `queue:work --once` (escribió un archivo real,
  confirmado y borrado después).

## Primer módulo de negocio: shipments + settlements (17/11/2026, misma sesión, más tarde)

**Decisión de alcance**: esto es un MVP/borrador, no el modelo final — la revisión técnica del
charter marcó justo estas dos tablas como las que hay que ajustar cuando se audite el sistema
actual de las 2 empresas reales (Fase 0.5, todavía no hecha). Lo de abajo es lo mínimo razonable
para tener algo real sobre lo que iterar, no una decisión cerrada de negocio.

- **Nueva migración de tenant**: `users` (antes no existía ninguna en `database/migrations/tenant`
  — los usuarios de la empresa courier, con columna `role` enum `admin`/`courier`, viven
  **separados** de los usuarios del Admin SaaS, que siguen en `central_db`). `App\Models\User` es
  la misma clase para ambos contextos (Eloquent usa la conexión activa en el momento, que
  `stancl/tenancy` cambia sola al inicializar el tenant) — se agregó `role` al `#[Fillable]`.
- **`shipments`**: `origin_city`/`destination_city` como columnas reales (no JSONB) porque
  `rates` las va a necesitar para calcular tarifa por zona (tal cual recomendaba la revisión
  técnica); `origin_point`/`destination_point` como `geography(Point, 4326)` real de PostGIS (los
  `$table->geography()`/`geometry()` de Laravel ya existen nativos en esta versión del framework,
  no hizo falta ningún paquete extra); `status` enum (`pending`→`picked_up`→`in_transit`→
  `delivered`/`failed`/`cancelled`); `payment_type` (`cod`/`prepaid`) + `cod_amount`; FK a
  `settlement_id` dejada SIN constraint en esta migración (la tabla `settlements` todavía no
  existe en ese punto) — el `FOREIGN KEY` real se agrega recién en la migración de `settlements`.
- **Bug real encontrado**: `CreateDatabase` (stancl/tenancy) crea la base del tenant pelada, sin
  ninguna extensión — un tenant nuevo NO tiene PostGIS habilitado aunque `central_db` sí. Se
  agregó una migración de tenant dedicada (`enable_postgis_extension`, antes que `shipments`) que
  corre `CREATE EXTENSION IF NOT EXISTS postgis` — tiene que correr en TODOS los tenants, no solo
  en el primero.
- **`settlements`**: liquidación por mensajero/período (`courier_id`, `period_start/end`,
  `total_collected` como snapshot — no se recalcula solo si `shipments` cambia después de
  liquidar), `status` (`pending`/`reconciled`), `reconciled_by`. Agrega el `FOREIGN KEY` real de
  `shipments.settlement_id` recién acá.
- Corrido con `php artisan tenants:migrate --tenants=empresa-demo --force` (no el `artisan
  migrate` normal — ese solo toca `central_db`).

**Verificado de punta a punta con datos reales** (creados y borrados en la misma prueba, dentro de
`tenant_empresa-demo` vía `tenancy()->initialize()`): usuario mensajero creado; shipment real con
COD 150.50; **distancia real calculada por PostGIS** entre dos coordenadas reales de Santa Cruz
(`ST_Distance` sobre los `geography`, dio 3789 metros — confirma que PostGIS no solo está
instalado sino que las columnas/consultas espaciales funcionan de verdad, no solo que se guardó
algo); shipment marcado `delivered`; settlement creado y relacionado (`$settlement->shipments()`
devolvió 1).

## Primera pantalla visual + hosts del tenant (17/11/2026, misma sesión, más tarde)

- `GET /shipments` (`ShipmentController@index` + `resources/views/shipments/index.blade.php`)
  dentro del grupo de rutas de tenant — tabla simple con tracking/destinatario/ruta/mensajero/
  COD/estado (badges por color). Se sembraron 3 guías demo reales (no de prueba throwaway, se
  dejaron a propósito) para que la pantalla no se vea vacía.
- Probado primero con `curl --resolve empresa-demo.courier-saas.test:80:127.0.0.1 ...` (fuerza la
  resolución solo para ese request, sin tocar ningún archivo de sistema) — confirmó la pantalla
  funcionando de punta a punta antes de necesitar el `hosts`.
- **Bloqueo real de permisos**: agregar la línea de `hosts` para poder ver la página desde un
  navegador normal (`127.0.0.1 empresa-demo.courier-saas.test`) lo bloqueó el modo automático de
  la sesión dos veces (edita un archivo de sistema fuera del repo) — **el usuario la agregó a
  mano**. Confirmado después: `http://empresa-demo.courier-saas.test/shipments` responde `200`
  sin `--resolve`.

## `rates` (tarifas por zona) (17/11/2026, misma sesión, más tarde)

- Migración de tenant `rates` (`origin_city`+`destination_city` únicos, `price`, `active`).
  `App\Models\Rate::forRoute()` busca la tarifa activa de una ruta.
- `Shipment` resuelve `shipping_fee` solo automáticamente si NO se pasó explícito al crear
  (hook `creating`, chequea `array_key_exists('shipping_fee', ...)` en los atributos crudos, no
  el valor — así un `0` explícito no se confunde con "no se pasó nada"). Sin tarifa configurada
  para la ruta, queda en 0 y no bloquea la creación del envío (decisión deliberada: mejor un envío
  con tarifa en cero y visible para corregir a mano, que no poder crearlo).
- **Verificado con datos reales**: ruta con tarifa configurada (Santa Cruz→Santa Cruz, Bs 12) →
  el envío nuevo toma esa tarifa sola; ruta sin tarifa (Santa Cruz→Sucre) → queda en 0 sin error;
  `shipping_fee` pasado a mano (Bs 99.99) → se respeta, no se pisa con la tarifa. Los 3 envíos y
  las 2 tarifas de la prueba se borraron después (las 3 guías demo de la sección anterior
  quedaron intactas).

## Notificaciones multicanal (17/11/2026, misma sesión, más tarde)

Patrón evento de dominio → listener encolado → notificación multicanal, tal cual lo describía la
revisión técnica del charter (fortaleza, no se cambió el enfoque).

- `ShipmentStatusChanged` (evento de dominio, `app/Events/`) — se dispara desde
  `Shipment::booted()` en `updated`, solo si `wasChanged('status')` (no en cada guardado).
- `SendShipmentStatusNotification` (`ShouldQueue`) — lo escucha, y llama
  `$shipment->courier?->notify(...)`. Sin registrar nada a mano: **Laravel 11+ auto-descubre**
  los listeners en `app/Listeners` por el type-hint de `handle()`, no hace falta
  `EventServiceProvider` ni `Event::listen()`.
- `ShipmentStatusUpdated` (`Illuminate\Notifications\Notification`, `ShouldQueue`) — mismo dato
  (`shipment_id`, `tracking_number`, estado anterior/nuevo) en 3 canales: `database` (bandeja
  offline-safe para el mensajero, igual que señalaba la revisión técnica), `broadcast` (tiempo
  real vía Reverb si está conectado) y `mail` (respaldo, hoy sobre `MAIL_MAILER=log`).
- Migración de tenant `notifications` (esquema estándar de Laravel: `uuid`, `type`,
  `notifiable_type`/`id`, `data`, `read_at`) — no existía ninguna tabla de notificaciones en
  ningún lado del proyecto todavía.

**Bug real encontrado y corregido**: registré el listener A MANO en `AppServiceProvider::boot()`
(`Event::listen(...)`) sin saber que Laravel 11+ ya lo auto-descubre — quedó **registrado dos
veces**, y cada cambio de estado mandaba la notificación por los 3 canales DOS VECES (confirmado
con `artisan event:list`, que mostraba el listener listado dos veces bajo el mismo evento). Se
sacó el registro manual; `event:list` confirma un solo listener ahora.

**Verificado de punta a punta con datos reales** (sobre la guía demo TRK-1001, dentro de
`tenant_empresa-demo`): cambio de estado real (`picked_up` → `in_transit`) disparó exactamente 1
job de listener y 3 jobs de notificación (uno por canal, confirmado con `queue:work -v`, sin
duplicados esta vez); notificación `database` real en la bandeja del mensajero con el dato
correcto (`{"shipment_id":2,"tracking_number":"TRK-1001","previous_status":"picked_up","status":"in_transit"}`);
correo real en el log con asunto y cuerpo correctos (acentos incluidos, bien codificados en
Quoted-Printable); `broadcast` llegó a Reverb sin error (se levantó Reverb en segundo plano solo
para esta prueba, y se lo volvió a apagar después — sigue sin correr como servicio permanente).
Notificaciones de prueba borradas después.

## Revisión del plan real contra el Sheet (17/11/2026, misma sesión, más tarde)

El usuario aclaró el alcance: "nuestro lado" = rol **Backend** en la pestaña Tareas del Sheet del
proyecto (Claude Docs, `388ie8DGaD5mTfdt4XFQpJ`) — 36 tareas (T01-T75, filtradas por
`Responsable=Backend`), que lideran **Backend API Core + Admin SaaS** pero tocan casi todos los
sprints (S0-S17) como soporte a Frontend. Se leyó la pestaña completa (`readCells` A1:M76) para
tener la lista real, no de memoria.

**Hallazgo real al cruzar contra lo construido**: hasta este punto se habían saltado varias
tareas fundacionales de S0-S1 (T02 linters/commits, T06 CI/CD, T07 Horizon+activitylog, T08
contrato OpenAPI, **T16 auth — sin la cual nada de lo demás tiene sentido de verdad**) para ir
directo a features de S2-S5 (shipments, rates, notificaciones). Decisión del usuario: mantener
Herd nativo + Docker solo para Redis en desarrollo (Docker completo con `docker-compose`, como
pide T03, queda reservado para cuando se lleve esto a un ambiente SIT/UAT real) y seguir con T16
primero, porque bloquea casi todo lo que sigue.

## T16 — Autenticación multi-tenant (Sanctum) + roles (17/11/2026, misma sesión, más tarde)

**Corrección real antes de programar nada**: el modelo de roles que yo había puesto de
placeholder (`admin`/`courier`) estaba mal. Se releyó el charter (vía el archivo ya guardado de
una lectura anterior en esta sesión) y confirmó: los usuarios de LA EMPRESA (tenant) tienen 5
roles reales — `admin`, `operador` (ventanilla/admisión), `despachador` (bodega/rutas), `cajero`
(arqueo/COD), `mensajero` (app móvil) — y el Admin SaaS tiene sus propios usuarios en una tabla
**separada**, `super_admins` en `central_db` (NO la `users` genérica del scaffold de Laravel, que
el charter nunca usa).

- Migración de tenant `users` corregida al enum real de 5 roles (default `mensajero`). Como ya
  había 1 usuario demo (`Juan Mensajero`, rol viejo `courier`) referenciado por las 3 guías de
  demo, se corrigió a mano por SSH contra el Postgres real (`DROP`/`ADD CONSTRAINT` + `UPDATE` a
  `mensajero`) en vez de perder esos datos con un `migrate:fresh`.
- `laravel/sanctum` instalado. `personal_access_tokens` se migró **en los dos lados**: una copia
  en central (tokens de `super_admins`) y otra en `database/migrations/tenant/` (tokens de los
  `users` de cada empresa) — los tokens de un tenant nunca deben poder autenticar en otro, y al
  vivir en bases de datos físicamente separadas eso queda garantizado solo, sin código extra.
- `App\Models\SuperAdmin` nuevo (central, `HasApiTokens`); `App\Models\User` (tenant) con
  `HasApiTokens` agregado. Guard/provider `super_admin` nuevo en `config/auth.php`.
- `routes/api.php` (central) — login de `super_admins`, protegido por
  `Route::domain(parse_url(config('app.url'), PHP_URL_HOST))` para que **no** matchee en un
  subdominio de tenant (ambos comparten el mismo codebase, se distinguen solo por el Host).
- Bloque `/api/*` nuevo en `routes/tenant.php` — login de usuarios de la empresa, con
  `'api'` (no `'web'`) + `InitializeTenancyByDomain` + `PreventAccessFromCentralDomains`.
- `App\Http\Middleware\EnsureRole` (alias `role:...`) — autorización simple por rol,
  `abort(403)` si el rol del usuario autenticado no está en la lista.

**Verificado de punta a punta con requests HTTP reales** (via `curl --resolve`, no tinker —
tenía sentido probar el pipeline real de ruteo/middleware, no solo la lógica):
- Login central (`super@courier-saas.test`) → token real; password incorrecta → `422`.
- Login tenant con `admin@empresa-demo.test` (rol `admin`) → token; `GET /api/shipments` con ese
  token → `200`.
- Login tenant con `juan@empresa-demo.test` (rol `mensajero`) → token; mismo endpoint →
  **`403`** (el middleware `role:admin,operador,despachador,cajero` lo bloquea correctamente).
- Sin token → `401`.
- **Aislamiento confirmado**: el token del `super_admin` usado contra `/api/shipments` del
  tenant → `401` (no existe en la BD del tenant, los guards nunca se cruzan).
- Un `POST /api/login` de tenant mandado al dominio central (`courier-saas.test`) lo resuelve el
  login central, no el de tenant (confirma que el `Route::domain()` prioriza bien).

## T06 — CI/CD (17/11/2026, misma sesión, más tarde)

El usuario eligió esta, de las fundacionales pendientes, aunque T06 normalmente va después de
T02/T26 (algo que lintear/testear primero) — se hizo igual con lo que ya hay (Pint ya viene con
Laravel, y los 2 tests de ejemplo del scaffold).

- `.github/workflows/ci.yml` (GitHub Actions, dispara en push/PR a `main`): PHP 8.3 (el mínimo
  real del `composer.json`, no el 8.4 de Herd — así CI valida contra el piso, no contra lo que da
  la casualidad de tener instalado en esta máquina), Node 22, `composer install`, **Pint** (lint),
  `npm run build`, y `php artisan test` contra **sqlite en memoria** (lo que ya trae
  `phpunit.xml` por default, no se tocó).
- **Antes de subirlo, se corrió todo localmente** para no descubrir sorpresas en GitHub: `pint
  --test` encontró 5 archivos con problemas de estilo reales — **ninguno escrito por mí en esta
  sesión**, todos venían de scaffolding (`TenancyServiceProvider`, `config/tenancy.php`, las 2
  migraciones de `tenants`/`domains` que trae `stancl/tenancy`, y `bootstrap/app.php` después de
  mis propios cambios ahí). Corregido con `pint` (auto-fix, sin tocar lógica — solo orden de
  imports e indentación) y confirmado `pint --test` en verde después. `npm run build` y
  `php artisan test` (2/2) también verificados en verde contra el mismo entorno que usará CI.
  Re-confirmado que la app real sigue funcionando después del auto-fix (`curl` a `/` central y
  `/shipments` del tenant, ambos `200`).

**Decisión de alcance, no un olvido**: el CI de hoy es **lint + test + build**, sin step de
"deploy a staging" (la otra mitad de lo que pide T06) — no existe todavía un ambiente de
staging/SIT real a donde desplegar (el Postgres remoto de 192.168.0.12 es de desarrollo
compartido con el LMS, no un staging formal). Se agrega ese step cuando exista un destino real.

**Riesgo real ya anotado para cuando lleguen tests de negocio (T26)**: el `DB_CONNECTION=sqlite`
que usa el CI hoy (y que ya traía `phpunit.xml` por default) alcanza para los 2 tests de ejemplo,
pero **no vale para nada que corra una migración de tenant** — esas usan `geography`/PostGIS y
`CREATE EXTENSION postgis`, que sqlite no tiene. Cuando se escriban tests reales de shipments/
rates/settlements, el job de CI va a necesitar un servicio Postgres con PostGIS (ej. la imagen
`postgis/postgis` como `services:` en el workflow), no sqlite.

## T26 — Tests reales (17/11/2026, misma sesión, más tarde)

Sin Pest (no estaba instalado) — se quedó en PHPUnit normal, que ya estaba configurado y
pasando; el nombre de la tarea en el Sheet acepta cualquiera de los dos ("Pest/PHPUnit").

- **`central_db_testing` nueva** en el mismo Postgres remoto, con PostGIS habilitado — dedicada
  a tests, separada de `central_db` (la real) y de `lms`/`lms_testing`. `phpunit.xml` apunta ahí
  (antes apuntaba a sqlite en memoria, el default del scaffold).
- **`tests/Concerns/CreatesTenants.php`** (trait) — crea/borra tenants REALES (BD de Postgres de
  verdad cada uno, vía `stancl/tenancy`, nada de mocks) y los registra para borrarlos en
  `tearDown()`, para no acumular BDs huérfanas en el Postgres compartido con el LMS.
- 4 archivos de test nuevos: `TenantIsolationTest` (el riesgo **R06** del plan, "fuga de datos
  entre tenants" — 2 tenants reales, confirma que un shipment de uno no se ve desde el otro, y
  que borrar un tenant borra su BD de Postgres de verdad), `AuthTest` (T16: login central y de
  tenant, bloqueo por rol, aislamiento de tokens entre guards), `RateResolutionTest` (los 3 casos
  de tarifa que se habían verificado a mano), `ShipmentNotificationTest` (regresión específica
  del bug del listener duplicado que se encontró y corrigió antes en esta misma sesión).

**3 bugs reales encontrados escribiendo estos tests** (ninguno visible hasta correrlos contra
infraestructura real):
1. `RefreshDatabase`/`DatabaseTransactions` son **incompatibles** con crear tenants reales:
   envuelven cada test en una transacción, y Postgres no permite `CREATE DATABASE` dentro de una
   transacción (`SQLSTATE[25001]`). Se sacaron esos traits; `central_db_testing` se migra una
   sola vez fuera del test runner, no por test.
2. **Bug de testing, no de la app**: el guard `auth:sanctum` cachea el usuario resuelto en la
   instancia de guard dentro del mismo proceso — loguearse como 2 usuarios distintos con tokens
   Bearer reales en el mismo método de test hacía que el segundo request siguiera resolviendo al
   primero (`/api/me` devolvía el admin usando el token del mensajero). En producción nunca pasa
   (cada request real es un proceso PHP nuevo). Se soluciona con `Auth::forgetGuards()` entre
   requests de usuarios distintos. De paso: `InitializeTenancyByDomain` tampoco se "deshace" solo
   entre requests simuladas — hay que llamar `tenancy()->end()` a mano después de pegarle a un
   endpoint de tenant si el test sigue hablando con central después.
3. **Bug real de la app** (no solo de los tests): `Shipment::create()` sin `status` explícito
   dejaba el atributo en `null` en memoria (Eloquent no se entera de los `default()` de la
   migración) — el primer `update(['status' => ...])` reventaba `ShipmentStatusChanged::dispatch()`
   porque `getOriginal('status')` era `null` en vez de `'pending'`. No se notó antes porque todo
   el seed/demo de esta sesión siempre pasó `status` a mano. Corregido con `protected $attributes`
   en el modelo, que replica los defaults reales de la columna.
- **CI actualizado**: `.github/workflows/ci.yml` ahora levanta un servicio `postgis/postgis:16-3.4`
  (no sqlite — las migraciones de tenant lo necesitan) y pisa el `DB_HOST`/etc. de `phpunit.xml`
  vía `env:` del step (PHPUnit no sobreescribe una variable de entorno que ya existe, por eso el
  valor del `.xml` sigue sirviendo como default local sin tocar nada para que CI apunte a su
  propio Postgres efímero en vez del compartido de 192.168.0.12).
- **Verificado**: suite completa, `9 tests, 29 assertions, OK` corriendo contra Postgres real;
  confirmado sin BDs de tenant de prueba huérfanas después (`tenant_test-*` = 0 filas); la app
  real (demo `empresa-demo`) sigue funcionando después de los fixes (`200` en `/shipments`).

## T02 — Linters + Conventional Commits con hooks reales (18/11/2026)

- **ESLint** (`eslint.config.js`, flat config — la version instalada es v10, ya no soporta
  `.eslintrc`) sobre `resources/js/**/*.js`. Nada que corregir, los 2 archivos (`app.js`,
  `echo.js`) ya estaban limpios. Script `npm run lint`.
- **Husky + commitlint** (`@commitlint/config-conventional`) para que Conventional Commits sea
  una regla real, no solo una convención escrita — `.husky/commit-msg` corre `commitlint` contra
  cada mensaje; `.husky/pre-commit` corre Pint + ESLint. Probado de punta a punta con un commit
  real: un mensaje sin formato lo rechazó (`type may not be empty`), uno `feat: ...` pasó.
- **Bug real de entorno encontrado probando el hook** (mismo problema de fondo que ya pasó con
  Reverb/puerto 8080 y con `reverb:install`): `vendor/bin/pint` dentro del hook usaba el PHP
  global de esta máquina (XAMPP, 8.2 — no cumple el `^8.3` de `composer.json`), no el 8.4 de Herd,
  porque git hooks corren por Git Bash y resuelven `php` por PATH, no por cómo Herd sirve el
  sitio. `.husky/pre-commit` ahora apunta directo a
  `$HOME/.config/herd/bin/php84.bat` si existe (con *fallback* a `vendor/bin/pint` tal cual si no
  — para que no rompa en otra máquina/CI donde el PHP del PATH ya sea el correcto). Ojo con `-x`
  para chequear el binario: los `.bat` no marcan el bit ejecutable en Git Bash, hubo que usar
  `-f` (existencia del archivo) en su lugar.
- **CI**: se agregó el step de ESLint (`npm run lint`) y uno de `commitlint` que solo corre en
  pull requests (`--from base.sha --to head.sha`, lintea los commits del PR) — en push directo a
  `main` no aplica, no hay un rango sensato que revisar ahí.
- **No hecho (fuera de alcance de lo que se puede hacer sin `gh`/token)**: "reglas de rama" que
  pide el criterio de aceptación de T02 (branch protection en GitHub: requerir que pase el CI
  antes de mergear, etc.) — es una configuración del repo en GitHub, no algo que se pueda setear
  por git/CLI sin acceso a la API de GitHub. Queda pendiente, a configurar a mano desde
  Settings → Branches del repo, o pedírmelo con un token si se quiere automatizar.
- **Vulnerabilidad de npm preexistente, no de esta tanda**: `npm audit` reporta 6 altas, todas el
  mismo ReDoS en `picomatch` (vía `vite-plugin-full-reload`/`tinyglobby`, dependencias de Vite) —
  ya estaba desde el scaffold inicial de Laravel, es de build-time (no llega a producción), y el
  fix sugerido (`--force`) *bajaría* la versión de Vite. No se tocó.

## T07 — activitylog en Shipment/Settlement/Rate/User (18/11/2026)

**Horizon quedó fuera de esta tanda, decisión explícita del usuario**: `laravel/horizon`
requiere las extensiones `pcntl`/`posix`, exclusivas de Unix — no existen en ningún PHP de
Windows (ni XAMPP ni Herd), composer se niega a instalarlo. No es una limitación de esta
máquina en particular, es la plataforma. Se deja para cuando haya un ambiente Linux real
(Docker o el SIT/UAT); mientras tanto sigue `queue:work` a mano para desarrollo, como ya se
venía usando.

- `spatie/laravel-activitylog` instalado. Igual que con `personal_access_tokens`/`notifications`:
  la tabla `activity_log` se migró **en los dos lados** (central y
  `database/migrations/tenant/`), porque `Shipment`/`Settlement`/`Rate`/`User` viven en el
  tenant — la auditoría de cada empresa queda aislada en su propia BD, igual que el resto de sus
  datos.
- `LogsActivity` + `getActivitylogOptions()` (`logFillable()->logOnlyDirty()->dontLogEmptyChanges()`)
  en los 4 modelos que pide T07/T23. En `User` además `logExcept(['password'])` — nunca se
  audita el valor de la contraseña (ni hasheada), alcanza con que quede el evento de que cambió.
- **Bug real al escribir esto, de versión de API, no de lógica**: el namespace que yo conocía
  (`Spatie\Activitylog\Traits\LogsActivity`, `Spatie\Activitylog\LogOptions`) es de una versión
  vieja del paquete — la v5.1 instalada los movió a `Spatie\Activitylog\Models\Concerns\LogsActivity`
  y `Spatie\Activitylog\Support\LogOptions`. También `dontSubmitEmptyLogs()` ya no existe, el
  método real es `dontLogEmptyChanges()`. Se verificó leyendo el código fuente del paquete
  instalado en vez de confiar en memoria.
- **Verificado con datos reales** dentro de `tenant_empresa-demo`: crear una `Rate` → log
  `created`; cambiarle el precio (8→10) → log `updated` con `old`/`attributes` correctos; cambiar
  el estado de un `Shipment` real (TRK-1001) → log `updated` con el estado anterior/nuevo;
  renombrar un `User` → log `updated`. 4 registros reales confirmados en `activity_log`, borrados
  después junto con los datos de prueba que los generaron.

## T08 — Contrato OpenAPI (scramble) + mock server (18/11/2026)

- `dedoc/scramble` instalado. **2 contratos separados, no uno** (decisión real tomada acá, no en
  el Sheet): central (`super_admins`, Admin SaaS) y tenant (empresa courier) comparten el mismo
  path literal (`/api/login`, etc — se distinguen solo por dominio), así que Scramble los
  mezclaba en un solo `/login` ambiguo. Se nombraron las rutas (`central.*` en `routes/api.php`,
  `tenant.*` en `routes/tenant.php`) y se registraron 2 `GeneratorConfig` en
  `AppServiceProvider::configureApiDocs()`, cada uno filtrando por ese prefijo de nombre:
  - Tenant (`/docs/api`, el default): `/login`, `/logout`, `/me`, `/shipments`.
  - Admin SaaS (`/docs/admin-saas`, registrado con `Scramble::registerApi()`): `/login`,
    `/logout`, `/me` de `super_admins`.
- **Bug real encontrado**: el `/login` del tenant documentaba `user` como objeto genérico sin
  propiedades (`additionalProperties: {}`), mientras el de `super_admins` sí salía detallado —
  mismo patrón de código (`$model->only([...])`) en los dos controllers. Causa real: `User` usa
  el atributo PHP `#[Fillable(...)]` (sintaxis moderna de Laravel 12+) en vez del
  `protected $fillable = [...]` clásico que usan `Shipment`/`Settlement`/`Rate`/`SuperAdmin` —
  Scramble no sabe leer el atributo. Corregido con un docblock `@property` en la clase (sin
  volver al estilo viejo), confirmado con el schema completo después.
- **Otro hallazgo real, documentado, no corregido**: `scramble:export` corre por default contra
  la conexión central — al exportar el contrato del tenant tira un warning real
  ("`table shipments does not exist`") porque esa tabla vive solo en cada BD de tenant, no en
  `central_db`. No bloquea el export (sale con el warning nomás, gracias al docblock de arriba
  que ya cubre lo esencial), pero si en el futuro hace falta que Scramble lea columnas reales de
  un modelo de tenant, va a necesitar correr dentro de `tenancy()->initialize()`.
- **Mock server real**: `@stoplight/prism-cli` (nuevo devDependency) sirviendo los 2 contratos
  exportados a `storage/openapi/*.json` (`npm run mock:tenant` puerto 4010,
  `npm run mock:admin-saas` puerto 4011; `composer run openapi:export` regenera los JSON).
  **Verificado de punta a punta**: `POST /login` contra el mock devolvió
  `{"user":{"id":0,"name":"string","email":"string","role":"string"},"token":"string"}` — la
  forma real del contrato, no un placeholder genérico — confirmando que el fix del bug de arriba
  mejora directamente la calidad del mock, no es solo cosmético.
- Vulnerabilidades de npm nuevas (17, antes 6) vienen de `@stoplight/prism-cli` y su propio
  árbol de dependencias — herramienta de dev, no se empaqueta con la app. No se tocaron.

## T17 — Motor de tarifas real (Strategy pattern completo) (18/11/2026)

El charter pide 4 estrategias ("peso volumétrico, anillos/zonas urbanas, rutas
interdepartamentales, tarifas planas por comercio") — hasta ahora solo existía zona. Se armó
`app/Support/Rates/` con las 4, más un `RateResolver` que las prueba en orden de prioridad real
de negocio: **plana por comercio** (un precio pactado pisa cualquier otra regla) →
**interdepartamental** (cruza de departamento, por peso) → **volumétrica** (paquete grande, el
mayor entre peso real y volumétrico) → **zona** (el default, lo que ya había).

- Migración nueva en `rates` (`type`, `merchant_code`, `price_per_kg`, `volumetric_divisor`;
  `origin_city`/`destination_city`/`price` pasan a nullable — una tarifa `flat` no tiene ruta, una
  `volumetric` no tiene `price`, solo `price_per_kg`) y en `shipments` (`weight_kg`,
  `length_cm`/`width_cm`/`height_cm`, `merchant_code`, `origin_department`/`destination_department`
  — lo que distingue una ruta interdepartamental de una local es el **departamento**, no la
  ciudad: Santa Cruz→Montero es local aunque sean ciudades distintas).
- **Bug real encontrado en la migración**: `price` era `NOT NULL` desde el día 1 — al intentar
  crear una tarifa `interdepartamental` (que no usa `price`, usa `price_per_kg`) la tabla la
  rechazaba. Se hizo `ALTER COLUMN price DROP NOT NULL` junto con el resto.
- `merchant_code` es texto libre por ahora — todavía no existe un modelo `Comercio` real (eso es
  la WebAPP de Fase 7, T62/T66); esto deja el engranaje de la tarifa plana listo para cuando
  exista, sin bloquear el motor de tarifas hasta entonces.
- **Hallazgo real de depuración, no un bug de la app**: durante la verificación manual, agregar
  queries de diagnóstico propias (`DB::select()` manual con el mismo SQL/bindings, para confirmar
  qué devolvía la base) dentro de `calculate()` dejó la conexión en un estado que hacía fallar la
  consulta real INMEDIATAMENTE DESPUÉS, en el mismo request — confundiendo la depuración (parecía
  que el motor de tarifas no encontraba la tarifa interdepartamental, cuando en realidad era mi
  propio código de diagnóstico interfiriendo). Confirmado sacando esas queries extra: el código
  real nunca tuvo el bug, pasó 3 corridas seguidas limpio. Documentado para no repetir el mismo
  susto en una futura sesión de depuración contra este mismo Postgres remoto.
- 3 tests nuevos agregados a `RateResolutionTest` (interdepartamental con mínimo de 1kg,
  volumétrico en ambos sentidos — gana el real, gana el volumétrico —, y el de prioridad: una
  tarifa plana pisa una ruta interdepartamental de 100kg que de otra forma saldría carísima).
  Suite completa: **12 tests, 35 assertions, OK**.

## T18 — CreateShipmentAction + shipment_events (18/11/2026)

Lo que pide el plan: "Guías: CreateShipmentAction, estados, tracking_code y shipment_events".

- `app/Actions/CreateShipmentAction.php` — punto de entrada único para crear una guía, pensado
  para que lo invoquen por igual el Admin Courier (Blade/Livewire, todavía no construido) y esta
  API, sin duplicar lógica (Domain Actions compartidas, tal cual lo pide el charter).
  `shipping_fee` (motor de tarifas, T17) y el primer `shipment_event` los sigue poniendo el
  modelo (`Shipment::booted()`) — son invariantes que tienen que valer sin importar quién llame
  a esto, no algo que dependa de pasar por la Action.
- `tracking_number` ahora se **genera solo** si no se pasa explícito (`GU` + 8 caracteres al
  azar, mismo patrón de loop-hasta-que-sea-único que ya se usa en otros proyectos del usuario
  para códigos promocionales) — antes había que pasarlo a mano siempre.
- `shipment_events` (tabla de tenant nueva, append-only, sin `updated_at`) — historial real de
  la guía: un registro por cada estado por el que pasa, con quién lo causó
  (`caused_by_user_id`, resuelto de `Auth::id()`) y cuándo. Más específico que el `activity_log`
  genérico de T07 (ese audita cambios de cualquier atributo; esto es la línea de tiempo que
  vería un cliente/comercio rastreando su envío). `Shipment::created()` registra el primero
  ("Guía creada"); `Shipment::updated()` agrega uno más por cada cambio de `status`, además de
  seguir disparando la notificación (T20) — ambos conviven en el mismo hook.
- 2 endpoints nuevos: `POST /api/shipments` (crear guía — rol `admin`/`operador`, ventanilla)
  y `GET /api/shipments/{shipment}/events` (historial — mismos roles que pueden ver el listado).
  El contrato OpenAPI (T08) se regeneró solo al correr `composer run openapi:export`, sin tocar
  nada a mano — confirma que el flujo que armamos en T08 funciona para endpoints agregados
  después, no solo para los que existían en ese momento.
- **Verificado con requests HTTP reales** (no solo tinker): login real → `POST /shipments` sin
  `tracking_number` → generado solo (`GUZ2SPEZJA`); `GET /shipments/{id}/events` → 1 evento con
  `caused_by: {"name": "Admin Empresa"}` (el usuario real autenticado, no un valor hardcodeado);
  mensajero intentando `POST /shipments` → `403` (mismo middleware de rol que ya existía).
  Cambio de estado por tinker después → el historial pasa a 2 eventos.
- 2 tests nuevos (`CreateShipmentActionTest`): generación de `tracking_number` único + primer
  evento, y que 3 cambios de estado seguidos dejan exactamente 3 eventos con el usuario real
  (`actingAs` + `Auth::id()`, no asumido). Suite completa: **14 tests, 45 assertions, OK**.

## T19 — Manifiestos interdepartamentales y bodega (18/11/2026)

- `manifests` (tenant, nueva) + `shipments.manifest_id` (FK nullable, mismo patrón que
  `settlement_id`). Ciclo de vida: `open` (en bodega, acumulando guías) → `in_transit`
  (despachado) → `delivered` (llegó a la bodega de destino). **A propósito** "llegar a la bodega
  de destino" NO es lo mismo que "entregarse al destinatario final" (eso es despacho
  local/última milla, fuera de este alcance) — `ReceiveManifestAction` no toca el `status` de
  las guías, solo el del manifiesto.
- 4 Actions: `CreateManifestAction` (genera `code` único, `MF` + 8 al azar, mismo patrón que
  `tracking_number`), `AddShipmentToManifestAction` (valida que la ruta de la guía coincida con
  la del manifiesto y que no esté ya en otro manifiesto abierto), `DispatchManifestAction`
  (exige al menos 1 guía, y pasa cada una a `in_transit` **una por una** — no un `UPDATE` masivo
  — para que el hook de `Shipment` siga registrando el `shipment_event` y la notificación de
  cada guía, T18/T20), `ReceiveManifestAction`.
- 6 endpoints nuevos bajo `/api/manifests`, reservados a `admin`/`despachador` (el rol que el
  charter describe específicamente para bodega/rutas).
- **Bug real encontrado escribiendo los tests** (no en la funcionalidad, en la higiene de los
  tests): los 3 tests nuevos no llamaban `tenancy()->end()` antes de terminar —a diferencia de
  los tests anteriores— y Postgres no deja `DROP DATABASE` con una conexión todavía abierta
  (`SQLSTATE[55006]: Object in use`), así que `tearDown()` fallaba intentando limpiar el tenant
  de prueba. Corregido moviendo `tenancy()->end()` al propio `tearDown()` de este archivo (se
  ejecuta siempre, pase o no la aserción), en vez de depender de que cada test se acuerde.
- **Verificado de punta a punta con Actions reales** (no HTTP esta vez, dado que son 6
  operaciones encadenadas — se verificó la lógica real directamente): manifiesto creado vacío;
  2 guías interdepartamentales agregadas; una guía con ruta distinta **rechazada**
  correctamente; despacho pasa ambas guías a `in_transit` (una tercera guía nunca agregada queda
  intacta en `pending`); un segundo intento de despacho **rechazado**; recepción marca
  `delivered` en el manifiesto **sin tocar** el `status` de las guías. 3 tests nuevos. Suite
  completa: **17 tests, 57 assertions, OK**.

## T22 — Liquidaciones COD (18/11/2026)

- `CreateSettlementAction`: dado un mensajero + período, junta sus guías COD **entregadas** y
  **todavía sin liquidar** (`settlement_id` nulo), suma `cod_amount`, crea el `Settlement` y
  marca cada guía con ese `settlement_id` — una por una (no un `UPDATE` masivo), mismo criterio
  que `DispatchManifestAction`, para que `activitylog` (T07) audite el cambio en cada guía.
  Si no queda nada por liquidar en el período, rechaza en vez de crear un settlement vacío.
- `ApproveSettlementAction`: separado a propósito de crear la liquidación — es el "aprobador"
  del criterio de aceptación, restringido a `admin` (el cajero cierra, el admin aprueba —
  separación de funciones / prevención de fraude interno, mismo criterio que el charter ya
  pedía para cambios de tarifa). Rechaza re-aprobar una liquidación ya `reconciled`.
- **Bug real encontrado durante la verificación — mismo patrón que T26 pero en otro modelo**:
  `Settlement` no tenía el default de `status` en memoria (`protected $attributes`) — al
  crearse sin pasar `status` explícito, quedaba `null` en el objeto PHP aunque la BD le ponga
  `pending` por default. `ApproveSettlementAction` comparaba `status !== 'pending'` y rechazaba
  la **primera** aprobación real pensando que ya estaba aprobada. Corregido igual que en
  `Shipment`/`Rate`/`Manifest` — este bug ya debería estar cubierto en cualquier modelo nuevo
  que tenga una columna con `default()` a nivel de BD, vale la pena revisarlo de entrada la
  próxima vez en lugar de encontrarlo de nuevo en runtime.
- **Alcance explícito**: esto es "cierre por repartidor" solamente — "pago a comercios" (lo que
  pide el criterio de T22 además) queda fuera, porque no existe todavía un modelo `Comercio`
  real para calcular ese reparto (mismo límite que `merchant_code` en T17).
- 3 endpoints bajo `/api/settlements` (crear/ver = `admin`/`cajero`, aprobar = solo `admin`).
- **Verificado de punta a punta**: 3 guías COD entregadas de un mensajero real (Bs 50+75+30) →
  settlement con `total_collected=155.00`; una guía NO entregada del mismo mensajero queda sin
  tocar; un segundo intento de liquidar el mismo período **rechazado** (nada queda pendiente);
  aprobar registra `reconciled_by`/`reconciled_at` reales; re-aprobar **rechazado**. 2 tests
  nuevos. Suite completa: **19 tests, 66 assertions, OK**.

## T23 — GET /audit-logs (18/11/2026)

- `AuditLogController@index` — lee directo la tabla `activity_log` que T07 ya venía llenando
  (nada nuevo que registrar, solo faltaba cómo leerlo). Filtrable por `entidad` (alias corto —
  `shipment`/`settlement`/`rate`/`user` — en vez de pedir el FQCN completo de la clase),
  `causer_id` y rango de fechas (`desde`/`hasta`), paginado.
- **Exclusivo `admin`** — el charter dice "admin/supervisor" para esto; no existe un rol
  `supervisor` en nuestro modelo de 5 roles (T16: admin, operador, despachador, cajero,
  mensajero), así que queda solo `admin`.
- La respuesta de cada fila ya trae `cambios.old` vs `cambios.attributes` — exactamente lo que
  pedía el charter ("Tarifa anterior vs. nueva, prevención de fraude interno"), sin transformar
  nada más allá de lo que `activitylog` ya guarda.
- **Verificado con requests HTTP reales**: se creó y modificó una tarifa real (Bs 20→25) como
  admin, y `GET /api/audit-logs?entidad=rate` mostró el evento `updated` con
  `old.price=20.00`/`attributes.price=25.00` y el causante real (`"Admin Empresa"`); un usuario
  sin rol `admin` pidiendo el mismo endpoint → `403`. 1 test nuevo. Suite completa: **20 tests,
  72 assertions, OK**.

## T52 — Endpoints públicos: cotizador y tracking (18/11/2026)

- `PublicController@quote` / `@tracking` — las dos únicas rutas de todo `routes/tenant.php` que
  **no** llevan `auth:sanctum`, pensadas para que la landing/WebAPP coticen y rastreen una guía
  sin necesitar una cuenta. Siguen resolviendo el tenant igual (`InitializeTenancyByDomain` +
  `PreventAccessFromCentralDomains`), solo cambia la autenticación.
- `quote` construye un `Shipment` **sin guardar** (`new Shipment($data)`) y lo pasa por el mismo
  `RateResolver` real de T17 — cero envíos fantasma creados solo por cotizar. Confirmado con un
  test dedicado (`test_cotizar_no_crea_ningun_envio`) y con `new Shipment(...)` no disparando los
  hooks de `booted()` (`creating`/`created` solo corren con `save()`/`create()` real).
- `tracking` devuelve un subconjunto deliberadamente angosto: `tracking_number`, `status`,
  ciudades, `recipient_name` y el historial (`status`+`created_at` únicamente) — sin teléfonos,
  sin direcciones completas, sin quién causó cada evento (staff interno). Verificado con
  aserciones negativas en el test (`assertArrayNotHasKey` sobre `sender_phone`/
  `recipient_phone`/`recipient_address`).
- **Rate limiting real** (lo que pide el charter entre paréntesis para T52): `throttle:30,1` en
  el grupo de rutas públicas — confirmado con 35 requests reales contra el tenant demo: las
  primeras ~26 en `200`, el resto en `429` (el corte exacto depende de cuota ya consumida por
  pruebas previas en el mismo minuto, pero el 429 real se ve). Test dedicado también dispara 31
  requests reales y confirma el request 31 en `429`.
- **"Contacto" queda explícitamente fuera de esta tanda** — el charter lo menciona junto a
  cotizador/tracking en T52, pero no define un destino real para ese mensaje (¿correo a quién?
  ¿se guarda en una tabla? ¿dispara una notificación a algún rol?). Implementarlo a ciegas
  hubiera significado inventar ese flujo sin que nadie lo haya pedido — queda pendiente de
  decisión explícita antes de construirlo.
- **Verificado con requests HTTP reales** contra `empresa-demo.courier-saas.test`: una tarifa de
  zona real (Bs 15, Santa Cruz→Santa Cruz) y un envío real con cambio de estado
  (`pending`→`in_transit`, 2 eventos de historial) — cotización con/sin tarifa configurada, 422
  por campo faltante, tracking real con el historial completo, tracking inexistente en `404`.
  Datos de prueba borrados del tenant demo después de verificar. 4 tests nuevos. Suite completa:
  **24 tests, 121 assertions, OK**.

## T04 — Comando para crear tenants de prueba (18/11/2026)

- `tenants:crear-prueba {id} {--dominio=}` — hasta ahora, crear un tenant real
  era a mano por tinker (`Tenant::create(...)` + `$tenant->domains()->create(...)`,
  lo mismo que hace `tests/Concerns/CreatesTenants.php`); este comando es ese
  mismo camino real, para QA/desarrollo, no para onboarding de un cliente
  pagando (eso es T39 — subdominio SSL, admin inicial).
- Validaciones en el propio comando (frontera del sistema, nada que la BD no
  fuera a rechazar de todos modos, pero con un mensaje legible): formato del
  id (minúsculas/números/guiones), id duplicado, dominio ya usado por otro
  tenant.
- **No reinventa nada**: `Tenant::create()` ya dispara `TenantCreated` →
  `CreateDatabase` + `MigrateDatabase` (ver `TenancyServiceProvider::events()`),
  así que el comando delega toda la creación/migración real de la BD al mismo
  pipeline que ya usa cualquier alta de tenant.
- **Verificado de punta a punta contra el Postgres remoto real**: corrida real
  del comando, confirmado por SSH que `tenant_<id>` existe, con las 12 tablas
  migradas y PostGIS habilitado. Las 3 validaciones negativas probadas con
  requests de CLI reales (no solo en el test). 4 tests nuevos. Suite completa:
  **28 tests, 136 assertions, OK**.

## T20 — notification_logs + matriz de disparo del charter (18/11/2026)

Se leyó el charter real (Claude Docs) para esto, no de memoria: trae el esquema exacto de
`notification_logs` y una tabla "Evento | database | broadcast | mail" fila por fila. Lo ya
construido antes de este punto (`ShipmentStatusChanged` → los 3 canales siempre) no respetaba esa
selectividad, y faltaba el log en sí.

- **`notification_logs`** (tenant) — esquema literal del charter (`channel`, `recipient`,
  `status`, `error_message`), salvo `shipment_id` nullable (el charter no contemplaba una
  notificación que no es sobre una guía, como la liquidación aprobada). Canal `webhook` que el
  charter lista junto a los otros 3 queda afuera -- es para integraciones de comercio (T62/T67),
  sin modelo `Comercio` real todavía.
- **Genérico, no por notificación**: `LogNotificationSent`/`LogNotificationFailed` escuchan los
  eventos que Laravel YA dispara (`NotificationSent`/`NotificationFailed`) por cada canal de
  cualquier notificación — cubre automáticamente `ShipmentStatusUpdated` y las 3 nuevas de abajo
  sin que ninguna tenga que acordarse de loguearse.
- **3 huecos reales de la matriz, cubiertos con eventos de dominio nuevos** (lo que se podía
  construir con datos que YA existen, sin inventar nada):
  - "Nueva guía creada" → `ShipmentCreated` → `NewShipmentNotification` a todos los
    `despachador` (database+broadcast). **Sin mail**: la matriz pide un "comprobante al
    remitente", pero `shipments` solo guarda nombre/teléfono/dirección del remitente para
    imprimir en la guía (T18) — no hay un email real a dónde mandarlo.
  - "Ruta asignada a mensajero" → `ShipmentCourierAssigned` (dispara cuando `courier_id` cambia
    en un `update()`, no en la creación) → `ShipmentCourierAssignedNotification` al mensajero
    (database+broadcast, sin mail, tal cual la matriz).
  - "Liquidación COD aprobada" → `SettlementApproved` (en `ApproveSettlementAction`) →
    `SettlementApprovedNotification` (los 3 canales). La matriz dice "comercio" como
    destinatario; se adaptó al mensajero real (no existe un modelo `Comercio`, mismo límite que
    `merchant_code` en T17/T22).
  - `ShipmentStatusUpdated::via()` deja de ser fijo (`['database','broadcast','mail']` siempre) y
    pasa a depender del estado: `in_transit` → sin database (ya la tiene por la asignación de
    ruta); `delivered`/`failed`/`cancelled` → los 3.
- **Bug real encontrado con infraestructura real, no con los tests** (`BROADCAST_CONNECTION=null`
  y `MAIL_MAILER=array` en `phpunit.xml`, así que esto nunca se iba a ver corriendo solo la
  suite): con `LogNotificationFailed` como `ShouldQueue` y Reverb real apagado, la excepción de
  Guzzle de la falla de broadcast no es serializable (`Serialization of 'Closure' is not
  allowed`) al intentar encolar el propio listener de logging. Fix: **ninguno de los 2 listeners
  de logging es `ShouldQueue`** — loguear corre inline, en el mismo proceso que ya está
  manejando el envío, sin volver a serializar nada.
- **Límite real encontrado y documentado, no resuelto**: para el canal `broadcast`,
  `NotificationSent` se dispara en cuanto Laravel **encola** el evento `BroadcastNotificationCreated`
  interno, no cuando Reverb de verdad lo recibe — confirmado con Reverb real apagado: `queue:work -v`
  mostró el job `BroadcastNotificationCreated` en `FAIL` (cURL "Failed to connect to
  localhost:8081"), pero `notification_logs` igual registró ese canal como `sent`. `database` y
  `mail` sí reportan éxito/error reales (corren inline dentro del mismo job de la notificación).
  Para que `broadcast` refleje la entrega real haría falta escuchar `Illuminate\Queue\Events\JobFailed`
  del job `BroadcastNotificationCreated` específicamente — queda pendiente, no se hizo en esta
  tanda.
- **Lección de limpieza**: un tinker/`Tenant::find()` sin el env de testing apunta a `central_db`
  real, no a `central_db_testing` que usa `phpunit.xml` — para borrar un tenant huérfano que dejó
  un test, hay que repetir el comando con `DB_DATABASE=central_db_testing` por delante, si no
  parece "borrado" pero el tenant sigue vivo para la próxima corrida de tests.
- **Verificado de punta a punta contra Reverb real (apagado) y Redis real**, paso a paso con
  `queue:work -v` entre cada paso (no de un tirón): guía creada → despachador real notificado
  (database+broadcast, log `sent` ambos); asignación de mensajero → mensajero notificado
  (database+broadcast, sin mail); cambio a `in_transit` → sin fila `database` nueva en el log;
  cambio a `delivered` → sí vuelve a haber fila `database`, más `mail` real (`MAIL_MAILER=log`
  real, no de test); liquidación aprobada real → mensajero notificado en los 3 canales,
  `notification_logs` con `shipment_id=null` correctamente. Datos de prueba borrados del tenant
  demo después; cola de Redis confirmada vacía. 4 tests nuevos (+1 test viejo corregido para la
  nueva selectividad de `ShipmentStatusUpdated`). Suite completa: **32 tests, 151 assertions,
  OK**.

## T05 — Cierre del modelo de datos central/tenant (sección 5 del charter) (18/11/2026)

Se leyó la sección 5 completa del charter real (Claude Docs) para esto, tabla por tabla, no de
memoria.

- **⚠️ Hallazgo importante, NO resuelto en esta tanda**: el charter dice literalmente que un
  **comercio es un `user` con `role=merchant`** en la BD del tenant (sección 5.2, tabla
  `users`), no un modelo `Comercio` separado. Esto contradice la premisa que se venía repitiendo
  desde T17 ("no existe un modelo Comercio real todavía") y que quedó documentada como límite en
  T17/T20/T22 (`merchant_code` como texto libre, "pago a comercios" fuera de alcance de T22,
  "comprobante al remitente" sin mail en T20). Si el usuario confirma que esto es lo que quiere,
  falta: agregar `merchant`/`comercio` al enum de `role` (hoy 5 roles en español:
  admin/operador/despachador/cajero/mensajero), decidir si `merchant_code` pasa a ser
  `merchant_id` (FK a `users`), y revisar `FlatMerchantRateStrategy` (T17),
  `NewShipmentNotification`/`SettlementApprovedNotification` (T20) y `CreateSettlementAction`
  (T22) contra esa decisión. No se tocó nada de esto todavía -- es un cambio de diseño con
  demasiado alcance para decidirlo solo.
- **Bug real encontrado con SQL directo, no con Eloquent**: `stancl/tenancy`'s `VirtualColumn`
  (que usa `Tenant`) mete **todo** menos `id` adentro del JSON `data` salvo que
  `getCustomColumns()` liste explícitamente qué es una columna real. Las columnas nuevas de
  `tenants` (`name`, `slug`, etc.) se veían "funcionar" leyendo por Eloquent
  (`decodeVirtualColumn()` las reconstruye desde `data`), pero la columna real en Postgres
  quedaba `NULL` -- confirmado con `SELECT` crudo por SSH. Fix: `App\Models\Tenant::getCustomColumns()`
  ahora lista las 8 columnas nuevas explícitamente. Sin este override, cualquier columna nueva
  que se agregue a `tenants` en el futuro cae en el mismo problema -- hay que acordarse de
  agregarla también ahí.
- **Central (`central_db`)**: `tenants` gana `name`, `slug` (unique), `custom_domain` (unique),
  `plan_id` (FK), `status` (default `trial`), `branding_config` (jsonb), `sin_credentials` y
  `qr_gateway_config` (ambos con cast `encrypted` -- verificado que en la columna real queda el
  blob cifrado, nunca el texto plano). Tabla nueva `plans` (`App\Models\Plan`). `domains` y
  `super_admins` ya coincidían con el charter, sin cambios.
- **Tenant (`tenant_<id>`)**: `users` gana `phone`/`is_active`; tabla nueva `branches` (con
  `location` PostGIS `geography(point)` en vez de `lat`/`lng` sueltos -- misma convención que
  `origin_point`/`destination_point` de `shipments`, T18); `rates` gana `zone_name`;
  `shipments` gana `branch_id` y `qr_transaction_id`; `shipment_events` gana `pod_photo_url`,
  `signature_url`, `lat`, `lng` (acá SÍ sueltos, a propósito -- es una lectura puntual de GPS
  para el historial, no algo que se consulte por proximidad); `settlements` gana `type` (default
  `driver_closing`) y `total_fees_deducted`/`net_amount`; tabla nueva `invoices`.
- **Deliberadamente esquema-solo, sin lógica nueva**: ninguna de las columnas/tablas de arriba
  tiene todavía código que las use más allá de poder guardarlas/leerlas (`qr_transaction_id`
  espera a T24, `pod_photo_url`/`signature_url`/`lat`/`lng` a T48, `invoices` entera a T25,
  `type`/`total_fees_deducted`/`net_amount` de `settlements` a que alguien pida calcular fees).
  Es a propósito: T05 es "cerrar el modelo de datos", no construir las features que lo usan.
- **Deliberadamente NO agregado**: `min_weight`/`max_weight` de `rates` (el charter describe
  tarifas por franja de peso, pero `ZoneRateStrategy`, T17, no tiene esa lógica -- agregar las
  columnas sin la estrategia que las lea sería esquema muerto) y `batch_uuid` de `activity_log`
  (la versión instalada de `spatie/laravel-activitylog` no lo soporta en absoluto, confirmado
  grepeando el paquete -- sería una columna que nada escribe ni lee nunca).
  `merchant_id`/`payment_method` de `shipments`: ver el hallazgo de arriba.
- **Verificado con infraestructura real**: las 9 migraciones (2 central + 7 tenant) corrieron
  limpio contra `central_db` y el tenant demo real; `Tenant::update()` con los 8 campos nuevos
  confirmado por `SELECT` crudo vía SSH (no solo por Eloquent); relación `plan()` real;
  `Branch`/`Invoice`/`phone`/`is_active` reales en el tenant demo; columna `location` de
  `branches` aceptando un punto PostGIS real (`ST_GeogFromText`) y devolviéndolo con
  `ST_AsText`. Datos de prueba limpiados después (tenant demo quedó con `name`/`slug`/`status`
  reales, sin `custom_domain` de prueba). 2 tests nuevos. Suite completa: **34 tests, 167
  assertions, OK**.

## T21 — Etiquetas PDF térmicas con QR (19/11/2026)

Hecho de forma autónoma (el usuario pidió seguir con el Sheet y avisarle al terminar, sin
chequear cada tarea por `AskUserQuestion`).

- **`GenerateShipmentLabel` (`ShouldQueue`)** -- se dispara desde `Shipment::booted()`'s hook
  `created`, igual patrón que `ShipmentCreated`/`notification_logs` (T18/T20). Genera un PDF
  4x6in (`barryvdh/laravel-dompdf`) con el QR del `tracking_number` (`simplesoftwareio/simple-qrcode`,
  formato SVG -- sin depender de GD/Imagick) y lo guarda en el disco `local` del tenant
  (`labels/{tracking_number}.pdf`, el `FilesystemTenancyBootstrapper` ya lo aísla por tenant).
  `Shipment` gana `label_path`/`label_generated_at` (nullable -- el job corre async, Horizon
  sigue bloqueado en Windows per T07, pero `queue:work` lo procesa igual).
- **Bug real encontrado viendo el PDF generado, no solo el "DONE" del job**: dompdf NO renderiza
  un `<svg>` inline de forma confiable -- el primer PDF generado salía perfecto en todo lo demás
  (texto, layout, tabla) pero **sin el QR**, sin ningún error ni warning. Fix: el QR se embebe
  como `<img src="data:image/svg+xml;base64,...">` en vez de `<svg>` inline (usa
  `dompdf/php-svg-lib`, dependencia real de dompdf) -- confirmado visualmente regenerando el PDF
  y mirándolo.
- **`GET /shipments/{id}/label`** -- mismos roles que ven la guía (`admin`, `operador`,
  `despachador`, `cajero`). `202` mientras el job no corrió todavía (no `404`: la guía existe, el
  PDF está en camino), `200` con `Content-Type: application/pdf` una vez generado.
- **Verificado de punta a punta con infraestructura real**: guía real COD (Bs 85.50,
  Santa Cruz→La Paz) → `queue:work -v` corrió `GenerateShipmentLabel` → `DONE` → PDF real
  descargado y mirado (empieza con `%PDF-1.7`, QR legible, todos los datos correctos). Endpoint
  real por HTTP: `202` antes de drenar la cola, `200` con el PDF después; rol `mensajero` → `403`.
  La password del admin demo se cambió temporalmente para loguear por HTTP y se restauró a
  `password` (la convención real de este tenant, confirmada con el login de `juan@empresa-demo.test`)
  al terminar. 2 tests nuevos. Suite completa: **36 tests, 177 assertions, OK**.
- **Deprecation notice conocido, no es un bug de la app**: `simplesoftwareio/simple-qrcode`
  (y su dependencia `bacon/bacon-qr-code`) emiten warnings de deprecación reales bajo PHP 8.4
  (parámetros nullable implícitos) -- el paquete funciona bien igual, solo ensucia el log; nada
  que corregir del lado de este proyecto.
- **Segundo bug real, de higiene de tests, encontrado corriendo la suite COMPLETA (no solo el
  test nuevo)**: `GenerateShipmentLabel` corre sync en tests (`QUEUE_CONNECTION=sync`), así que
  **cualquier** test de toda la suite que cree un `Shipment` ahora escribe un PDF real en
  `storage/tenant<id>/app/labels/` (vía `FilesystemTenancyBootstrapper`, que aísla el storage por
  tenant) -- y `tests/Concerns/CreatesTenants::cleanupTenants()` solo borraba la BD del tenant,
  nunca ese directorio en disco. Antes de T21 esto no importaba (nada escribía al storage del
  tenant); confirmado con `git status` mostrando ~20 PDFs de otros tests a punto de commitearse.
  Fix en 2 partes: `cleanupTenants()` ahora también `File::deleteDirectory(storage_path("tenant{$id}"))`,
  y `.gitignore` suma `/storage/tenant*/` como defensa aparte. Corriendo la suite completa de
  nuevo, 2 de ~15 carpetas quedaron vacías (no con PDFs, solo el directorio) -- probablemente un
  timing de liberación de archivo en Windows al borrar justo después de escribir; no se investigó
  más porque ya están gitignoreadas, cero riesgo de subirlas por error.

## Corrección al Sheet: Admin SaaS ya no es FilamentPHP (19/11/2026)

El usuario detectó que el charter real (`PMUvkb8pFss9SpTDCsWt1z`) ya no menciona FilamentPHP en
ningún lado -- quedó resuelto por comentarios (`to='claude' answered='true'`) a **"Laravel +
Inertia.js (Vue 3/React)"**, igual para el módulo Admin SaaS que para Admin Courier (Monolito).
El Sheet del proyecto (`11313d74-3ab0-4431-b123-96894afaa2a3`) seguía diciendo "Filament" en 4
celdas, desactualizado respecto al charter. Corregido vía la API de Sheets (`Resumen!B12`,
`Resumen!A30`, `Tareas!B39`, `Cronograma!E9`), revisión 8→9.

**Implicancia real para T38-T42 (Admin SaaS)**: con Filament, Backend podía construir el panel
solo (todo PHP/Livewire por debajo). Con Inertia.js, el panel necesita un frontend JS real (Vue
3 o React) -- ya no es algo que Backend resuelva en soledad sin pisar terreno de Frontend. El
usuario decidió explícitamente **dejar T38 pendiente** por ahora (no arrancarlo con este cambio
de stack todavía sin resolver cómo se reparte el trabajo).

## T45 — Sync offline (Idempotency-Key) + POD + GPS (19/11/2026)

- **`EnsureIdempotency`** (middleware `idempotent`, genérico y reutilizable -- no solo para este
  endpoint, los webhooks de T62/T67 van a necesitar lo mismo) -- guarda la respuesta real ya
  dada por `Idempotency-Key` en `idempotency_keys` (tenant); un reintento con la misma key y los
  mismos datos devuelve la respuesta guardada (`Idempotency-Replayed: true`) sin re-ejecutar
  nada; la misma key con datos **distintos** es `409` (mal uso del cliente, no una repetición
  legítima). Un 5xx no se guarda -- el cliente tiene que poder reintentar de verdad.
- **`POST /shipments/{id}/record-event`** (`RecordShipmentEventAction`) -- lo que la app del
  mensajero manda al recuperar señal: cambio de estado + POD (`pod_photo_url`/`signature_url`) +
  GPS (`lat`/`lng`) + nota, todo en una sola llamada. Un `mensajero` solo puede tocar sus propias
  guías (`courier_id` propio) -- `despachador`/`admin` pueden corregir cualquiera.
- **Dos bugs reales encontrados verificando contra infraestructura real, ninguno lo agarró un
  test hasta probar con datos de verdad**:
  1. **`delivered_at` quedaba `NULL` para siempre** al marcar `delivered` por este endpoint --
     nada lo estampaba fuera de los tests/tinker, que siempre lo pasaban a mano. Como
     `CreateSettlementAction` (T22) filtra liquidaciones por `delivered_at`, una guía entregada
     por este camino real **nunca iba a entrar a ninguna liquidación**. Fix: `Shipment::booted()`
     gana un hook `updating` que estampa `picked_up_at`/`delivered_at` cuando el status cambia a
     esos valores y todavía están vacíos (antes del `UPDATE`, no después -- mismo `UPDATE`, sin
     query extra).
  2. **`events()->latest('id')->first()` devolvía el evento más viejo, no el más nuevo** -- la
     relación `events()` ya trae `oldest()` por defecto (`ORDER BY created_at ASC`); encadenar
     `latest('id')` solo agrega un *desempate* (`ORDER BY created_at ASC, id DESC`), no reemplaza
     el orden primario. Con 2+ eventos de segundos distintos, `first()` seguía dando el evento más
     viejo -- la nota/POD de `RecordShipmentEventAction` se estaba guardando en la fila
     equivocada (confirmado con 3 eventos reales por HTTP: la nota de un evento `cancelled`
     terminó en el evento `pending` original). Fix de raíz: la Action ya no "busca el último
     evento" -- le pasa los extras a `Shipment::booted()` vía una propiedad no persistida
     (`pendingEventData`) para que el propio hook los incluya al crear el evento, sin ambigüedad
     de orden. (El mismo patrón frágil se corrigió también en el test de T05, que había pasado
     por suerte con solo 2 eventos.)
- **Verificado de punta a punta contra el tenant demo real**: guía real marcada `delivered` con
  POD/GPS reales → `delivered_at` estampado; reintento exacto con la misma Idempotency-Key → sin
  duplicar el evento (confirmado contando filas reales en `shipment_events`); nota de un segundo
  cambio de estado real cayendo en el evento correcto tras el fix. Datos de prueba corregidos/
  limpiados después. 3 tests nuevos (+1 test de T05 endurecido). Suite completa: **39 tests, 194
  assertions, OK**.

## T62 — API para comercios + retrofit del rol `merchant` (19/11/2026)

El usuario decidió explícitamente resolver el hallazgo pendiente de T05 ("Agregar role=merchant a
users (seguir al charter)") para poder construir esto -- T62 necesitaba un dueño real para
API keys/webhooks, que es justo donde el límite de `merchant_code` (texto libre) se volvía
insostenible.

- **Retrofit** (2 migraciones nuevas, nunca se tocan migraciones ya corridas): `users.role` gana
  `merchant` en el CHECK constraint real de Postgres (Laravel traduce `enum()` a eso, no hay tipo
  ENUM nativo); `shipments.merchant_code` y `rates.merchant_code` se reemplazan por `merchant_id`
  (FK real a `users`), tal cual la sección 5 del charter. Sin datos que migrar: ningún tenant real
  tenía todavía un `user` con ese rol. Afectó `FlatMerchantRateStrategy` (T17), `Shipment`/`Rate`
  (fillable + relación `merchant()`), `ShipmentController`/`PublicController` (validación) y el
  test de T17 que usaba `merchant_code`.
- **Bug real de drift encontrado de paso**: el default de `users.role` en Postgres seguía en
  `'courier'` (el placeholder de antes de T16, nunca corregido en la BD aunque el archivo de la
  migración ya decía `'mensajero'` -- editar el default de una migración ya corrida no actualiza
  las BD donde ya corrió). Corregido en la misma migración del retrofit.
- **`MerchantController`** -- todo scoped al propio comercio autenticado (`Auth::id()`, nunca un
  `merchant_id` del request): `GET/POST /merchant/shipments` (crear y ver solo las propias),
  **API keys** (`GET/POST/DELETE /merchant/api-keys`, tokens Sanctum nombrados, separados del
  token de login -- pensados para integraciones Shopify/WooCommerce de T67), **carga masiva CSV**
  (`POST /merchant/shipments/bulk` → `ProcessMerchantBulkUpload`, en cola igual que
  `GenerateShipmentLabel` de T21; cada fila inválida queda registrada en `bulk_upload_logs` con
  el motivo exacto, nunca "se subió" a secas), **estado de cuenta COD** (`GET
  /merchant/account-statement`, agregados reales: total/entregadas/en tránsito/recaudado/
  pendiente) y `PATCH /merchant/webhook` para configurar su URL.
- **`NotifyMerchantWebhook`** -- cierra un gap que quedó documentado desde T20: el canal
  `webhook` existía en el esquema literal de `notification_logs` (charter) pero nunca tenía
  destinatario real. Escucha `ShipmentStatusChanged` (ya existente), POSTea al `webhook_url` del
  comercio dueño de la guía si configuró uno, y loguea el intento (`sent`/`failed` +
  `error_message`) igual que cualquier otro canal.
- **Verificado de punta a punta contra infraestructura real**: comercio real creado en el tenant
  demo, login real, API key creada/listada/revocada real; guía propia creada vía
  `/merchant/shipments`; CSV real de 3 filas (1 inválida a propósito) subido por HTTP multipart →
  `queue:work` lo procesó → 2 guías reales creadas, 1 error reportado con el motivo exacto;
  webhook real entregado a un receptor HTTP local propio (sin servicios externos) con el payload
  correcto, confirmado en `notification_logs`; admin real bloqueado (`403`) en los endpoints de
  comercio. Datos de prueba y el receptor local limpiados después. 6 tests nuevos (+1 test de T17
  actualizado). Suite completa: **45 tests, 215 assertions, OK**.
- **Deliberadamente NO hecho**: `Settlement` tipo `merchant_payout` (columna lista desde T05, sin
  Action que la use -- "pago a comercios" sigue sin construirse, ahora el comercio SÍ existe como
  `user` real pero falta la lógica de reparto). La integración real con Shopify/WooCommerce
  (webhooks ENTRANTES de esas plataformas) es T67, no esta tanda -- lo construido acá es el
  webhook SALIENTE hacia el comercio.

## T68 — Archivado de logs > 12 meses a almacenamiento frío (19/11/2026)

- **`logs:archive {--months=12}`** -- archiva `activity_log` y `notification_logs` (detecta con
  `Schema::hasTable` cuál existe en la conexión activa: central solo tiene `activity_log`, tenant
  tiene las dos; mismo comando sirve para ambos casos, sin duplicar lógica) a un disco nuevo
  `cold_storage`, comprimido (`gzencode`, nivel 9), y borra esas filas de la tabla en caliente.
  Lee en bloques de 1000 (`chunkById`) antes de archivar -- un `activity_log` de producción puede
  ser millones de filas, cargarlas todas en memoria no escala.
- **Disco `cold_storage` nuevo** (`config/filesystems.php`) -- el charter pide "AWS S3 Glacier /
  DigitalOcean Spaces" (ambos compatibles con el driver `s3`, Spaces solo cambia el endpoint);
  sin credenciales reales en este entorno de desarrollo, cae a `local` (una carpeta real en
  `storage/app/cold-storage`, no un mock) para poder correr y verificar esto hoy -- pasar a
  S3/Spaces real en producción es solo configurar `COLD_STORAGE_DRIVER=s3` + las env vars, sin
  tocar código. Agregado también a `tenancy.filesystem.disks` para que quede aislado por tenant
  igual que `local`/`public` (con S3 real, esto prefija la key dentro del bucket compartido con
  `tenant{id}/`).
- **2 entradas de Scheduler** (`routes/console.php`, primera vez que este proyecto usa
  `Schedule::command()`): `logs:archive` (central, diaria) + `tenants:run logs:archive` (una vez
  por tenant, diaria -- `tenants:run` ya inicializa tenancy por cada uno antes de correr el
  comando).
- **Hallazgo real, fuera de alcance de T68, documentado pero no corregido**: `activity_log.subject_id`
  es `bigint` (default de `spatie/laravel-activitylog`), pero `Tenant` usa un `id` de tipo
  `string` como primary key (`stancl/tenancy`) -- confirmado con un INSERT real que falló
  (`invalid input syntax for type bigint: "empresa-demo"`). Si en algún momento se le agrega
  `LogsActivity` al modelo `Tenant` (T39/T41, "altas de tenants" que el charter pide auditar en
  `central_db.activity_log`), esa auditoría específica va a necesitar una migración que cambie
  `subject_id` a `string` o un enfoque distinto -- no es un problema de T68, pero lo bloquearía.
- **Verificado de punta a punta contra infraestructura real**: filas reales de 14/13/2 meses de
  antigüedad insertadas en el tenant demo real → comando real → 1 fila archivada de cada tabla
  (la de 2 meses quedó, correctamente), archivo `.gz` real descomprimido y leído con contenido
  correcto, tabla en caliente con el conteo correcto después; corrida repetida sin nada que
  archivar no crea archivos de más; mismo comando corrido sin tenancy (central) también funciona
  y salta `notification_logs` solo porque esa tabla no existe ahí. Datos y archivos de prueba
  limpiados después. 3 tests nuevos. Suite completa: **48 tests, 227 assertions, OK**.

## T67 — Integración Shopify/WooCommerce (19/11/2026)

- **Webhooks ENTRANTES reales** (distinto del webhook SALIENTE de T62) -- `POST
  /webhooks/shopify/{webhookToken}` y `POST /webhooks/woocommerce/{webhookToken}`, públicos (esas
  plataformas no pueden loguearse como un `user`), con el `webhookToken` identificando al
  comercio en la URL (nunca su `id` real) y **verificación HMAC-SHA256 real** sobre el cuerpo
  crudo del request (`X-Shopify-Hmac-Sha256` / `X-WC-Webhook-Signature`, cada una contra el
  secret que el comercio configuró).
- **`PATCH /merchant/integrations`** -- genera el `webhook_token` una sola vez (no cambia en
  llamadas posteriores), guarda los secrets (encriptados, mismo criterio que `sin_credentials` de
  `tenants` en T05) y la `pickup_city`/`pickup_address` del comercio (de dónde se recoge lo que
  entra por esta vía -- no existía ningún campo de dirección propia del comercio todavía).
  Devuelve las URLs completas listas para pegar en el admin de Shopify/WooCommerce.
- **`ImportStoreOrderAction`** -- la idempotencia acá NO es el middleware `Idempotency-Key` de
  T45 (ninguna de las 2 plataformas manda ese header): es el par real
  (`external_platform`, `external_order_id`) con un **unique constraint real en la BD**, que es
  el id de pedido que Shopify/WooCommerce sí mandan siempre y reintentan igual si no reciben un
  `2xx` a tiempo. Sin `pickup_city`/`pickup_address` configurados, rechaza el pedido (422) en vez
  de inventar una ciudad o dirección -- Shopify/WooCommerce van a reintentar solos hasta que el
  comercio lo configure.
- **Normalización por plataforma** (`StoreWebhookController`): `financial_status=paid`
  (Shopify) / `status in [processing,completed]` (WooCommerce) → `prepaid` con `cod_amount=0`; si
  no, `cod` con el total del pedido. Documentado con el mapeo completo campo por campo en
  `docs/integracion-shopify-woocommerce.md` (nueva -- la "guía de integración" que pide el
  entregable de T67, pensada para que el comercio o su desarrollador la siga sin tener que leer
  el código).
- **Verificado de punta a punta con infraestructura real**: comercio real, integración
  configurada por HTTP real, firma HMAC calculada con `openssl` (la misma forma en que Shopify/
  WooCommerce la calculan de verdad) contra un pedido Shopify real (`financial_status=pending` →
  `cod`) → guía creada con todos los campos mapeados correctamente; **reintento exacto del mismo
  webhook → mismo `tracking_number`, confirmado por conteo real en la BD que no se duplicó**;
  firma inválida → `401` sin crear nada; comercio sin `pickup` configurado → `422` sin crear
  nada; pedido WooCommerce real (`status=processing` → `prepaid`) → guía creada. Datos de prueba
  limpiados después. 6 tests nuevos. Suite completa: **54 tests, 250 assertions, OK**.

## Preparación de demo + bug real de Reverb encontrado y corregido (19/11/2026)

El usuario pidió preparar una demo del Backend (sin Frontend todavía, se arma vía la
documentación interactiva de Scramble). Mientras se preparaba, se intentó levantar Reverb de
verdad por primera vez desde que el proyecto existe.

- **Bug real, afecta a todo el proyecto, no solo a la demo**: `reverb:start` nunca había podido
  levantar -- `.env` solo tenía `REVERB_PORT=8081` (el puerto al que el *cliente*/broadcaster
  intenta conectar), pero le faltaba `REVERB_SERVER_PORT` (el puerto que el *servidor* escucha
  de verdad), que por default cae en 8080. Server y cliente apuntando a puertos distintos =
  `reverb:start` nunca pudo levantar en ningún intento anterior de esta sesión (T18, T20, T21,
  T45, T62, T67 documentaron todos "Reverb no está corriendo" como limitación aceptada --
  resulta que el motivo real nunca fue "no lo levantamos", fue este mismatch de puertos). Fix:
  `REVERB_SERVER_HOST=0.0.0.0` + `REVERB_SERVER_PORT=8081` (mismo valor que `REVERB_PORT`) en
  `.env` -- agregado también a `.env.example` (que ni siquiera tenía las variables de Reverb
  todavía) para que no se pierda en un clone nuevo del repo.
- **Verificado de punta a punta con Reverb real corriendo**: un cambio de estado real disparó
  `BroadcastNotificationCreated` y terminó en `DONE`, no en `FAIL` -- primera vez que esto pasa en
  todo el proyecto. Documentado como hallazgo importante: el "límite conocido" que se venía
  arrastrando desde T20 (notification_logs canal `broadcast` reportando "sent" sin poder
  confirmar entrega real) sigue siendo cierto en general (es una limitación real de cómo Laravel
  encola el broadcast), pero ya no hace falta asumir que Reverb está "apagado" -- ahora puede
  estar corriendo de verdad.
- **Entorno de demo preparado** en el tenant `empresa-demo` real: 5 usuarios (admin, despachador,
  mensajero Juan, cajero nuevo, comercio "Tienda La Cosecha" con integración Shopify/WooCommerce
  ya configurada), 4 tarifas reales (zona, interdepartamental, volumétrica, plana del comercio),
  1 sucursal, 1 guía histórica ya entregada y lista para liquidar (`GU-DEMO-HIST1`, Bs 95 COD).
  Reverb y `queue:work` corriendo en segundo plano. Receptor HTTP local propio
  (`127.0.0.1:8099`) configurado como `webhook_url` del comercio demo, para poder mostrar el
  webhook saliente de T62 llegando de verdad.
- **`docs/guia-demo.md`** (nueva) -- guion paso a paso (~15-20 min): cotizador público → admisión
  de guía (ventanilla) → etiqueta PDF → ciclo de vida del mensajero → tracking público → API de
  comercios → pedido real de Shopify entrando por webhook (con firma HMAC calculada en vivo,
  igual que la demo del propio T67) → liquidación COD → auditoría. Incluye checklist de arranque
  si hay que levantar todo de nuevo, credenciales reales del tenant demo, y troubleshooting
  honesto (ej. sin un cliente WebSocket real conectado -- eso es Frontend, no existe todavía --
  lo "en tiempo real" se confirma viendo que el job procesa sin error, no viéndolo aparecer en
  pantalla).
- **Todo el flujo completo (A→E del guion) se ensayó en vivo antes de entregarlo**, con los datos
  de ensayo borrados después para dejar el tenant limpio para la demo real.

## Investigación: sacar Redis de desarrollo (19/11/2026, sesión siguiente)

Entre la preparación de la demo y esta sesión, la máquina se reinició (Docker Desktop, Reverb y
`queue:work` se cayeron todos juntos) -- el usuario preguntó qué alternativas hay para no
depender de Redis/Docker en desarrollo.

- **`SESSION_DRIVER` → `database`**: sin contrapartida real, queda así. La API es stateless
  (Sanctum, sin cookies), la sesión casi no se usa.
- **`CACHE_STORE`**: investigado, **no se puede sacar sin perder algo real** --
  `CacheTenancyBootstrapper` (stancl/tenancy) aísla el cache por tenant con *tags*, y los tags de
  Laravel solo funcionan con Redis o Memcached (`database`/`file` no los soportan, revientan en
  el primer `Cache::` si se intenta). Hoy nada del código propio llama `Cache::` todavía, así que
  el riesgo es teórico -- pero no se tocó, queda en `redis`.
- **`QUEUE_CONNECTION` → se probó `database` y se revirtió a `redis`, hallazgo real**: con
  `database`, cada tenant tiene su propia tabla `jobs` en su propia BD Postgres. Un
  `queue:work` corrido "pelado" (como se corre siempre, sin inicializar un tenant primero) solo
  mira la conexión "default" del momento en que arrancó -- **nunca ve los jobs de ningún
  tenant**. Confirmado en vivo: una guía real encoló 2 jobs reales en la tabla `jobs` del tenant
  demo, `queue:work` normal los dejó ahí para siempre, y recién `tenancy()->initialize()` +
  `queue:work --once` a mano los procesó. Ni `tenants:run queue:work` sirve como reemplazo
  directo (tiene un bug real pasando flags booleanos tipo `--once`, revienta con `Undefined
  array key 1`) y aunque funcionara, habría que tener un proceso de cola corriendo **para
  siempre, por cada tenant** -- no escala. Esto confirma por qué el charter pide Redis
  específicamente para colas en este esquema multi-tenant: no es preferencia, es lo que permite
  que un solo worker sirva a todos los tenants a la vez.
- Se agregó igual una migración tenant nueva (`jobs`/`job_batches`/`failed_jobs`, antes solo
  existían en `central_db`) -- queda lista por si en algún momento conviene usar `database` como
  cola *dentro de* un solo tenant (ej. `tenants:run` arreglado, o un comando propio que itere
  tenants), aunque hoy la cola real sigue siendo `redis`.
- `.env.example` actualizado para reflejar esto con las razones reales (no solo "así lo pide el
  charter"), para que no se repita la pregunta en otra sesión sin este contexto.

## Migración al dominio STAGE-CARGO — Fase 1: catálogos y clientes (20/11/2026)

El usuario pasó `docs/Cargo/`: un paquete de arquitectura mucho más detallado y maduro que el
charter revisado hasta ahora (documento guía, spec de 93 pantallas Figma, y
`STAGE_CARGO_modelo_v5.sql` -- 91 tablas, probadas en Postgres+PostGIS real, que corrigen 24
problemas de un sistema legado real `Courrier.sql` que las 2 empresas de courier ya operan hoy).

Dos decisiones de arquitectura reales, tomadas por el usuario (no asumidas):
1. **Se mantiene Laravel como backend** (no NestJS, que es lo que dice el documento guía como
   "decisión confirmada") -- ya hay inversión real en T62/T67/T68 funcionando. Cada pieza de la
   arquitectura NestJS propuesta tiene equivalente ya probado en este proyecto: Prisma/TypeORM →
   Eloquent, BullMQ → Laravel Queues+Redis, WebSocket → Reverb, S3 → Laravel Filesystem.
2. **Se mantiene DB-por-tenant** (`stancl/tenancy`, ya construido) en vez del modelo single-DB+RLS
   que asume el `.sql` del paquete -- se adapta cada tabla quitando `tenant_id` y las políticas RLS
   (no hacen falta, el aislamiento ya es físico).

El plan completo de migración (10 fases, mapeo de dominio actual→STAGE-CARGO, cómo traducir el
`.sql` a migraciones Laravel) quedó guardado en
`C:\Users\User\.claude\plans\rippling-watching-stallman.md` -- se referencia acá en vez de
repetirlo entero.

**Fase 1 implementada y verificada** (catálogos globales + dominio cliente):
- Migraciones nuevas (`database/migrations/tenant/2026_11_20_09*`): `pais`/`ciudad`/
  `tipo_documento` (catálogos, con los 9 datos reales de Bolivia y 4 tipos de documento ya
  sembrados en la propia migración, igual que hace el `.sql` original); `tipo_cliente`/`cliente`/
  `cliente_usuario`/`contacto`/`direccion`; `branches` +`tipo`/`ciudad_id` (branches ya era el
  equivalente de `sucursal`, T05); y el backfill real de datos.
- **Verificado contra el tenant real de la demo (`empresa-demo`), no solo contra un tenant
  sintético de test**: `tenants:migrate --tenants=empresa-demo` corrió limpio, el comercio real
  "Tienda La Cosecha" (`users.role=merchant`, id 17) se migró a un `cliente` CORPORATIVO/ACTIVO
  real, y el backfill de `branches.ciudad_id` emparejó "Santa Cruz" → `VVI` correctamente por
  nombre. Se insertó y se borró una `direccion` de prueba (verificar que PostGIS guarda/lee el
  punto bien via `ST_AsText`) para no dejar basura en la demo.
- **Bug real encontrado y corregido** (mismo patrón ya documentado en `Shipment::$attributes`):
  `Cliente` sin un `protected $attributes` con los defaults de columna deja `estado`/`canal_alta`
  en `NULL` en memoria tras `create()`, y el hook de alta automática (`Cliente::booted()`) nunca
  dispara porque lee esos campos antes del primer `SELECT`. El test de alta automática lo detectó.
- Lo que el `.sql` original NO se migró tal cual (decisiones de adaptación, no omisiones):
  - El CHECK que exige documento/NIT según `tipo_persona` -- la demo real (comercio sin NIT
    registrado) ya viola esa regla. Queda como validación de aplicación a futuro, no de BD; los
    índices únicos de documento/NIT solo aplican cuando el dato realmente existe.
  - El trigger `fn_cliente_alta()` (que lee una tabla `parametro` que no existe todavía en este
    proyecto) se reemplazó por la regla por defecto que el `.sql` documenta cuando no hay
    override: NATURAL por WEB/CALLCENTER se activa solo, CORPORATIVO por WEB/CALLCENTER queda
    PENDIENTE, MOSTRADOR/ADMIN siempre activa. Implementado en PHP (`Cliente::booted()`), no como
    trigger de Postgres -- si se agrega `parametro` más adelante, se revisa.
  - El dominio `usuario`/`rol`/`permiso`/`dispositivo`/`sesion` (sección 3 del `.sql`, RBAC propio)
    NO se migra -- ya existe Sanctum + `users.role` + `spatie/laravel-activitylog` cumpliendo el
    mismo papel. `cliente.user_id` y `cliente_usuario.user_id` son el único puente nuevo.
  - `cliente.tarifario_id` y `direccion.zona_reparto_id` quedan sin FK todavía (columnas listas,
    sin constraint) -- `tarifario` y `zona_reparto` se crean en fases posteriores del plan.
  - Las coordenadas (`centro`) de las 9 ciudades sembradas quedaron en `NULL` -- no hay todavía
    ninguna consulta de proximidad real que las necesite; se completan cuando haga falta.
- `shipments.merchant_id`/`rates.merchant_id` **no se tocaron** -- siguen apuntando a `users.id`.
  El re-apunte a `cliente.id` es parte de la Fase 2 (`guia`+`pieza` reemplazando `shipments`), no
  de esta.
- Modelos nuevos: `Pais`, `Ciudad`, `TipoDocumento`, `TipoCliente`, `Cliente`, `ClienteUsuario`,
  `Contacto`, `Direccion`. `Branch` ganó la relación `ciudad()`.
- Tests: `tests/Feature/ClienteDomainTest.php` (6 tests, incluye el CHECK de pertenencia de
  `direccion` y el round-trip real de PostGIS). Suite completa: 60/60, 266 assertions.
- `docs/Cargo/` (documento guía, spec de pantallas, `.sql`, export de Figma Make) queda como fuente
  de verdad del dominio -- no se mueve ni se borra. El export de Figma Make (React+Vite) es
  **solo referencia visual** de las 93 pantallas; no se adopta su código.

## Migración al dominio STAGE-CARGO — Fase 2: guía y pieza (20/11/2026)

Reemplaza `shipments`/`shipment_events` por `guia`/`pieza`/`evento_tracking` (sección 8-9 del
`.sql`). **`shipments` NO se tocó ni se borró** -- `Shipment`/`ShipmentController`/`RateResolver`
siguen funcionando exactamente igual que antes; esta fase construye y puebla el esquema nuevo en
paralelo. Cortar la API para que escriba en `guia`/`pieza` en vez de `shipments` es la fase 2b,
todavía no empezada.

**Decisión de diseño nueva, no estaba en el plan original**: a diferencia de la fase 1 (bigint en
todo), `guia`/`pieza`/`evento_tracking` usan **UUID** como PK, igual que el `.sql` -- es la única
parte del dominio donde el documento guía pide explícitamente que el ID se pueda generar en el
celular del mensajero sin conexión (sección 6.1 y 9.2); cambiar el tipo de PK después de tener
eventos de tracking reales en producción sería mucho más doloroso que decidirlo ahora. El resto de
catálogos/tablas de esta fase (`estado_tracking`, `rango_numeracion`, etc.) siguen en bigint.

Migraciones nuevas (`database/migrations/tenant/2026_11_20_10*`): pgcrypto (para
`gen_random_uuid()`); `estado_tracking`/`estado_tracking_tenant` (16 estados sembrados) +
`motivo_no_entrega`/`tipo_carga`/`tipo_embalaje` (catálogos que `guia`/`pieza` necesitan, no estaban
en la lista original de la fase 2 pero son del mismo dominio); `rango_numeracion` (sin
`dispositivo_id`, RBAC no migrado); `guia`; `pieza`; `guia_cargo`+`guia_seguro`+`guia_seguro_item`;
`evento_tracking` con sus 2 triggers reales de Postgres (inmutabilidad + actualiza el estado de la
pieza); y la migración de datos de `shipments`→`guia`+`pieza`+`evento_tracking`.

**3 bugs reales encontrados y corregidos, los 3 verificando contra infraestructura real (no se
detectaron leyendo el código, se detectaron corriendo las migraciones):**
1. **FK autoreferenciada antes del PRIMARY KEY**: `$table->uuid('id')->primary()` en Postgres
   encola el PRIMARY KEY como el ÚLTIMO comando de la migración (Laravel resuelve los modificadores
   fluent como `->primary()` recién al final, después de todos los `->constrained()` explícitos del
   closure) -- revienta con "no unique constraint matching given keys" en cualquier tabla que se
   autoreferencia (`guia.guia_original_id`, `evento_tracking.anula_evento_id`). Fix: declarar
   `$table->primary('id')` como llamada explícita (se encola de inmediato, no al final).
2. **`activity_log.subject_id`/`causer_id` en bigint**: ya se sabía frágil para auditar `Tenant`
   (ver nota de T68 abajo) -- ahora bloqueaba directamente cualquier `Guia::create()` (UUID no entra
   en una columna bigint). Fix real (no solo para `Guia`): se ensanchó la columna a `string` en
   ambas bases (`database/migrations/.../2026_11_20_108000_widen_activity_log_morphs_to_string.php`,
   central y tenant) -- cubre bigint-como-texto y UUID sin perder nada de lo que ya había.
3. **`rango_numeracion.tipo` vs `guia.tipo` confundidos**: son dos enums distintos que solo
   coinciden en el valor `'AWB'` (`rango_numeracion.tipo` es GUIA/AWB/CONTENEDOR/MANIFIESTO, qué
   tipo de correlativo se está repartiendo; `guia.tipo` es COURRIER/AWB, qué clase de envío es) --
   `Guia::booted()` pedía reservar un rango `'COURRIER'`, que el CHECK de `rango_numeracion`
   rechaza. Fix en `Guia::booted()`: solo pide `'AWB'` si `guia.tipo === 'AWB'`, si no pide `'GUIA'`.
4. **`modalidad_pago` mal mapeado en la migración de datos**: un `shipment` con
   `payment_type=cod` pero `cod_amount=0` (nunca se configuró un monto real) mapeaba a
   `modalidad_pago=COD`, que el CHECK `guia_cod_check` exige con `monto_cod > 0` -- se encontró con
   un shipment de prueba sin `cod_amount`, no con el de la demo real (que sí tiene 95.00). Fix: solo
   mapea a COD si además `cod_amount > 0`, si no PREPAGO.

**Verificado contra el tenant real de la demo**: la guía real `GU-DEMO-HIST1` (id 80) se migró a
`guia.numero=80`, `pieza.codigo=EMP-00000080-1/1` (EMP derivado del slug `empresa-demo`),
`cliente_id` resuelto por celular hacia el mismo `cliente` de la fase 1 (su `merchant_id` original
era NULL, igual que se documentó en la fase 1), y sus 4 `shipment_events` reales migraron a 4
`evento_tracking`. `shipments`/`rates`/etc. siguen intactos (se verificó el conteo antes y después).

Lo que no se migró tal cual (decisiones de adaptación documentadas en los propios archivos):
- Los triggers `fn_guia_valida_seguro`/`fn_valida_seguro_electronico` (dependen de
  `servicio.admite_seguro`, fase 3) -- las tablas `guia_seguro`/`guia_seguro_item` existen, la
  validación de negocio todavía no.
- `servicio_id`/`zona_entrega_id` de `guia` quedan sin FK (nullable) hasta las fases 3 y 5.
- `cliente.tarifario_id` sigue sin FK (fase 3, igual que se dejó en la fase 1).
- La resolución de `ciudad_origen_id`/`ciudad_destino_id` en la migración de datos es best-effort
  (match por nombre, resguardo a la primera ciudad si no hay match) -- es una limitación real de
  tener `origin_city`/`destination_city` como texto libre en `shipments`, no se resuelve del todo
  hasta que la fase 2b capture `ciudad_id` real desde el formulario/API en vez de texto.
- `EMP` de los códigos de pieza se deriva del slug del tenant (`Tenant::siglaOperativa()`), no es
  una columna `sigla` administrable y validada como en el `.sql` -- eso es un campo de Admin SaaS,
  fuera de alcance de esta migración de dominio.

Modelos nuevos: `EstadoTracking`, `MotivoNoEntrega`, `TipoCarga`, `TipoEmbalaje`, `RangoNumeracion`
(con `reservarNumero()`, atómico con `lockForUpdate()`), `Guia`, `Pieza`, `GuiaCargo`, `GuiaSeguro`,
`GuiaSeguroItem`, `EventoTracking`. `Tenant` ganó `siglaOperativa()`.

Tests: `tests/Feature/GuiaDomainTest.php` (7 tests: numeración/dígito verificador, código de pieza,
inmutabilidad + propagación de estado del evento, rango por sucursal, migración con/sin merchant,
migración sin ningún shipment).

## Migración al dominio STAGE-CARGO — Fase 2b: cortar la API a guía/pieza (20/11/2026)

El usuario eligió esto en vez de seguir con la fase 3 (tarifas): dejar de escribir en `shipments` y
que **toda la API/capa de negocio activa opere sobre `guia`/`pieza`/`evento_tracking`**. Alcance real
(mucho más grande que una fase normal -- tocó ~25 archivos de código + 14 de tests):

- **`shipments` queda CONGELADO**, no se borra (histórico real, incluido lo migrado en la fase 2) --
  `Shipment::booted()` se simplificó a solo la invariante de `picked_up_at`/`delivered_at` (defensiva,
  no debería ejecutarse nunca más); ya no dispara eventos/jobs/tarifas, porque esas clases se
  borraron (ver abajo) y dejarlas referenciadas habría hecho que crear un `Shipment` reviente con
  "class not found" sin que nadie lo note.
- **Clases borradas** (reemplazadas 1 a 1, cero referencias activas verificado con grep):
  `CreateShipmentAction`, `RecordShipmentEventAction`, `AddShipmentToManifestAction`,
  `GenerateShipmentLabel`, `FlatMerchantRateStrategy`, `ShipmentController`, `ShipmentCreated`,
  `ShipmentStatusChanged`, `ShipmentCourierAssigned` (eventos), sus 3 listeners y sus 3
  notificaciones, y `resources/views/labels/shipment.blade.php`.
- **Clases nuevas**: `CreateGuiaAction` (crea guía+pieza; el peso/medidas viven en la pieza, así que
  la tarifa se calcula DESPUÉS de crear la pieza, no antes, a diferencia de `Shipment::booted()`),
  `RecordGuiaEventoAction` (incluye `asignarCourier()`, separado porque asignar mensajero no es en sí
  un evento de tracking), `AddGuiaToManifestAction`, `GenerateGuiaLabel`, `FlatClienteRateStrategy`,
  `GuiaController`, `GuiaCreated`/`GuiaStatusChanged`/`GuiaCourierAssigned` + sus listeners/
  notificaciones, y `app/Support/Guias/ResuelveUbicacionGuia.php` (resuelve ciudad/sucursal desde
  texto libre, mismo criterio de resguardo que la migración de datos de la fase 2 -- la API sigue
  recibiendo `origin_city`/`destination_city` como texto, no se rompió ese contrato).
- **`rates.merchant_id` → `cliente_id`** (prometido en la fase 1, cumplido acá): mismo patrón que T62,
  con backfill real de los datos existentes.
- **Campos que no están en el `.sql` original, agregados por pragmatismo** (documentados en la
  migración que los crea): `guia.courier_id`/`manifest_id`/`settlement_id`/`external_platform`/
  `external_order_id`/`label_path`/`label_generated_at` -- el `.sql` resuelve lo mismo con `tarea`/
  `ruta`/`personal` (fase 5, no existe todavía). `notification_logs.guia_id` (UUID) junto a
  `shipment_id` (bigint, histórico) por el mismo motivo que obligó a ensanchar `activity_log` en la
  fase 2.
- **Vocabulario de estado cambiado a propósito**: la API ya no acepta/devuelve
  pending/picked_up/in_transit/delivered/failed/cancelled -- usa los 16 códigos reales de
  `estado_tracking` (PRE/RAS/REC/.../ANU). No hay ningún consumidor externo real todavía (ni app
  móvil, ni frontend separado), así que no hacía falta mantener una capa de traducción.
- **4 bugs reales encontrados y corregidos, los 4 con infraestructura real** (ningún test atrapó
  ninguno antes de ejecutarlos de verdad):
  1. `GenerateGuiaLabel` guardaba el PDF en `labels/{pieza.codigo}.pdf`, y `pieza.codigo` trae un `/`
     literal (formato EMP-GUIA-PIEZA/TOTAL) -- creaba un subdirectorio por error en vez de un archivo
     plano. Fix: `str_replace('/', '-', ...)` para el nombre de archivo (el QR sigue codificando el
     código real, con la barra).
  2. `RecordGuiaEventoAction` duplicaba la lógica de `entregada_en` que ya vive en `Guia::booted()`
     -- se quitó de la Action, un solo lugar para esa invariante (mismo criterio que `Shipment`).
  3. Un test de notificaciones armaba la guía ya "entregada" pasando por una transición real de
     estado (`RecordGuiaEventoAction`), lo que disparaba una notificación de tracking de más --
     reveló que crear datos de prueba "ya en el estado final" y "llegar a ese estado por una
     transición real" no son equivalentes cuando hay eventos de dominio de por medio. Fix: el test
     pasa a `$guia->update(['estado' => 'ENT'])` directo cuando solo necesita el dato, no el evento.
  4. El catálogo de 9 ciudades (fase 1) tiene una sola ciudad por departamento -- el test de la
     estrategia interdepartamental necesitaba dos ciudades del MISMO departamento para probar que esa
     estrategia no se dispara, y eso era imposible de construir con el catálogo tal cual. Se agregó
     una ciudad extra (Montero, Santa Cruz) dentro del propio test.
- **Verificado contra el tenant real de la demo**: las 3 migraciones de esquema corrieron limpias
  (`rates.cliente_id` backfill confirmado: la tarifa `flat` real quedó apuntando al `cliente` real de
  la fase 1), y no quedó ninguna migración pendiente al cerrar la fase.
- Los 14 archivos de test que usaban `Shipment` se revisaron uno por uno: 10 se reescribieron contra
  `Guia`/`Pieza` (mismo comportamiento, mismas reglas de negocio, nuevos nombres de clase/campos);
  4 (`DataModelT05Test`, `CrearTenantPruebaCommandTest`, `TenantIsolationTest`, y el resto de
  `NotificationLogTest` antes de encontrar el bug 3) se dejaron tal cual porque prueban el esquema
  congelado de `shipments` o el aislamiento de tenants, no lógica de negocio activa -- `Shipment::
  create()` sigue funcionando para eso. Suite completa: 67/67, 282 assertions.

## Migración al dominio STAGE-CARGO — Fase 3: tarifas reales (20/11/2026)

El usuario pidió seguir con las fases 3-10 de una vez (en vez de fase por fase como antes) -- se
siguen haciendo una por una, cada una verificada y commiteada por separado, pero sin parar a
preguntar entre medio. Esta es la más grande de las que quedan: reemplaza por completo el motor de
tarifas (`rates`/`RateResolver`/4 estrategias, T17) por `servicio`/`tarifario`/`tarifa_rango`/
`tarifa_distancia`/`recargo`(+`recargo_vigencia`) reales (sección 6-7 del `.sql`).

- **`app/Support/Rates/` se borró completo** (`RateResolver`, `RateStrategy`, y las 4 estrategias) --
  cero referencias activas verificado con grep antes de borrar. `Rate`/`rates` quedan **congelados**
  igual que `shipments` (el modelo sigue existiendo para `AuditLogController` y lectura histórica,
  nada vuelve a escribir ahí).
- **`TarifaResolver` nuevo** (`app/Support/Tarifas/`): usa `fn_peso_tarifable()` (función real de
  Postgres, no reescrita en PHP) para el peso tarifable, resuelve el `tarifario` aplicable (con el
  mismo criterio que "se aplica la tarifa especial del cliente si la tiene" de la sección 6.3:
  `cliente.tarifario_id` es ese override, pisa cualquier otra cosa; si no, busca el tarifario del
  `servicio` de la guía, primero el específico del `tipo_cliente`, si no el general), calcula por
  `MATRIZ` (rango de peso por par de ciudades) o por `DISTANCIA`, y aplica los `recargo` activos
  según su `condicion` (JSONB).
- **Limitación real documentada, no resuelta**: el método `DISTANCIA` necesita una distancia en
  kilómetros; el documento guía pide ruteo real por calles (OSRM/VROOM), que es infraestructura de
  ruteo aparte, fuera de alcance de este backend. `TarifaResolver` usa distancia en línea recta
  (`ST_Distance` de PostGIS) entre el punto de la sucursal de origen y `guia.punto_entrega` -- si
  falta cualquiera de los 2 (lo normal hoy, ninguna pantalla todavía captura esos puntos), un
  tarifario por distancia simplemente no resuelve (igual que "sin tarifa configurada").
- **2 extensiones propias al `condicion` JSONB del `.sql`** (que solo documentaba `dia_semana`/
  `largo_cm_mayor`/`zona_extendida`): `solo_cod` (el recargo solo aplica si `modalidad_pago=COD`) y
  `sobre: "monto_cod"` (el % se calcula sobre el monto a cobrar, no sobre el flete) -- necesarios
  para expresar el recargo por COD de la sección 6.3 con el mismo mecanismo genérico, sin agregar
  una columna o una tabla aparte solo para ese caso.
- **Los 2 triggers de seguro que quedaron pendientes en la fase 2** (`fn_guia_valida_seguro`,
  `fn_valida_seguro_electronico`) se migraron acá, ahora que `servicio.admite_seguro` existe.
  Verificado con un test real: asegurar una guía de un servicio con `admite_seguro=false` revienta.
  La aplicación (`CreateGuiaAction`) todavía NO ofrece asegurar una guía al crearla -- el trigger ya
  protege la base si algún código lo intenta, pero no hay ningún flujo que lo use todavía.
- **Los 2 FK que quedaron diferidos se cerraron**: `guia.servicio_id` (desde la fase 2) y
  `cliente.tarifario_id` (desde la fase 1).
- **Bug real encontrado y corregido, sistemático en los 7 modelos nuevos de esta fase**: ninguno
  tenía `protected $table` explícito -- Eloquent pluraliza en inglés (`Servicio`→`servicios`,
  `Tarifario`→`tarifarios`, etc.), que no coincide con los nombres reales de tabla (singulares, como
  el resto del dominio en español). Se encontró con el primer test real ("relation servicios does
  not exist"), no leyendo el código. Se auditaron también los modelos de las fases 1-2 por el mismo
  bug -- ninguno lo tenía, todos ya declaraban `$table` explícito.
- **2 tests existentes que dependían del motor de tarifas viejo se migraron** (no solo los nuevos):
  el de "tarifa plana por comercio" en `MerchantApiTest` ahora prueba `cliente.tarifario_id`, y el
  del cotizador público en `PublicEndpointsTest` ahora siembra `servicio`/`tarifario`/`tarifa_rango`
  reales en vez de un `Rate`.
- **Verificado contra el tenant real de la demo**: las 5 migraciones de esquema corrieron limpias.
- Tests nuevos: `tests/Feature/TarifaResolverTest.php` (5: matriz por rango de peso, sin rango que
  cubra el peso, recargo porcentaje sobre COD condicional, recargo monto fijo por sobredimensión,
  override del tarifario del cliente).

## Migración al dominio STAGE-CARGO — Fase 4: almacén y consolidación (20/11/2026)

`almacen`/`zona_almacen`/`ubicacion_almacen`, `contenedor`+`contenedor_pieza` (sacas/pallets/ULD, se
leen igual que una pieza), `inventario`+`inventario_item` (con sus 2 funciones reales de Postgres:
`fn_inventario_abrir()`/`fn_inventario_leer()`), y `lectura` (sección 11 del `.sql`). Cierra los 2 FK
que `pieza` dejó diferidos en la fase 2 (`contenedor_id`/`ubicacion_id`).

- `lectura.id` es UUID (como `pieza`/`evento_tracking`): la genera el lector de mano o la app del
  mensajero sin conexión. El resto de las tablas de esta fase son bigint (catálogos/registros
  administrados, sin ese requisito).
- `ruta_id`/`acta_id` de `lectura` quedan sin FK (fase 5, `ruta`/`acta_vehiculo` no existen
  todavía); `usuario_id`/`dispositivo_id` del `.sql` → `user_id` (RBAC propio no migrado, fase 1).
- **Bug real encontrado y corregido, más serio que los anteriores** (no estaba en el código nuevo de
  esta fase, sino en `RangoNumeracion::reservarNumero()` de la fase 2, expuesto recién ahora con el
  primer test que usa 2 sucursales reales): el resguardo de "no existe ningún rango todavía" creaba
  uno DISTINTO por cada sucursal, y los dos arrancaban en `siguiente=1` -- pero `guia.numero` es
  único por `tipo` en toda la guía, **no por sucursal**, así que la primera guía de la segunda
  sucursal choca contra la primera de la primera (`UNIQUE (tipo, numero)` real). Fix: el resguardo
  automático ahora solo crea un rango GLOBAL (`sucursal_id = NULL`) compartido por todas las
  sucursales sin banda propia; una banda específica por sucursal (sin superponerse con las demás)
  sigue siendo posible, pero es una configuración administrada a mano, no algo que el sistema pueda
  inventar solo de forma segura. El test de la fase 2 que validaba el comportamiento viejo
  (`GuiaDomainTest`) se corrigió para reflejar esto -- validaba, sin saberlo, el bug.
- **Verificado contra el tenant real de la demo**: las 4 migraciones de esquema corrieron limpias.
- Tests nuevos: `tests/Feature/AlmacenDomainTest.php` (3: ubicar y consolidar una pieza en un
  contenedor, abrir inventario + leer OK/FALTANTE/DESCONOCIDA, el CHECK de `lectura`).

## Migración al dominio STAGE-CARGO — Fase 5: operación de campo (20/11/2026)

`jornada`, `ventana_recojo`+`solicitud_recojo`(+`solicitud_recojo_guia`), `ruta`+`tarea`,
`acta_vehiculo`, `intento_entrega`, `calificacion` (sección 10 del `.sql`) -- con sus 3 funciones
reales de Postgres: `fn_valida_ventana_recojo()` (trigger), `fn_generar_recojos_programados()`,
`fn_confirmar_preguia()`. También `tipo_transporte`+`vehiculo` (sección 4), que no estaban en
ninguna fase anterior -- mismo criterio que agregar `servicio` en la fase 3: prerrequisito de esta
fase, no una fase aparte.

- `personal_id`/`usuario_id` del `.sql` (RBAC propio no migrado, fase 1) → `user_id` en todas las
  tablas de esta fase.
- `fn_confirmar_preguia()` queda lista y probada, pero **nada la llama todavía desde la
  aplicación** -- `CreateGuiaAction` no pide `direccion_recojo_id` al crear la guía hoy (no existe
  esa pantalla/API todavía), así que no hay ningún caller real en el flujo activo. Mismo patrón que
  el seguro opcional de la fase 3: el trigger/función ya protege la base si algo la usa, falta el
  flujo de la aplicación.
- **Bug real encontrado y corregido**: `VentanaRecojo.dias_semana` es `smallint[]` real de Postgres,
  no JSON -- el cast nativo `'array'` de Eloquent hace `json_encode`/`json_decode`
  (`"[1,3,5]"`), que no es sintaxis de array de Postgres (`"{1,3,5}"`) y revienta el INSERT.
  Encontrado con el primer test real de esta fase, no leyendo el código. Fix: mutator/accessor
  manuales que convierten entre el array de PHP y la sintaxis `{...}` de Postgres.
- **Verificado contra el tenant real de la demo**: las 5 migraciones de esquema corrieron limpias.
- Tests nuevos: `tests/Feature/OperacionCampoDomainTest.php` (6: `dias_semana` como array real de
  Postgres, solicitud de recojo fuera de ventana rechazada, `fn_generar_recojos_programados` sin
  duplicar, `fn_confirmar_preguia` completo, ciclo tarea+ruta+acta+intento de entrega, CHECK de
  estrellas de `calificacion`).

## Migración al dominio STAGE-CARGO — Fase 6: transporte troncal y manifiestos (20/11/2026)

`transportista`+`itinerario`, `despacho`+`manifiesto`(+`manifiesto_item`+`despacho_manifiesto`), y
`guia_tramo` con `fn_plan_tramos()` (red de hubs, CTE recursivo), más `fn_recepcion_teorica()`/
`fn_recepcion_fisica_cerrar()` (sección 12 del `.sql`).

- **Decisión real, no un olvido**: esto NO reemplaza a `Manifest`/`manifests` (T19, fase 2b) --
  `ManifestController`/`DispatchManifestAction`/etc. siguen siendo los activos en la API hoy. El
  `manifiesto` nuevo es más rico (agrupa por destino final, viaja por varios `despacho` con
  transbordo, items son `contenedor` O `pieza`, no solo guías) pero construirlo tal cual hubiera
  significado repetir el tamaño de la fase 2b (nuevas Actions, cortar controllers, migrar tests) --
  mismo criterio que `guia_seguro` (fase 3) o `fn_confirmar_preguia` (fase 5): el esquema y las
  funciones quedan listos y probados contra infraestructura real, el cutover de `ManifestController`
  hacia este modelo es una decisión de producto aparte (¿vale la pena el transbordo real hoy, con 1
  solo courrier piloto?), no algo para asumir en esta pasada.
- `transportista.tenant_vinculado_id` (interlínea con otra empresa que también use STAGE-CARGO)
  **no puede ser un FK real**: cada tenant es su propia base (DB-por-tenant), no hay forma de
  referenciar una fila de otra base desde acá. Queda como el id (string) del tenant vinculado, sin
  constraint -- documentado, no resuelto de otra forma.
- `despacho.vuelo_id` queda sin FK (fase 10, StageAIR, `vuelo` no existe todavía).
- Mismo bug que ya se encontró en la fase 5 (`dias_semana`), ahora en `itinerario`: se aplicó el fix
  conocido (mutator/accessor manuales en vez del cast `'array'`) desde el primer intento, sin
  repetir el error.
- **Verificado contra el tenant real de la demo**: las 3 migraciones de esquema corrieron limpias.
- Tests nuevos: `tests/Feature/TransporteTroncalDomainTest.php` (3: `fn_plan_tramos` elige el camino
  más rápido por un hub en vez de uno directo más lento, `fn_recepcion_teorica` marca transbordo
  cuando el destino final no es la sucursal de este despacho, `fn_recepcion_fisica_cerrar` marca
  FALTANTE lo que nunca se leyó).

## Migración al dominio STAGE-CARGO — Fase 7: cobros y facturación ampliados (20/11/2026)

`pago`, `arqueo`, `factura`(+`factura_guia`), `cuenta_corriente_mov`, `liquidacion_cod`(+
`liquidacion_cod_guia`) -- sección 13 del `.sql`. La más liviana de las fases hechas hasta ahora:
sin funciones nuevas de Postgres, solo 2 columnas `GENERATED ALWAYS AS ... STORED`
(`arqueo.diferencia`, `liquidacion_cod.neto`).

- **Ninguno reemplaza lo ya activo** -- mismo criterio que la fase 6: `pago`/`arqueo` son conceptos
  que no existían (no hay un ledger de pagos individuales ni cuadre de efectivo hoy);
  `liquidacion_cod` liquida al REMITENTE (empresa → cliente, menos comisión), dirección distinta a
  `Settlement`/T22 (mensajero → empresa, cierre de caja) -- no se solapan, no hubo que decidir cuál
  gana. `factura` tampoco toca `invoices`/`Invoice` (T05/T25), que sigue inerte (nada escribe ahí).
- `liquidacion_cod_guia.guia_id` tiene un UNIQUE real además de ser parte de la PK compuesta -- "una
  guía se liquida una sola vez" (sección 13 del `.sql`), verificado con un test real.
- **Verificado contra el tenant real de la demo**: las 3 migraciones de esquema corrieron limpias.
- Tests nuevos: `tests/Feature/CobrosFacturacionDomainTest.php` (4: pago COD con CHECK de importe
  positivo, `arqueo.diferencia` calculada sola, factura agrupando guías + cargo en cuenta
  corriente, `liquidacion_cod.neto` calculado solo + UNIQUE de guía liquidada una sola vez).

## Migración al dominio STAGE-CARGO — Fase 8: comunicación y autogestión del destinatario (20/11/2026)

`plantilla_notificacion`+`notificacion`, `chat`+`chat_mensaje`, `enlace_destinatario`,
`solicitud_cambio_entrega` (con `fn_valida_cambio_destinatario()` real), `mensaje_entrante`
(secciones 12b y 14 del `.sql`). Mismo criterio que las fases 6-7: `notificacion` no reemplaza a
`notification_logs`/`NotificationLog` (T20, activo), queda en paralelo.

- `enlace_destinatario`: el token en claro (el que va en el link de WhatsApp) nunca se guarda --
  solo su hash SHA-256, mismo patrón que `IdempotencyKey`/`webhook_token`. `EnlaceDestinatario::
  generarPara()`/`resolverToken()` encapsulan esto.
- `fn_valida_cambio_destinatario()` es la validación más rica de todas las fases hechas hasta
  ahora: lee `guia`+`servicio`, bloquea cambios si el remitente los desactivó o la guía ya no
  admite cambios, exige verificación por código para cambio de lugar/autorizado, y deja el pedido
  en `PENDIENTE_APROBACION` si el servicio lo exige o la guía está asegurada (o en
  `PENDIENTE_PAGO` si hay recargo sin pago) -- todo verificado con tests reales, incluida la rama
  donde `servicio_id` es NULL (no revienta, simplemente no aplica esa validación en particular).
- **Bug real encontrado y corregido -- importante, no es específico de esta fase**: un trigger
  `BEFORE INSERT` que reescribe una columna (acá, `estado`) cambia la fila real en la BD, pero
  **Eloquent no vuelve a leer la fila después del INSERT** -- el objeto en memoria se queda con el
  valor que PHP mandó (el default de `$attributes`), no con el que el trigger decidió de verdad.
  Se encontró con el test de "cambio de lugar en guía asegurada" (esperaba `PENDIENTE_APROBACION`,
  el objeto en memoria decía `APLICADA`; por SQL crudo, sin Eloquent de por medio, el valor real
  siempre fue el correcto). Aplica a **cualquier** modelo de cualquier fase anterior cuyo INSERT
  pase por un trigger que toque columnas -- quedó documentado en el modelo
  (`SolicitudCambioEntrega`) y acá para que la próxima sesión lo tenga en cuenta: si algún día se
  conecta esto a un controller real, hace falta `->refresh()` después de `create()` antes de leer
  `estado`.
- **Verificado contra el tenant real de la demo**: las 3 migraciones de esquema corrieron limpias.
- Tests nuevos: `tests/Feature/ComunicacionDomainTest.php` (7: notificación con su plantilla,
  enlace de destinatario con hash/resolución/revocación, cambio de fecha simple, cambio de lugar
  sin OTP rechazado, cambio de lugar en guía asegurada queda pendiente de aprobación, guía ya
  entregada no admite más cambios, mensaje entrante asociado a la guía).

## Migración al dominio STAGE-CARGO — Fase 9: control y posventa (20/11/2026)

`regla_excepcion`+`excepcion`, `reclamo`+`reclamo_documento`, `ajuste_guia`, `custodia` (sección 14
del `.sql`). Es la fase más liviana desde la 7: **sin funciones nuevas de Postgres** -- toda la
lógica de negocio acá son CHECK constraints e índices únicos parciales, igual que `tarifa_seguro`
o `cuenta_corriente_mov` de fases anteriores que tampoco necesitaron PL/pgSQL propio.

- `regla_excepcion` es el catálogo configurable de reglas de detección de anomalías (sin lectura
  hace N horas, faltante de manifiesto, fuera de secuencia, daño, etc.); `excepcion` es la
  instancia real detectada, contra guía, pieza, manifiesto o sucursal (al menos una referencia
  tiene sentido, pero a diferencia de otras tablas de fases anteriores no se forzó con
  `num_nonnulls` porque el `.sql` original tampoco lo hace -- una excepción de nivel sucursal, por
  ejemplo, no tiene guía ni pieza).
- `ux_excepcion_pieza_tipo` (índice único parcial `WHERE estado <> 'CERRADA'`) fuerza una sola
  excepción abierta por **pieza** y tipo -- ojo, es por pieza, no por guía: dos excepciones del
  mismo tipo sin `pieza_id` (ambas a nivel guía, por ejemplo) no chocan entre sí porque Postgres
  trata cada `NULL` como distinto en un índice único. Verificado con test explícito para no
  repetir la confusión.
- `reclamo.numero` es un `bigint` simple y único, sin generador automático (mismo criterio que
  `despacho.numero`/`manifiesto.numero` de la fase 6: lo asigna quien lo crea). El CHECK
  `monto_aprobado <= tope_asegurado` (cuando ambos existen) replica tal cual la regla del `.sql`;
  `tope_asegurado` lo tiene que completar quien cree el reclamo leyendo `guia_seguro` (fase 3) --
  no hay trigger que lo calcule solo.
- `ux_custodia_vigente` (índice único parcial `WHERE estado = 'VIGENTE'`) fuerza una sola custodia
  vigente por guía -- cerrar la custodia (`estado` a `DEVUELTA`/`RETIRADA`/etc.) libera el hueco
  para abrir una nueva. Verificado con test en ambos sentidos (rechaza la segunda vigente, admite
  la segunda tras cerrar la primera).
- **Mismo bug de timestamps ya conocido (EventoTracking/MensajeEntrante/fase 8), encontrado otra
  vez acá en 3 modelos nuevos**: `excepcion` (usa `detectada_en`/`cerrada_en`), `ajuste_guia` (usa
  `registrado_en`) y `custodia` (usa `inicio`/`cerrada_en`) no tienen columnas reales
  `created_at`/`updated_at` -- poner solo `const UPDATED_AT = null;` no alcanza, Eloquent sigue
  intentando escribir `created_at` por defecto. Los 3 se corrigieron con `public $timestamps =
  false;` completo antes de poder insertar una sola fila (atrapado por el smoke test de esta misma
  fase, no llegó a los tests de Pest).
- **Verificado contra el tenant real de la demo**: las 3 migraciones de esquema corrieron limpias.
- Tests nuevos: `tests/Feature/ExcepcionControlDomainTest.php` (8: excepción se abre en ABIERTA y
  se asocia a su regla, dos excepciones abiertas del mismo tipo sobre la misma pieza se rechazan,
  una excepción cerrada no bloquea abrir otra del mismo tipo, reclamo se asocia a su excepción y
  admite documentos, reclamo rechaza monto aprobado por encima del tope asegurado, ajuste de guía
  registra valor anterior/nuevo, una guía solo admite una custodia vigente a la vez, cerrar una
  custodia permite abrir otra sobre la misma guía).

## Migración al dominio STAGE-CARGO — Fase 10: StageAIR, carga aérea (20/11/2026)

`vuelo`+`vuelo_reserva` (sección 11b del `.sql`) con `fn_valida_seguridad_vuelo()` real, e
`inspeccion_seguridad` (sección 14b del `.sql`). **Última fase del plan de 10 -- la migración al
dominio STAGE-CARGO queda completa** (quedan solo los 4 puntos de wiring de aplicación listados
abajo en "Explícitamente NO hecho todavía", que son decisiones de producto, no técnicas).

- `fn_valida_seguridad_vuelo()` (trigger `BEFORE INSERT OR UPDATE OF estado ON vuelo_reserva`):
  una reserva solo puede pasar a `CONFIRMADA`/`EMBARCADA` si la guía tiene una `inspeccion_seguridad`
  con `resultado='APROBADA'`, **o** el cliente es "expedidor conocido" vigente
  (`cliente.expedidor_conocido`/`expedidor_conocido_vence`, columnas que ya existían desde la fase
  1 sin que nada las usara todavía) -- verificado con test en ambas ramas (inspección aprobada, y
  expedidor conocido sin inspección), y con el rechazo cuando ninguna de las dos aplica.
- `inspeccion_seguridad` tiene el mismo CHECK `num_nonnulls(guia_id, contenedor_id) = 1` que ya se
  usó en `manifiesto_item` (fase 6) -- una inspección es de una guía o de un contenedor, nunca de
  ambas ni de ninguna.
- **Cierra el FK diferido `despacho.vuelo_id`** (quedó sin constraint desde la fase 6 porque
  `vuelo` todavía no existía) con una migración `Schema::table('despacho', ...)` aparte, igual
  patrón que `add_deferred_tarifa_foreign_keys` de la fase 3. Es el último FK diferido que quedaba
  abierto en todo el plan.
- Mismo bug de timestamps ya conocido (EventoTracking/fase 8/fase 9): `vuelo`, `vuelo_reserva` e
  `inspeccion_seguridad` no tienen `created_at`/`updated_at` reales -- los 3 llevan
  `public $timestamps = false;` desde que se escribieron, sin que hiciera falta que el smoke test
  lo atrapara esta vez (ya se sabía qué buscar).
- **Flakiness de infraestructura de tests encontrada (no es un bug de esta fase ni del dominio)**:
  el primer intento de correr `StageAirDomainTest.php` falló 1/6 con
  `SQLSTATE[55006]: Object in use` al `DROP DATABASE` en el `tearDown()` -- Postgres reportó una
  sesión todavía usando esa base justo después de `tenancy()->end()`. Eso dejó 2 filas de tenant
  huérfanas en `central_db_testing` (sin su base de datos físicamente borrada), que en la corrida
  siguiente chocaron contra el `UNIQUE` de `tenants.id`. Se limpiaron a mano con
  `pg_terminate_backend()` sobre `pg_stat_activity` antes del `DROP DATABASE`; tras eso, 3 corridas
  seguidas del archivo pasaron 6/6 sin volver a fallar. Si esto se repite seguido en sesiones
  futuras, considerar que `CreatesTenants::cleanupTenants()` llame algo como
  `pg_terminate_backend` antes de `Tenant::delete()`, no solo `tenancy()->end()`.
- **Verificado contra el tenant real de la demo**: la migración de esquema corrió limpia.
- Tests nuevos: `tests/Feature/StageAirDomainTest.php` (6: vuelo se crea programado y admite
  reservas, confirmar sin inspección ni expedidor conocido se rechaza, inspección aprobada habilita
  confirmar, expedidor conocido vigente también habilita confirmar sin inspección, inspección exige
  guía o contenedor, despacho se asocia a su vuelo vía el FK recién cerrado).

## Explícitamente NO hecho todavía (fuera de alcance de esta tanda)

- El resto de las fases del charter: `REVOKE` a nivel de rol Postgres sobre `activity_log` (la
  tabla existe y audita, pero sigue sin el candado a nivel de base de datos que pedía la
  revisión técnica — un admin con acceso directo a Postgres todavía podría editarla), resto del
  Admin SaaS (Filament, planes, onboarding automático), apps móvil/web/landing.
- "Pago a comercios" (T22) — no hay modelo `Comercio` real todavía, ver nota arriba.
- Sin endpoint para editar una guía existente ni para cambiar su estado vía API (hoy el único
  camino real para cambiar `status` es `$shipment->update()` directo, no hay
  `UpdateShipmentStatusAction` ni `PATCH /shipments/{id}`) — el historial ya está listo para
  cuando se agregue.
- Despacho local/última milla (qué pasa con una guía después de que su manifiesto llega a la
  bodega de destino) — fuera de este alcance, queda para el panel de despacho (T32).
- `merchant_code` es texto libre, no una FK a un modelo `Comercio` real (no existe todavía,
  Fase 7/WebAPP) — la tarifa plana funciona, pero sin validar que el código corresponda a un
  comercio real registrado.
- Las tarifas `volumetric` son globales (1 config activa) — no varían por ruta/departamento como
  sí lo hacen `zone` e `interdepartamental`. Si hace falta un precio por kg distinto según destino,
  esto va a necesitar una vuelta más.
- El contrato OpenAPI documenta lo que YA existe (login/logout/me/shipments) — no se escribió
  ningún endpoint nuevo solo para "llenar" el contrato; a medida que se agreguen endpoints reales
  (T18, T22, etc.) van a aparecer solos (Scramble los infiere de las rutas/controllers).
- **Horizon** — bloqueado por plataforma (pcntl/posix no existen en Windows), ver sección de T07
  arriba. `queue:work` sigue siendo el runner de cola en desarrollo.
- Reglas de rama en GitHub (branch protection) — ver nota en la sección de T02.
- CI sin step de deploy a staging (no hay ambiente real a donde desplegar todavía).
- No se confirmó el run real del workflow actualizado en GitHub Actions (sin `gh` instalado en
  esta máquina) — todo lo que corre el workflow se corrió local contra Postgres real antes de
  subir, pero el servicio `postgis/postgis` en el runner de GitHub específicamente no se vio
  correr en vivo todavía.
- Sin UI para leer/marcar como leídas las notificaciones (`$courier->notifications`) — hoy solo
  se verificó por tinker/SQL directo.
- El rol de `routes/api.php` solo cubre login/logout/me de `super_admins` — nada del resto de
  Admin SaaS (T38-T42) tiene endpoint todavía.
- `.env` sigue con credenciales de desarrollo compartidas con el LMS (`postgres`/`postgres`) — no
  apto para nada más allá de esta máquina de desarrollo.
- El contenedor Redis es de desarrollo (sin password, sin persistencia configurada más allá del
  default de la imagen) — no apto para producción tal cual.
- Reverb solo se probó arrancado a mano desde la terminal — falta correrlo como servicio
  (supervisor/systemd o lo que diga la guía de instalación) para que sobreviva un reinicio.
- `/shipments` no tiene auth todavía (cualquiera que conozca la URL del tenant la ve) — falta
  antes de que esto sea algo más que una demo.
- Endpoint de "contacto" (T52) — sin definir todavía a dónde va ese mensaje (correo/tabla/rol
  notificado), ver nota en la sección de T52 arriba.
- `notification_logs` del canal `broadcast` no distingue "aceptado para encolar" de "Reverb lo
  recibió de verdad" — ver la sección de T20 arriba. Canal `webhook` (comercios) tampoco existe.
- "Entrega fallida/reprogramada" y "paquete entregado con foto POD" de la matriz de T20 no
  tienen todavía un disparador propio más allá del `status` genérico de `ShipmentStatusUpdated`
  (no hay un campo de "motivo de falla" ni POD real — eso es T48, app móvil).
- Plantillas de correo white-label (T27) siguen sin existir — el `mail` de las notificaciones de
  T20 usa `MailMessage` plano de Laravel, sin logo/colores/Reply-To por tenant todavía.
- Rol `merchant`/comercio (T05) — RESUELTO en T62: el usuario decidió seguir al charter, ver esa sección.
- `Settlement` tipo `merchant_payout` ("pago a comercios") — columna lista desde T05, sin Action
  que la use todavía; ver la sección de T62.
- Webhooks ENTRANTES de Shopify/WooCommerce — RESUELTO en T67, ver esa sección.
- `activity_log.subject_id`/`causer_id` bigint — RESUELTO en la fase 2 de STAGE-CARGO (20/11): se
  ensanchó a `string` en central y tenant, ya cubre `Tenant` (id string) y `Guia` (UUID) por igual.
- Disco `cold_storage` (T68) sigue sobre `local` en este entorno — falta configurar
  `COLD_STORAGE_DRIVER=s3` + credenciales reales de S3/Spaces para producción.
- `invoices` (T05) es solo esquema — T25 (SIN) sigue bloqueado, nada escribe ahí.
- `min_weight`/`max_weight` de `rates` y `payment_method`/`merchant_id` de `shipments` (T05) no
  se agregaron — ver razones en la sección de T05.
- **Migración al dominio STAGE-CARGO (10 fases) — COMPLETA** (20/11, ver plan en
  `rippling-watching-stallman.md` y las secciones de Fase 1-10 arriba). Todo el esquema y las
  funciones PL/pgSQL del `.sql` están migrados y verificados contra el tenant real de la demo.
  El seguro opcional, `fn_confirmar_preguia` y el cutover de `ManifestController` ya se conectaron
  (ver secciones siguientes). El usuario decidió explícitamente **no** cortar `SettlementController`
  todavía (ver esa sección) -- ni `arqueo` (caja por sucursal/turno) ni `liquidacion_cod` (pago al
  cliente/comercio, dirección de plata opuesta) cumplen el rol real de "cierre de cash de un
  mensajero" que hace `Settlement` hoy; ese concepto de negocio hay que diseñarlo antes de poder
  cortar algo. La autogestión del destinatario (fase 8) ya se conectó también (ver sección más
  abajo) -- **las 4 integraciones de aplicación identificadas tras completar las 10 fases quedan
  resueltas** (3 cutovers/wiring reales + 1 decisión explícita de no cortar Settlement todavía).

## Wiring de aplicación: seguro opcional en `CreateGuiaAction` (20/11/2026)

Conecta `guia_seguro`/`guia_seguro_item` (esquema y triggers reales desde la fase 3, sin que nada
los llamara) a `CreateGuiaAction` -- el primero de los 4 puntos de wiring pendientes que quedaban
tras completar las 10 fases.

- **`SeguroResolver`** (`app/Support/Seguros/`, mismo patrón que `TarifaResolver`): calcula la
  prima server-side a partir de `tarifa_seguro` -- nunca se confía en una tasa/prima que venga del
  cliente. `prima = max(valor_asegurado * tasa, prima_minima)`, y rechaza con
  `ValidationException` (422, sin tocar la BD) si no hay `tarifa_seguro` activa para la categoría o
  si `valor_asegurado` supera `valor_max_asegurable`.
- **`CreateGuiaAction::asegurar()`**: si `$data['seguro']` viene, actualiza `guia`
  (`asegurado`/`valor_declarado`/`importe_seguro`/`importe_total`) y crea `guia_seguro`+
  `guia_seguro_item` **en una sola transacción explícita** -- necesario porque
  `tg_seguro_electronico`/`tg_seguro_electronico_item` (fase 3) son `CONSTRAINT TRIGGER
  DEFERRABLE INITIALLY DEFERRED`: sin la transacción explícita, cada INSERT es su propia
  transacción implícita y el trigger validaría la suma de `guia_seguro_item` contra
  `valor_asegurado` ANTES de que los items existieran.
- **No se duplicó en PHP la regla "el servicio debe admitir seguro"** (`fn_guia_valida_seguro`,
  trigger inmediato sobre `guia`) -- se deja que la propia BD la haga cumplir y la excepción de
  Postgres se propague, mismo criterio que el resto del dominio STAGE-CARGO (la BD es la fuente de
  verdad de las reglas de negocio, no se reescriben en PHP).
- **Hallazgo real, no es un bug, es una diferencia de tipo de excepción a tener en cuenta**: el
  rechazo de `fn_guia_valida_seguro` (trigger inmediato sobre `guia`) sale como
  `Illuminate\Database\QueryException`, como cualquier otro rechazo de este dominio -- pero el
  rechazo de `fn_valida_seguro_electronico` (CONSTRAINT TRIGGER diferida) sale como un
  `PDOException` crudo, sin envolver, porque el error ocurre al hacer COMMIT de la transacción, no
  durante un `->statement()` puntual que Laravel pueda envolver. Cualquier código que capture
  `QueryException` para traducir errores de negocio a una respuesta HTTP se va a perder este caso
  específico -- documentado en el test y en el docblock de `asegurar()`.
- `GuiaController::apiStore` valida la forma de `seguro` (categoría/valor/contenido, items
  obligatorios solo si `categoria=ELECTRONICO`) -- la regla de negocio en sí (servicio admite
  seguro, tope por categoría, items cuadran) la siguen validando la BD y `SeguroResolver`, la
  validación de Laravel acá es solo de forma. `MerchantController::storeShipment` (flujo
  bulk/e-commerce) no se tocó -- el seguro es un flujo interactivo de mostrador, no tiene sentido
  en una carga masiva.
- Tests nuevos en `tests/Feature/CreateGuiaActionTest.php` (+5: GENERAL calcula la prima server-side,
  ELECTRONICO exige que los items cuadren con el valor asegurado -- incluida la rama de rechazo con
  `PDOException` y el rollback limpio, servicio que no admite seguro se rechaza, categoría sin
  tarifa activa se rechaza sin tocar la BD, valor sobre el tope de la categoría se rechaza).
  Verificado con tinker contra un tenant real antes de escribir los tests (6 escenarios: 2 felices,
  4 de rechazo).

## Wiring de aplicación: `fn_confirmar_preguia` en `CreateGuiaAction` (20/11/2026)

Conecta `fn_confirmar_preguia()` (función real de Postgres desde la fase 5, sin que nada la
llamara) a `CreateGuiaAction` -- segundo de los 4 puntos de wiring pendientes.

- Si `direccion_recojo_id` viene en los datos, `CreateGuiaAction::confirmarPreguia()` llama a
  `Guia::confirmarPreguia()` (ya existía, solo nada la invocaba) pasando `recojo_ventana_desde`/
  `recojo_ventana_hasta` convertidos a `Carbon` -- la función junta la guía a una `solicitud_recojo`
  existente que cubra esa ventana (mismo cliente+dirección) o crea una nueva, y pasa `guia.estado`
  a `RAS`.
- **Conectado solo en `MerchantController::storeShipment`, no en `GuiaController::apiStore`** --
  decisión real tomada acá: `apiStore` es el flujo de mostrador (`canal=MOSTRADOR`), donde la guía
  arranca en `REC` porque el cliente ya trajo el paquete en persona; pedir un recojo ahí es una
  contradicción y la función lo rechaza (`estado <> 'PRE'`). El flujo de comercio/e-commerce
  (`canal=API`, arranca en `PRE`) es donde "el courier pasa a recoger a mi dirección" tiene sentido
  real. `direccion_recojo_id` se valida con `Rule::exists('direccion','id')->where('cliente_id',
  ...)` scoped al propio comercio -- nunca puede pedir un recojo en la dirección de otro cliente.
- **La función hace su propio `UPDATE guia`/`INSERT evento_tracking` por SQL directo** (no pasa por
  Eloquent) -- mismo patrón ya documentado en la fase 8 (trigger que reescribe una fila sin que
  Eloquent se entere): `confirmarPreguia()` llama `$guia->refresh()` después de invocar la función,
  sin eso el objeto en memoria se queda con `estado=PRE` aunque la BD ya diga `RAS`.
- **No se duplicó en PHP la regla de precondición (`estado` debe ser `PRE`, debe haber al menos
  una `pieza`)** -- se deja que la función la haga cumplir, mismo criterio que `asegurar()`.
- Verificado con tinker contra un tenant real antes de escribir los tests (4 escenarios: confirma y
  pasa a RAS, dos guías con ventana compatible reusan la misma `solicitud_recojo` y acumulan
  `piezas_estimadas`, sin dirección de recojo no cambia nada, y MOSTRADOR+recojo se rechaza).
- Tests nuevos en `tests/Feature/CreateGuiaActionTest.php` (+4). Un detalle encontrado al escribir
  el primer test: el orden de `guia->eventos` para dos eventos creados en el mismo segundo
  (`Guía creada` + el `RAS` que inserta la función) no es determinístico -- `eventos()` ordena solo
  por `ocurrido_en` sin un desempate por `id`/`created_at`, así que el test verifica el conjunto de
  estados (`assertEqualsCanonicalizing`), no el orden exacto. No es un bug de esta fase, es una
  propiedad preexistente de la relación que conviene tener en cuenta si alguna vez hace falta un
  orden estable de verdad.
- Fase 2b — RESUELTA (20/11), ver su sección arriba. `shipments` queda congelado como histórico.
- Migración de datos reales del sistema legado (`Courrier.sql`/MySQL) que las 2 empresas operan
  hoy — sigue pendiente como "Fase 0.5" (auditoría del sistema actual), nunca iniciada.
- Decisión de frontend para StageCLI/StageADMIN/StageLOG/StageAIR (React/Vite vs Blade/Livewire vs
  Inertia) — independiente de la decisión de backend ya tomada (Laravel). El export de Figma Make
  en `docs/Cargo/Diseñar StageCLI y StageMessenger/` es solo referencia visual, no se decidió si se
  adopta ese stack de frontend.
- App Android nativa de StageMESSENGER — cliente aparte, consumiría la misma API REST; nada
  empezado.

## Cutover de `ManifestController` a `manifiesto`/`despacho`/`manifiesto_item` (20/11/2026)

Decisión explícita del usuario (vía pregunta, dos decisiones separadas): cutover **completo** de
`ManifestController` hacia los modelos de la fase 6, pero **sin** cortar `SettlementController`
todavía (ver el hallazgo de esa sección más abajo). Reemplaza `Manifest`/`manifests` (T19).

- **No es un reemplazo 1:1 de modelo** -- `Manifest` ligaba la guía directo (`guia.manifest_id`);
  `manifiesto_item` no tiene `guia_id`, solo `pieza_id`/`contenedor_id`. Una guía entra al
  manifiesto vía su (única, hoy) pieza. `Manifiesto::guias()` por eso no es una relación Eloquent
  real, es un método que junta `items.pieza.guia` a mano.
- **Contrato de API nuevo a propósito** (rompe el viejo, es lo que pide un cutover real):
  `sucursal_origen_id`/`sucursal_destino_id` reales en vez de `origin_city`/`destination_city`/
  `origin_department`/`destination_department` como texto libre. La regla de negocio
  "interdepartamental" se preserva igual, solo que ahora compara vía
  `sucursal.ciudad.departamento` en vez de los campos de texto del manifiesto viejo.
  `courier_id` (un `user`) desaparece -- el nuevo modelo despacha con `transportista_id`
  (`transportista`, una empresa/flota, no necesariamente un usuario del sistema) + `vehiculo_id`
  opcional, concepto que no existía antes de la fase 6.
- **Recepción en 2 pasos reales, no 1** -- `fn_recepcion_teorica()` ("todo lo que salió, llegó",
  pasa todo de CARGADO a RECIBIDO_TEORICO) y `fn_recepcion_fisica_cerrar()` (cierra, convierte en
  FALTANTE lo que nadie escaneó). Entre medio hay un paso granular que `Manifest` viejo no tenía
  ni podía tener (no existía el concepto de pieza individual): `ReceiveManifiestoItemAction` marca
  una pieza puntual como físicamente escaneada. Verificado con test explícito el caso "nadie
  escaneó" -- el item queda FALTANTE y el manifiesto pasa a CON_DIFERENCIAS.
- **Sin motor de consolidación/transbordo multi-tramo en esta primera vuelta** -- `despacho_manifiesto`
  soporta que un manifiesto viaje por varios `despacho` (hubs intermedios, `orden`), y
  `fn_plan_tramos()` (fase 6) ya sabe planificar esa ruta, pero `DispatchManifiestoAction` de este
  cutover solo crea **un** despacho directo (origen→destino del manifiesto, `orden=1`). Consolidar
  por hub es una funcionalidad real aparte, no bloqueaba este cutover.
- **`Manifest`/`manifests` queda congelado, no borrado** -- a diferencia de otros casos de esta
  sesión donde "nada lo usaba todavía", acá `shipments.manifest_id` (histórico congelado de la fase
  2b) y `guia.manifest_id` siguen con FK real a esa tabla; borrarla las rompería. Mismo criterio que
  `shipments`/`Shipment`.
- `RangoNumeracion::reservarNumero()` (fase 2) ahora también genera `manifiesto.numero` (el tipo
  `'MANIFIESTO'` ya estaba en el CHECK desde la fase 2, sin uso) y `despacho.numero` (tipo
  `'DESPACHO'` nuevo, agregado al CHECK en esta migración).
- `AddGuiaToManifiestoAction::handle()` es idempotente: agregar la misma guía dos veces al mismo
  manifiesto no duplica el `manifiesto_item` -- verificado con test explícito (bug potencial real
  si alguna UI reintenta el POST sin deshabilitar el botón).
- Las 4 Actions viejas (`CreateManifestAction`/`AddGuiaToManifestAction`/`DispatchManifestAction`/
  `ReceiveManifestAction`) se borraron -- nada más las usaba. `ManifestLifecycleTest.php` se
  reescribió completo contra el flujo nuevo (5 tests: ciclo completo con ruta rechazada,
  idempotencia al agregar, ciclo despacho→recepción teórica→item escaneado→recepción física,
  item nunca escaneado queda FALTANTE, no se puede despachar vacío).
- Verificado: 8 rutas nuevas (`route:list --path=manifests`), migración del nuevo tipo de
  `rango_numeracion` corrida contra el tenant real de la demo, 5/5 tests nuevos.

## Wiring de aplicación: autogestión del destinatario (20/11/2026)

Conecta `enlace_destinatario`+`solicitud_cambio_entrega` (fase 8, con `fn_valida_cambio_destinatario()`
real) a controllers de verdad -- último de los 4 puntos de wiring pendientes tras completar las 10
fases. A diferencia de los wirings anteriores de esta sesión (que solo agregaban tests contra la
Action), esta vez los tests golpean las **rutas HTTP reales** (`getJson`/`postJson` contra el
dominio del tenant), porque la superficie nueva es justamente pública.

- **`DestinatarioController` (público, sin Sanctum)** -- la identidad la da el token de
  `enlace_destinatario` (pensado para mandarse por WhatsApp al celular real del destinatario), no
  una sesión. `GET /api/destinatario/{token}` muestra la guía (mismo criterio de privacidad que
  `PublicController::tracking()`) + qué cambios admite el servicio. `POST .../cambios` **solo
  acepta `FECHA`/`INSTRUCCION`**.
- **Por qué solo esos 2 tipos en el endpoint público -- decisión de seguridad, no de negocio**:
  `fn_valida_cambio_destinatario()` exige `verificado_otp=true` para `DIRECCION`/
  `RETIRO_SUCURSAL`/`AUTORIZADO` (salvo canal CALLCENTER), y este proyecto no tiene ningún
  proveedor de OTP real (no hay envío/verificación de código en ningún lado). Aceptar un
  `verificado_otp` que mande el propio request público sería fabricar una verificación falsa --
  eso sí sería un hueco de seguridad real introducido por este wiring, no una regla de negocio
  para traducir. Verificado con test explícito: pedir `DIRECCION` por el endpoint público da 422
  **sin tocar la BD** (ni se crea la `solicitud_cambio_entrega`).
- **Los otros 3 tipos quedan solo para el lado interno** -- 2 endpoints nuevos en `GuiaController`
  (autenticados, Sanctum):
  - `POST /shipments/{guia}/enlace-destinatario` -- genera un enlace nuevo (`EnlaceDestinatario::
    generarPara()`, ya existía desde la fase 8), devuelve el token en claro **una sola vez** (mismo
    criterio que `IdempotencyKey`/`webhook_token`: nunca se guarda sin hashear). Mandarlo por
    WhatsApp de verdad sigue sin estar conectado (no hay proveedor configurado) -- por ahora el
    agente lo copia a mano.
  - `POST /shipments/{guia}/cambios-entrega` -- cualquier tipo, canal `CALLCENTER` siempre (el
    único que la función deja pasar sin `verificado_otp`): se asume que el agente ya verificó la
    identidad por teléfono antes de registrar el cambio.
- **`RegistrarCambioEntregaAction`** -- compartida por ambos controllers (varía solo el canal y
  qué tipos deja pasar cada uno antes de llegar a la Action). Hace `->refresh()` después de
  `create()`, mismo motivo ya documentado en `SolicitudCambioEntrega` (trigger `BEFORE INSERT` que
  reescribe `estado`, Eloquent no se entera solo). Verificado con test real de extremo a extremo vía
  HTTP: un cambio de `DIRECCION` en una guía asegurada, registrado por CALLCENTER (sin OTP), igual
  queda en `PENDIENTE_APROBACION` -- confirma que el `->refresh()` funciona también cuando la
  respuesta sale por JSON, no solo en el objeto PHP en memoria.
- **`EnlaceDestinatario::resolverToken()` ahora incrementa `usos`/`ultimo_uso`** -- esas columnas
  existían desde la fase 8 sin que nada las escribiera.
- **Lo que queda explícitamente sin conectar, documentado para no repetir la pregunta**: enviar la
  notificación real por WhatsApp (ni el link del enlace ni las plantillas de `notificacion`/
  `plantilla_notificacion` se mandan todavía a ningún proveedor -- no hay ninguno configurado);
  ingesta de `mensaje_entrante` (webhook entrante de WhatsApp) -- necesita elegir un proveedor
  (Meta Cloud API/Twilio/360dialog) antes de poder construir la verificación de firma, mismo tipo
  de decisión que `QR_PROVIDER` en otro proyecto; y un flujo de aprobar/rechazar una
  `solicitud_cambio_entrega` que quedó en `PENDIENTE_APROBACION`/`PENDIENTE_PAGO` (hoy nada
  resuelve esos estados -- quedan esperando para siempre sin un endpoint que los cierre).
- Tests nuevos: `tests/Feature/DestinatarioAutogestionTest.php` (7, todos contra rutas HTTP reales:
  ver guía por token, token inválido/vencido da 404, cambio de fecha por autoservicio se aplica
  directo, autoservicio rechaza DIRECCION sin tocar la BD, un agente genera un enlace y funciona de
  punta a punta, un agente registra DIRECCION por CALLCENTER sin OTP, DIRECCION en guía asegurada
  queda pendiente de aprobación incluso por CALLCENTER).

## Diseño nuevo: "cierre de mensajero" sobre `pago`+`jornada` (21/11/2026)

El usuario pidió seguir con esta opción (de las 3 que se le plantearon para `SettlementController`
el 20/11). A diferencia de **todos** los wirings anteriores de esta sesión, esto **no** era
traducir una función de Postgres que ya existiera -- `pago`/`arqueo`/`jornada` (fases 5 y 7) no
tenían ninguna aplicación arriba, ni falta un controller: faltaba el concepto de negocio entero.
`Settlement`/`SettlementController` (T22) sigue activo en paralelo, sin tocarse (decisión previa
del usuario).

- **Hueco real encontrado antes de poder diseñar nada**: `jornada` no tenía ningún "abrir turno" en
  la aplicación -- ni un controller, ni un seed, nada creaba una fila todavía (solo tests). Se
  resolvió con el mismo criterio de resguardo que `ResuelveUbicacionGuia`/`RangoNumeracion::
  reservarNumero()`: `ResuelveJornadaDelDia::paraCourier()` hace `firstOrCreate` por
  `user_id`+`fecha` (hoy) en vez de exigir un paso explícito de "clock in" -- no se construyó esa
  pantalla, no hacía falta para este alcance.
- **El pago en sí tampoco se creaba nunca** -- la pieza central de todo el diseño:
  `RecordGuiaEventoAction` (T45, la acción real que usa el mensajero al entregar) ahora crea un
  `pago` (`concepto='COD'`, `medio='EFECTIVO'`, `estado='CONFIRMADO'` directo porque la plata ya
  está en la mano, no "pendiente") cuando `estado=ENT` y la guía es COD con `monto_cod > 0`. Es
  `firstOrCreate` por `guia_id`+`concepto` -- idempotente, verificado con test (marcar ENT dos
  veces no duplica el pago).
- **`DeclararArqueoAction`** (mensajero): calcula `importe_esperado` sumando los `pago` CONFIRMADO
  de esa jornada (nunca un número que mande el cliente), crea el `arqueo`, pasa la `jornada` a
  CERRADA. **`ConfirmarArqueoAction`** (cajero/admin, actor distinto a propósito -- misma
  separación de funciones que `ApproveSettlementAction`, "prevención de fraude interno"): si
  `diferencia` (columna GENERATED de Postgres) es 0, pasa a CONFIRMADO y la jornada a CUADRADA; si
  no, queda CON_DIFERENCIA y la jornada se queda en CERRADA (sin cuadrar -- abrir un
  reclamo/ajuste por la diferencia es un paso aparte, fuera de este alcance).
- **Mismo gotcha de columna generada ya documentado para `Arqueo`**: `diferencia` es
  `GENERATED ALWAYS AS (importe_entregado - importe_esperado) STORED` -- `Eloquent::create()` no
  la trae de vuelta sola, `DeclararArqueoAction` hace `->refresh()` antes de devolver el arqueo.
- **2 endpoints nuevos** (`ArqueoController`): `POST /jornada/arqueo` (rol mensajero/admin, resuelve
  la jornada de HOY del propio `Auth::id()` -- nunca la de otro) y
  `POST /arqueos/{arqueo}/confirmar` (rol cajero/admin).
- **Hallazgo nuevo de infraestructura de tests (no es un bug de producción)**: escribir un test que
  hace un login real por HTTP como un usuario, y DESPUÉS otro login real como un usuario
  DISTINTO dentro del mismo test, falla -- el guard `sanctum` cachea el usuario resuelto la primera
  vez y, aunque el segundo `Bearer` sea válido y de otro usuario, sigue devolviendo el primero
  (confirmado isolando el caso: mismo token nuevo y válido, pero `EnsureRole` seguía viendo el rol
  del primer actor). Ningún test anterior de este proyecto había necesitado 2 logins reales
  distintos en un mismo test (todos los que usan Bearer solo tienen un actor). Fix:
  `Auth::forgetGuards()` antes de loguear al segundo actor. Si se repite en sesiones futuras con
  más de 2 actores en un test, va ahí.
- Tests nuevos: `tests/Feature/CierreMensajeroTest.php` (6, todos contra rutas HTTP reales: entregar
  COD crea el pago y la jornada, dos guías COD el mismo día comparten jornada, declarar+confirmar
  sin diferencia cuadra la jornada, declarar menos de lo esperado queda CON_DIFERENCIA y no cuadra,
  sin jornada abierta hoy no se puede declarar, no se puede declarar/confirmar dos veces).
  Verificado con tinker contra un tenant real (7 escenarios) antes de escribir los tests.
- Sin migraciones nuevas -- `pago`/`arqueo`/`jornada` ya existían desde las fases 5 y 7, esto es
  puro wiring de aplicación sobre esquema ya migrado.

## Autogestión del destinatario por WhatsApp — salida real (21/11/2026)

Decisión del usuario (2 preguntas): **Meta Cloud API** como proveedor, **solo salida** en esta
vuelta (sin webhook de entrada todavía -- eso necesita la firma de Meta y queda para cuando se
encare `mensaje_entrante`). Conecta el "mandarlo por WhatsApp" que había quedado explícitamente
pendiente en el wiring de autogestión del destinatario (20/11).

- **`WhatsAppSender`** (interfaz, `app/Support/WhatsApp/`) con 2 drivers, elegidos por
  `WHATSAPP_DRIVER` (`config('services.whatsapp')`, bindeado en `AppServiceProvider::register()`):
  `log` (default -- mismo criterio que el driver `log` de Mail, no revienta nada sin credenciales)
  y `meta` (`MetaWhatsAppSender`, llama de verdad a `POST /{api_version}/{phone_number_id}/messages`
  de la Graph API).
- **Solo manda plantillas, nunca texto libre** -- un mensaje iniciado por la empresa (no una
  respuesta dentro de la ventana de 24h de servicio al cliente) tiene que usar una plantilla ya
  aprobada en Meta Business Manager. El nombre de la plantilla es configurable
  (`WHATSAPP_PLANTILLA_ENLACE_DESTINATARIO`), pero el **contenido/aprobación de la plantilla es un
  paso operativo en Meta Business Manager, no algo que este código controle o pueda probar**.
- **Celular boliviano -> E.164**: Meta exige el número completo sin "+" (`59170000000`); los
  celulares de esta BD se guardan como los tipea el mensajero (8 dígitos, sin código de país) --
  `MetaWhatsAppSender::normalizarCelular()` antepone `591` si no lo trae ya. Hardcodeado a Bolivia
  a propósito, mismo criterio que el resto del proyecto.
- **`GuiaController::enlaceDestinatario()`** ahora despacha `SendWhatsAppEnlace` (Job, en cola --
  mismo criterio que `GenerateGuiaLabel`: una llamada a un proveedor externo no bloquea la
  respuesta HTTP) con el link apuntando a `/api/destinatario/{token}` -- **sigue siendo la URL de
  la API (JSON), no existe todavía una página bonita para el destinatario** (depende de la
  decisión de frontend, que sigue sin tomarse). Es un placeholder honesto, no un error.
- **Un envío fallido a Meta no rompe el flujo** -- el enlace se genera igual, el fallo solo queda
  logueado (`Log::error`). Mandar el WhatsApp es best-effort; la autogestión en sí (el token/link)
  ya es válida apenas se crea, sin depender de que WhatsApp confirme la entrega.
- **Explícitamente sin conectar todavía** (anotado para no repetir la pregunta): el webhook de
  entrada (`mensaje_entrante`, botones/texto/audio del destinatario) -- necesita la verificación de
  firma `X-Hub-Signature-256` de Meta, que es un desarrollo aparte con su propio riesgo (firma mal
  verificada = cualquiera puede inyectar mensajes falsos); mandar la notificación por WhatsApp en
  otros puntos del flujo (cambios de estado, confirmación de cambio de entrega) -- este wiring solo
  cubre el punto pedido (generar el enlace); y la plantilla real en Meta Business Manager, que el
  usuario tiene que crear y mandar a aprobar aparte.
- Tests nuevos: `tests/Feature/WhatsAppEnlaceDestinatarioTest.php` (4: driver `log` no llama a nada
  externo, Meta Cloud API recibe la plantilla+celular normalizado correctos, un fallo de Meta no
  rompe el flujo y solo queda logueado, normalización de celular boliviano a E.164).

La revisión técnica del charter recomendaba **single-tenant o multi-tenant trivial** en Fase 1-2
(sin provisioning automático ni Admin SaaS hasta tener un 3er cliente confirmado). La guía de
instalación, el whiteboard y el sheet ya construidos (ver Claude Docs) asumen multi-tenant
automático completo desde el día uno. Este scaffold siguió esa decisión ya tomada (se creó
`central_db` con ese nombre, patrón `stancl/tenancy`) — no se volvió a cuestionar acá, pero queda
anotado por si en algún momento se quiere revisar.

## StageBACK — alta real de empresa + admin inicial (T39) (21/11/2026)

El usuario retomó explícitamente StageBACK (antes "Admin SaaS" en el Sheet, T38-T42, dejado
pendiente el 19/11 por el cambio de stack Filament→Inertia.js -- ver esa sección). Arranca por el
primer bloque pedido: alta real de una empresa + su primer admin, backend puro (sin tocar
Inertia/Vue, consistente con todo lo demás de esta sesión).

- **`CrearEmpresaAction`** -- a diferencia de `tenants:crear-prueba` (CLI, T04, solo QA: no crea
  admin, no pone `name`/`plan`/`status`), esto es lo que un `super_admin` haría para un cliente
  real. `Tenant::create()` ya dispara, síncrono (`TenancyServiceProvider`,
  `shouldBeQueued(false)`), `CreateDatabase`+`MigrateDatabase` -- la BD del tenant sale completa
  (esquema STAGE-CARGO + catálogos, sembrados directo en las migraciones) antes de que la Action
  intente crear el admin adentro. `SeedDatabase` (el job) sigue comentado en
  `TenancyServiceProvider` -- no hace falta, los catálogos (país/ciudad/motivo/estado_tracking)
  se insertan directo en las migraciones de la fase 1, no en un Seeder aparte.
- **No se puede hacer rollback de un `CREATE DATABASE`** con una transacción SQL normal -- si algo
  falla después (dominio duplicado, admin inválido), la Action limpia a mano (borra el dominio y
  el tenant, lo que dispara `DeleteDatabase`) para no dejar una empresa a medio dar de alta.
- **La contraseña del admin sale UNA sola vez**, en la respuesta del alta -- mismo criterio que
  `EnlaceDestinatario`/`webhook_token`: se genera random (`Str::password(16)`), nunca se vuelve a
  poder leer después. No hay invitación por correo todavía (no hay flujo de reset de password
  real en este proyecto) -- el `super_admin` se la pasa al cliente por fuera.
- **Verificado de punta a punta con curl real** (no solo Pest): alta completa contra Postgres real,
  confirmando que el admin generado puede loguearse de verdad en el subdominio nuevo con la
  contraseña temporal devuelta.
- **2 rutas nuevas**, ambas detrás de `auth:sanctum` en el dominio central: `POST /api/empresas`
  (alta) y `GET /api/empresas` (listado con su plan, lo mínimo que pide "parámetros globales" del
  4.6 -- el resto, catálogos/plantillas realmente centralizados y monitoreo, sigue sin construir).
- **2 bugs reales de infraestructura de tests encontrados y corregidos en
  `tests/Concerns/CreatesTenants.php`** (usado por *todos* los tests de este proyecto que crean
  tenants reales, no solo este):
  1. Si el último request real de un test fue contra el dominio de un tenant (ej. el login del
     admin nuevo), el "default connection" del proceso se queda en `tenant` -- Laravel no lo
     revierte solo al terminar un request simulado de test (sí lo hace en producción, vía el
     ciclo de vida real de un request). Sin esto, la limpieza de `tearDown()` corría sus queries
     sobre `tenants`/`domains` contra la BD del tenant por error (`relation "domains" does not
     exist`). Fix: `tenancy()->end()` al entrar a `cleanupTenants()`, más usar
     `DB::connection(config('tenancy.database.central_connection'))` explícito en vez de confiar
     en "la default" para esas queries.
  2. La flakiness de "Object in use" ya documentada (fase 10, StageAIR) resultó más seria de lo
     que parecía: `Tenant::delete()` borra la fila de `tenants` (se confirma sola, sin
     transacción) **antes** de disparar `TenantDeleted`→`DeleteDatabase` -- si ese job revienta
     por la conexión todavía viva (Postgres remoto, el cierre del socket del lado del servidor
     puede tardar un instante más que el `purgeTenantConnection()` del lado de PHP), la fila ya
     quedó borrada pero la BD física queda huérfana. Reintentar con `Tenant::find($id)?->delete()`
     no sirve (la segunda vuelta no encuentra fila, no reintenta el DROP) -- quedaron 3 BDs
     huérfanas reales de sesiones anteriores encontradas y limpiadas a mano verificando esto
     (`tenant_test-empresa-smoke`, `tenant_test-fase2b-smoke`, `tenant_test-alta-empresa`). Fix:
     borrar la fila y mandar el `DROP DATABASE` por separado, cada uno con su propio reintento (3
     intentos, `pg_terminate_backend` + una espera corta entre medio).
- Tests nuevos: `tests/Feature/EmpresaOnboardingTest.php` (5: alta real crea la BD migrada + el
  dominio + un admin que puede loguearse de verdad, slug repetido se rechaza sin tocar la BD, slug
  con mayúsculas/espacios se rechaza, sin token de super_admin se rechaza, listar empresas incluye
  el plan). Primer test de este proyecto contra el dominio **central** (hasta ahora todos los
  tests eran contra un dominio de tenant).
- Suspender/editar una empresa existente ya se conectó (ver sección siguiente). **Explícitamente
  sin hacer todavía** (resto del 4.6 StageBACK): límites por plan realmente aplicados (hoy
  `plan_id` es solo un dato, nada lo hace cumplir), catálogos/plantillas de notificación
  verdaderamente centralizados (hoy cada tenant tiene su propia copia independiente, sembrada en
  su propia migración), monitoreo (uso/errores/salud por empresa), página web pública de la
  empresa (F3, ni se esperaba todavía), invitación por correo al admin en vez de contraseña
  temporal entregada a mano.

## StageBACK — suspender/editar una empresa existente (21/11/2026)

Completa el resto del bloque "empresas afiliadas" (4.6): `ActualizarEmpresaAction` (nombre, plan,
dominio propio, branding -- nunca `status`/`slug`/`id`), `SuspenderEmpresaAction`/
`ReactivarEmpresaAction` (transiciones separadas, cada una con su guarda de estado), y
`RejectSuspendedTenant` (middleware nuevo).

- **"Suspender" bloquea de verdad, no es solo un dato** -- decisión explícita, consistente con
  "no dejar features a medias": `RejectSuspendedTenant` va en la cadena de middleware de
  `routes/tenant.php` (grupos `web` y `api`), justo después de `InitializeTenancyByDomain` --
  bloquea **hasta el login**, no solo las rutas autenticadas. Verificado con curl real contra
  Postgres real: login antes de suspender funciona, después da 403, tras reactivar vuelve a
  funcionar.
- **`LogsActivity` agregado a `Tenant`** (T39/T41, el bloqueo de `subject_id` bigint vs `Tenant.id`
  string ya se había resuelto en la fase 2 de STAGE-CARGO sin que nadie lo usara todavía).
  `logFillable()` no sirve -- el `Tenant` base de stancl/tenancy usa `$guarded = []` a propósito
  (sin `$fillable` declarado, por sus columnas "virtuales" vía `data` JSON) -- se usa `logOnly()`
  con las 5 columnas reales a mano.
- **Falso positivo real perdiendo tiempo, anotado para no repetirlo**: verificando que el audit
  trail funcionara, `$activity->properties` daba `[]` siempre, pareciendo un bug real de
  interacción entre `VirtualColumn` (stancl/tenancy) y el hook `updating` de
  `spatie/laravel-activitylog`. **No era un bug** -- esta versión de `activity_log` tiene DOS
  columnas JSON, `properties` (vieja, la que lee `Activity::getProperty()`) y `attribute_changes`
  (la que realmente escribe `withChanges()`). Hay que leer `$activity->attribute_changes`, no
  `->properties`.
- **Bug real de entorno encontrado y corregido**: la migración central que ensancha
  `activity_log.subject_id`/`causer_id` a `string` (fase 2 de STAGE-CARGO, 20/11) nunca se había
  corrido contra `central_db_testing` -- solo contra el `central_db` de desarrollo. Nadie lo había
  notado porque este es el primer modelo central (`Tenant`) en usar `LogsActivity`; sin esto, el
  primer INSERT a `activity_log` en los tests reventaba (`invalid input syntax for type bigint`).
  Corrido manualmente contra la BD de testing.
- **Segundo hallazgo real de infraestructura de tests, distinto a los 2 ya documentados de
  `CreatesTenants`**: `Tenancy::initialize()` (stancl/tenancy) se salta la re-resolución del
  tenant si ya está "initialized" con el **mismo id** -- optimización inofensiva en producción
  (un request real = un proceso nuevo cada vez), pero en un test de Pest que golpea el dominio del
  **mismo tenant** dos veces, con un cambio real al medio (ej. suspenderlo desde el dominio
  central), la segunda vez reusa el objeto `Tenant` ya resuelto la primera vez -- nunca ve el
  cambio. Hace falta un `tenancy()->end()` explícito entre ambos requests para forzar la
  re-resolución. Confirmado con curl real que el código de producción no tiene este problema (cada
  request HTTP real es un proceso nuevo) -- es puramente un artefacto de cómo Pest simula varios
  requests dentro del mismo proceso.
- Tests nuevos (sumados a `EmpresaOnboardingTest.php`, ya existente): editar actualiza los campos
  permitidos y deja auditoría real (`attribute_changes`, verificado con viejo/nuevo valor),
  suspender bloquea el login y reactivar lo restaura, no se puede suspender dos veces ni reactivar
  una que no está suspendida, ver una empresa puntual incluye el plan. Suite completa 144/144.

## StageBACK — límites por plan: medir y reportar, nunca bloquear (21/11/2026)

Cierra el último punto pendiente del bloque "empresas afiliadas" (4.6). Decisión explícita del
usuario (vía pregunta): **"Solo medir y mostrar uso"** -- el charter deja dicho que "el cobro del
SaaS se definirá después", así que sin un modelo de cobro cerrado todavía, bloquear la operación
real de una empresa (ej. no dejarla crear más guías) por algo que ni se le factura sería peor que
no medir nada. Los límites **nunca** bloquean `CreateGuiaAction` ni ninguna otra operación de
tenant -- solo se exponen como dato.

- **`CalcularUsoEmpresaAction`** -- cruza al contexto del tenant (`tenancy()->initialize($tenant)`)
  para contar `guia` creadas en el mes calendario actual (mismo patrón ya usado en
  `CrearEmpresaAction` para crear el admin inicial dentro del tenant recién migrado), y compara
  contra `Plan.included_shipments`/`Plan.extra_shipment_price` (modelo de cuota mensual + precio
  por excedente, no un tope duro). Devuelve `periodo`, `plan` (o `null` si la empresa no tiene uno
  asignado), `guias_creadas`, `excedente` y `cargo_excedente_estimado` -- estos 2 últimos quedan en
  `null` (no en `0`) cuando no hay plan, para distinguir "sin excedente" de "no se puede calcular".
- **`GET /empresas/{tenant}/uso`** (`EmpresaController::uso()`), ruta central nueva en
  `routes/api.php`, mismo grupo `auth:sanctum` que el resto de StageBACK.
- Verificado con curl real contra un tenant real con plan asignado y guías reales creadas en el
  mes, y por separado contra uno sin plan asignado -- ambos casos devuelven el JSON esperado.
- **Bug de infraestructura de tests, tercera variante de la misma familia ya documentada arriba**
  (guard sanctum cacheado): esta vez el `user_id` cacheado por un login real de un test method
  ANTERIOR se cuela en `Auth::id()` de un test method DISTINTO dentro de la misma clase --
  PHPUnit corre todos los tests de una clase en un solo proceso PHP, así que el guard `sanctum`
  resuelto una vez por `postJson('/api/login', ...)` en un test queda cacheado para los que corren
  después, no solo dentro del mismo test. Acá se manifestó como un `FOREIGN KEY violation` real
  (`cliente_aprobado_por_foreign`): `Cliente::booted()` usa `Auth::id() ??=` para `aprobado_por`, y
  ese id apuntaba a un usuario que no existe en la BD del tenant nuevo de este test. Mismo fix ya
  conocido (`Auth::forgetGuards()`), primera vez que se ve filtrar entre test *methods* y no solo
  dentro de uno.
- Smoke test manual con `QUEUE_CONNECTION=sync` vía tinker (Redis/Docker no estaba levantado en el
  momento de la verificación manual) -- no es un cambio de código, solo el mismo override que ya
  usa `phpunit.xml` en tiempo de test, reusado acá para el chequeo manual.
- 2 tests nuevos en `EmpresaOnboardingTest.php`: uso con plan asignado calcula excedente y cargo
  estimado correctamente, uso sin plan asignado sigue contando guías pero no calcula excedente.
  Suite completa de este archivo: 11/11. Pint sin cambios de fondo (solo `fully_qualified_strict_types`/
  `ordered_imports` en el archivo de test).

## StageBACK — catálogos/plantillas realmente centralizados: push on-demand (21/11/2026)

Cierra el último punto del bloque "empresas afiliadas" (4.6). Hasta ahora `pais`/`ciudad`/
`tipo_documento`/`estado_tracking`/`motivo_no_entrega`/`tipo_carga`/`tipo_embalaje` eran copias
independientes sembradas directo en la migración de cada tenant -- si StageBACK quería agregar una
ciudad o corregir una descripción, no había forma de propagarlo a las empresas ya existentes sin
tocar cada BD a mano. `plantilla_notificacion` ni siquiera tenía semilla: cada tenant arrancaba
vacío. Decisión del usuario (vía pregunta): **push on-demand** -- el maestro vive en `central_db`,
StageBACK lo edita ahí, y una acción explícita lo empuja a todas las empresas. Se descartaron las
otras 2 opciones: "solo semilla para tenants nuevos" (no resuelve a los ya existentes) y "lectura
en vivo desde central" (acopla cada request de un tenant a `central_db` por un beneficio chico,
dado que estos datos casi no cambian).

- **Migración central nueva** (`2026_11_21_140000_create_catalogos_centrales_tables.php`, fuera de
  `database/migrations/tenant/`) -- crea las 8 tablas maestras en `central_db` con **los mismos
  nombres** que sus contrapartes de tenant (viven en bases distintas, no hay colisión real; permite
  reusar una sola clave de registro para central y tenant). Sembrada con los mismos valores que ya
  tenían las migraciones de tenant, para que el maestro arranque exactamente en sync con las
  empresas existentes. Corrida contra `central_db` y `central_db_testing` (la lección de la sección
  de "suspender/editar" de arriba: una migración central nueva hay que correrla contra las dos a
  mano). `estado_tracking_tenant` (override *por empresa*, fase 2) queda afuera a propósito -- es
  lo opuesto de "centralizado".
- **`CatalogoCentralRegistry`** (`app/Support/`) -- un registro estático (`tipo` → `pk`, `unique_by`,
  `columnas`) para los 8 catálogos/plantilla, evita escribir 8 Controllers/Actions casi idénticos.
  `pk` es la clave con la que el CRUD central direcciona una fila (`codigo` o `id`, según la tabla);
  `unique_by` es la clave **natural** con la que se empareja la misma fila entre central y cada
  tenant durante la sincronización -- nunca el `id` autoincremental: cada tenant puede asignarle un
  id físico distinto a la misma fila sin que importe (nada del dominio referencia el id de *otro*
  lado, solo el propio -- `guia.ciudad_origen_id` de cada tenant apunta a la fila local de esa
  misma empresa).
- **`SincronizarCatalogoCentralAction`** -- lee el maestro de `central_db` (conexión central
  explícita vía `config('tenancy.database.central_connection')`, para no depender de qué conexión
  esté activa en el momento en que se la invoque) y hace `upsert()` (nunca `DELETE`) en cada tenant
  (uno puntual o `Tenant::all()`). **Nunca borra del lado del tenant**: un código ya puede estar
  referenciado por FK en datos reales (`guia.ciudad_origen_id`, `pieza.tipo_carga`, etc.) -- una
  baja centralizada de verdad queda fuera de esta iteración, es una operación manual aparte.
- **`CatalogoCentralController`** -- CRUD genérico sobre el registro: `GET /catalogos` (tipos
  disponibles), `GET/POST /catalogos/{tipo}`, `PATCH /catalogos/{tipo}/{clave}`,
  `POST /catalogos/{tipo}/sincronizar`. Sin `DELETE` a propósito, simétrico con que la
  sincronización tampoco borra. Validación deliberadamente liviana (no hay panel admin todavía,
  API pura): `unique_by` es `required` + `Rule::unique` en el alta, el resto `nullable` -- una
  columna `NOT NULL` sin default que se omita la rechaza Postgres, no una regla de Laravel; una
  omisión así hoy da un 500 con traza en vez de un 422 prolijo, aceptado conscientemente por ahora.
- **`CrearEmpresaAction` ahora sincroniza los 8 catálogos sobre el tenant recién creado**, justo
  después de crear el admin y antes del `catch` de limpieza -- así la empresa nueva nace con el
  estado *vigente* del maestro central (no con lo que decía la migración el día que se escribió) y
  con `plantilla_notificacion` ya poblada, que su propia migración deja vacía.
- **Verificado de punta a punta con curl/tinker reales contra Postgres real**: edité el maestro
  (agregué una ciudad, cambié un nombre público de estado), sincronicé contra `empresa-demo`, y el
  tenant recibió exactamente ese cambio; probé alta+conflicto+edición+404 de `plantilla_notificacion`
  y `tipo_carga` por HTTP con un token real de `super_admin`; confirmé que una empresa nueva nace
  con la plantilla del maestro en vez de 0. Todo limpiado después (fila de prueba, tenant de
  humo, token temporal).
- Tests nuevos: `tests/Feature/CatalogoCentralTest.php` (8: lista tipos, sin token rechaza, alta de
  empresa nace sincronizada, sincronizar empuja un alta a **todas** las empresas existentes,
  sincronizar nunca borra una fila que el tenant ya tenía y el central no tiene, editar una fila,
  editar clave inexistente da 404, clave natural repetida se rechaza). Un intento de corrida tuvo 1
  falla por timeout transitorio de red contra el Postgres remoto (192.168.0.12) -- reproducido
  aparte y en una corrida completa limpia después, confirmando que no es un bug real. Suite completa
  del proyecto verificada sin regresiones tras esto.

## StageBACK — monitoreo general: errores y salud por empresa (22/11/2026)

Último punto de "monitoreo" (4.6: "uso, errores y salud de cada empresa") -- `uso` ya estaba hecho
(sección de arriba). Sin APM/error-tracking externo en el proyecto (sin Sentry/Bugsnag), la fuente
de verdad para "errores" es `failed_jobs`, que resultó estar en mejor forma de lo esperado para
esto.

- **Hallazgo real que simplifica todo**: la conexión `'failed'` de `config/queue.php` resuelve
  siempre a la conexión nombrada `'pgsql'` (nunca a `'tenant'` -- `env('DB_CONNECTION', 'sqlite')`
  en el config, y stancl/tenancy nunca reconfigura la conexión *nombrada* `'pgsql'`, solo crea una
  conexión *aparte* llamada `'tenant'` y cambia cuál es la default). Eso ya centraliza
  `failed_jobs` de todas las empresas en una sola tabla de `central_db`, sin que haga falta ningún
  cambio de infraestructura. Y mejor todavía: `QueueTenancyBootstrapper` (stancl/tenancy) ya inyecta
  `tenant_id` en el payload de cualquier job despachado con tenancy activa (`getPayload()` del
  bootstrapper) -- un fallo real ya viene identificado con la empresa, sin instrumentación nueva.
- **Bug real encontrado al intentar explotar esto por SQL**: filtrar con
  `payload::jsonb ->> 'tenant_id'` revienta contra datos reales --
  `SQLSTATE[22P05]: Untranslatable character ... \u0000 cannot be converted to text` -- porque
  cualquier listener/job que serializa un modelo Eloquent en su payload lleva los bytes NUL que PHP
  antepone a las propiedades privadas/protegidas al serializar (`\0ClassName\0propiedad`), y el
  parser `jsonb` de Postgres no los acepta (limitación conocida de Postgres, no de este proyecto).
  `json_decode()` de PHP no tiene ese problema -- la fix fue traer `payload`/`exception`/`failed_at`
  como texto plano y filtrar/decodificar en PHP, no en SQL.
- **`EvaluarSaludEmpresaAction`** -- `bd_alcanzable` (abre y cierra una conexión real a la BD del
  tenant, `false` si el tenant no existe o la BD no responde, nunca lanza), `jobs_fallidos_total`,
  `jobs_fallidos_24h` y `ultimo_error` (mensaje + fecha del fallo más reciente, o `null`).
- **`GET /empresas/{tenant}/salud`** (`EmpresaController::salud()`), mismo patrón que `/uso` --
  sin endpoint agregado para "todas las empresas a la vez": se mantiene simétrico con `/uso`, que
  tampoco lo tiene; un futuro dashboard de StageBACK puede recorrer `/empresas` y pedir `/salud`
  por fila, igual que haría con `/uso`.
- Verificado con tinker/curl reales: contra `empresa-demo` sin fallos (bd_alcanzable=true, todo en
  0); insertando una fila real en `failed_jobs` con `tenant_id` de una empresa y confirmando que
  solo esa empresa la ve (otra empresa cualquiera sigue en 0); contra un tenant inexistente
  (`bd_alcanzable=false`, sin excepción) -- este último caso no tiene test Pest porque la ruta usa
  binding de modelo (404 antes de llegar al controller si el tenant no existe en absoluto), la
  verificación quedó solo a nivel de Action vía tinker.
- 2 tests nuevos en `EmpresaOnboardingTest.php` (sin fallos devuelve ceros; cuenta solo los fallos
  de la empresa correcta y distingue últimas 24h de uno más viejo, insertando filas directo en
  `failed_jobs` en vez de forzar un job real a fallar). Suite completa del archivo: 13/13.

## StageBACK — Página web pública (F3): endurecer la API pública, sin construir la vista (22/11/2026)

Último punto de StageBACK (4.6). Pregunta al usuario sobre alcance: construir la vista en sí
implicaría tocar frontend por primera vez en todo el proyecto (decisión de stack pendiente para
StageADMIN/StageCLI/etc.), así que eligió explícitamente **"solo completar/endurecer la API
pública"** -- nada de vista HTML/Blade/SPA todavía. El motor (`PublicController::quote()`/
`tracking()`, T52) ya existía; se cerraron 3 huecos reales entre eso y lo que pide el charter
(4.7)/la spec de pantallas (TRK-01) para que una futura landing tenga todo lo que necesita.

- **Abreviar el nombre del destinatario** -- `abreviarNombre()` nuevo en `PublicController`: 1 sola
  palabra se devuelve igual, 2+ se devuelve `"{primera} {inicial de la segunda, mb_substr}."` (ej.
  "Ana Fernández López" → "Ana F."). Aplicado en `tracking()`, tanto para el hit por guía como por
  pieza.
- **Buscar por número de pieza, no solo de guía** (charter 4.7: "consulta por número de guía o
  pieza"). `tracking(string $numero)`: si es puramente numérico, intenta primero `Guia` (como
  antes) y ahora además agrega `'piezas' => [...]` con el código/estado de cada pieza (para la
  "tabla por pieza" que pide la spec cuando una guía con varias piezas tiene estados distintos). Si
  no hubo match de guía, intenta `Pieza::where('codigo', $numero)` (con `whereHas('guia', tipo
  COURRIER)` para que una pieza de un AWB no se filtre por este endpoint) -- en ese caso
  `estado`/`events` salen de la PIEZA, no de la guía (`numero`/`digito_verif`/ciudades/destinatario
  siguen saliendo de `$pieza->guia`), más `'pieza_codigo'` para que quede claro el nivel de la
  respuesta.
  - **Bug real de ruteo encontrado y corregido**: `Pieza.codigo` lleva un `/` literal (formato
    `"SIGLA-00000001-1/2"`) -- Laravel/Symfony no capturan un `/` dentro de un solo segmento
    `{numero}` por defecto (solo llega hasta el primer `/`, el resto 404). Hubo que agregar
    `->where('numero', '.+')` a la ruta para que el parámetro absorba el resto del path.
- **`GET /api/public/branding`** -- nuevo, expone `name`/`custom_domain`/`branding_config` del
  tenant actual (resuelto por dominio, sin login) para que una futura landing pinte logo/colores.
  Estas 3 columnas ya eran reales en `Tenant` (`getCustomColumns()`), nada que construir del lado
  de datos. Usa el helper `tenant($clave)` (no `tenant()->only()`, más seguro sobre un modelo con
  columnas "virtuales" vía stancl/virtualcolumn). Decisión documentada, no un gap nuevo: hereda el
  mismo comportamiento que ya tenían `quote()`/`tracking()` -- `RejectSuspendedTenant` corre para
  todo el grupo `api` (incluido `prefix('public')`), así que una empresa suspendida ya no puede
  cargar ni esto ni el cotizador/tracking hoy. Fijado con un test explícito para que cambiarlo a
  futuro sea un diff visible.
- **Bug real de test encontrado al verificar `branding`**: `jsonb` de Postgres no garantiza el
  orden de las claves al guardar/leer un objeto -- un primer intento con `assertSame()` sobre el
  array de `branding_config` falló por orden, no por contenido (`===` de PHP para arrays compara
  también el orden). Fix: `assertEquals()`, no `assertSame()`, para comparar arrays asociativos.
- Verificado con tinker real contra un tenant de humo con una guía de 2 piezas en estados distintos
  (RUT/ENT): llamando a los métodos del controller directamente (no por HTTP) porque Redis/Docker
  no estaba levantado y el request HTTP real pasa por `throttle` (que necesita `CACHE_STORE=redis`
  del `.env` real) -- mismo tipo de limitación ya documentada para el queue driver, pero esta vez
  del lado de cache/throttle en vez de colas. Los tests Pest sí cubren el camino HTTP completo
  (`CACHE_STORE=array` en `phpunit.xml`, sin depender de Redis).
- 7 tests nuevos en `tests/Feature/PublicEndpointsTest.php` (abrevia nombre de 2+ palabras / deja
  igual 1 palabra, tabla por pieza con estados distintos, lookup por código de pieza con su propio
  estado, 404 actualizado menciona "pieza", branding expone los 3 campos y nunca
  `sin_credentials`/`qr_gateway_config`, branding 403 si la empresa está suspendida) + 1 test
  existente ampliado (ahora también verifica `recipient_name` sin abreviar para un nombre de una
  palabra y el array `piezas`). Suite completa del archivo: 9/9.

## Frontend StageBACK + StageWeb — Paso 1: instalar Livewire (22/11/2026)

Primer frontend real del proyecto (todo lo anterior era API pura). Stack decidido con el usuario:
**Blade + Livewire + Tailwind** (el repo solo tenía el starter kit default de Laravel -- Tailwind
v4 + Vite, cero React/Vue/Inertia/Livewire -- confirmado en `package.json`/`vite.config.js`). Se
descartó una SPA (tooling nuevo que el proyecto no tiene) y JS vanilla a mano (mucho trabajo manual
por cada tabla/filtro interactivo).

- `composer require livewire/livewire` -- instaló **v4.4.9** (no v3 como se asumió al planear; la
  convención `--class` de `php artisan make:livewire` sigue dando el layout clásico
  `app/Livewire/X.php` + `resources/views/livewire/x.blade.php`, que es el que se usa en todo este
  plan -- v4 por default genera "single-file components" bajo `resources/views/components/⚡...`,
  no es lo que se quiere acá).
- **Bug de infraestructura real, el más delicado de instalar Livewire**: esta app sirve StageBACK
  (dominio central) y StageWeb (dominio de cada tenant) desde el mismo único endpoint
  `POST /livewire/update` que Livewire registra solo. Sin nada más, ese endpoint corre con el
  middleware group `web` a secas -- nunca pasa por `InitializeTenancyByDomain`. Una isla reactiva
  de StageWeb (cotizador/tracking) en `empresa-x.courier-saas.test` dispararía ese POST contra la
  conexión **central**, no contra `tenant_empresa-x`. Fix: `App\Http\Middleware\
  InitializeTenancyForLivewireUpdate` (deja pasar tal cual si el Host está en
  `config('tenancy.central_domains')`, si no delega en `InitializeTenancyByDomain` real +
  bloqueo de suspendida, nunca reimplementa esa lógica), registrado vía
  `Livewire::setUpdateRoute()` en `AppServiceProvider::boot()`.
- **Por qué `setUpdateRoute()` y no una ruta aparte**: Livewire arma la URL que el JS del navegador
  va a llamar en base a cuál ruta encuentra registrada con nombre `*livewire.update` -- si se llama
  a `setUpdateRoute()` desde el `boot()` de un provider de la *app* (no de un paquete), corre antes
  que el `boot()` del propio mecanismo `HandleRequests` de Livewire (los providers de la app
  bootean antes que los auto-descubiertos), así que Livewire nunca llega a registrar su ruta
  default -- confirmado con `php artisan route:list --path=update -v`: una sola ruta, con el
  middleware correcto en la cadena.
- **Verificación real de punta a punta** (no solo lectura de código): un componente Livewire de
  humo (`SmokeTenancyCheck`, borrado después) con un botón que vuelve a leer `tenant('name')`.
  Primer intento de probarlo con `curl` a mano replicando el protocolo de Livewire (snapshot +
  checksum + token CSRF) dio 419 -- **no era un bug real**: `VerifyCsrfToken::runningUnitTests()`
  de Laravel salta la verificación de CSRF dentro de tests, así que la forma correcta de probar
  esto es con un test Pest real golpeando la ruta real (`$this->postJson($updateUri, [...])`
  reusando el `wire:snapshot`/`data-update-uri` que trae la carga inicial de la página), no
  replicando el handshake HTTP a mano. Con eso: confirmado que un `wire:click` real en el dominio
  de un tenant de prueba actualiza el componente y `tenant('name')` adentro de `clickear()` devuelve
  el tenant correcto; confirmado por separado (llamando al middleware directo) que el dominio
  central no toca tenancy para nada y que una empresa suspendida sigue bloqueada (403) también en
  este endpoint. Todo el código de humo (componente, ruta, vista, test) se borró después de
  confirmar -- no queda en el repo.

## Frontend StageBACK + StageWeb — Paso 2: login + layout + rutas protegidas (22/11/2026)

- **Guard nuevo `super_admin_web`** en `config/auth.php` (driver `session`, provider `super_admins`
  -- ya existía). No toca `super_admin` (sanctum, sigue siendo el que usa `routes/api.php`). Nombre
  explícito (no `web`) para no chocar con un futuro guard de sesión del lado del tenant.
  `bootstrap/app.php`: `$middleware->redirectGuestsTo(fn () => route('stageback.login'))`.
- **`App\Livewire\StageBack\Auth\Login`** -- `Auth::guard('super_admin_web')->attempt(...)` directo
  contra `SuperAdmin`, sesión real de PHP (nunca token sanctum).
- **Bug real de Livewire encontrado de inmediato** (afecta a CUALQUIER componente full-page, no
  solo a este): un componente Livewire solo puede tener **un** elemento raíz HTML. Poner
  `<x-layouts.stageback>{{ contenido }}</x-layouts.stageback>` (con el `<!doctype html>` completo
  adentro) como la vista del propio componente revienta con
  `MultipleRootElementsDetectedException`. La forma correcta: el atributo
  `#[Layout('components.layouts.stageback')]` en la clase del componente, y la vista del componente
  reducida a un solo `<div>` -- Livewire envuelve ESE div con el layout por fuera, sin que el layout
  cuente como parte del árbol que Livewire rastrea. Aplica a los 6 componentes de este paso
  (`Login`, `Empresas/Index`, `Empresas/Show`, `Empresas/CrearWizard`, `Monitoreo/Index`,
  `Catalogos/Index`).
- **`routes/web.php`** -- envuelto en `Route::domain(parse_url(config('app.url'), PHP_URL_HOST))`
  (igual que `routes/api.php`), sin esto la ruta nueva "robaría" el request de cualquier subdominio
  de tenant antes de que `routes/tenant.php` lo vea. `/login` (`guest:super_admin_web`), `/logout`
  (POST, `auth:super_admin_web`), y bajo `auth:super_admin_web`: `/` redirige a `/empresas`,
  `/empresas`, `/empresas/nueva`, `/empresas/{tenant}`, `/monitoreo`, `/catalogos`.
- **`Empresas/Index` (BCK-01) ya con contenido real** (no placeholder): reusa la misma query que
  `EmpresaController::index()` (`Tenant::with('plan')`), filtro en vivo por nombre/estado
  (`wire:model.live`). v1 muestra solo lo que el backend ya tiene (nombre, sigla vía
  `Tenant::siglaOperativa()`, plan, estado, alta) -- sucursales/usuarios/guías del mes por fila
  quedan para una agregación cacheada futura, sin botón "entrar como soporte" (decisión del
  usuario, fase aparte). `Empresas/Show`, `Empresas/CrearWizard`, `Monitoreo/Index`,
  `Catalogos/Index` quedan como placeholders explícitos ("pendiente -- paso N del plan") hasta sus
  pasos correspondientes.
- **Regresión real encontrada al correr la suite completa**: `tests/Feature/ExampleTest.php` (el
  test default que trae cualquier `laravel new`) asumía que `GET /` devuelve 200 -- ahora
  redirige (302) a `/empresas`→`/login`. No era un bug, era una suposición que dejó de valer por el
  cambio legítimo de rutas; se borró el archivo (nunca probó nada específico de este proyecto).
- **Sin verificación visual con navegador real para este paso**: no hay ninguna herramienta de
  browser real conectada en esta sesión (Pencil no está conectado a la app de escritorio, sin
  Chrome-in-browser habilitado) -- la cobertura de este paso queda en los tests Pest
  (`assertSee`/flujo de login-logout completo), no en una inspección visual pixel a pixel. Pendiente
  cuando haya forma de verlo en un navegador real.
- Tests nuevos: `tests/Feature/StageBack/LoginTest.php` (3: ruta protegida sin sesión redirige,
  credenciales correctas/incorrectas, logout cierra sesión). Suite completa del proyecto: 163/163
  tras borrar `ExampleTest.php`.

## Frontend StageBACK — Paso 4: ficha de empresa completa (BCK-02) (22/11/2026)

- **Refactor chico primero** (lo pedía el plan antes del wizard de alta, pero `Show` también
  necesita las mismas reglas de "editar"): `ActualizarEmpresaAction::rules()` (método estático)
  reusado por `EmpresaController::update()` (API) y `Empresas\Show` (Livewire) -- antes estaban
  solo inline en el controller. No funcional, cubierto por `EmpresaOnboardingTest.php` tal cual
  (13/13 sin cambios).
- **`App\Livewire\StageBack\Empresas\Show`** -- editar (nombre/plan/dominio propio, mismas reglas
  que la API), suspender/reactivar (`SuspenderEmpresaAction`/`ReactivarEmpresaAction`, con
  `wire:confirm` antes de ejecutar), historial (`Activity::forSubject($tenant)`, mismo patrón ya
  probado en `EmpresaOnboardingTest.php`: leer `attribute_changes`, no `properties`).
- **Bug real de aislamiento entre test *runs*, no del componente**: `central_db_testing` es
  compartida (no se recrea por corrida) -- un test que reusa el mismo id de tenant entre corridas
  (`test-show-editar`) deja filas viejas en `activity_log` (`cleanupTenants()` borra el tenant y su
  BD física, pero no sus registros de auditoría central, que quedan huérfanos). Una corrida
  posterior con el MISMO id puede generar una fila nueva con el mismo `created_at` (al segundo) que
  una vieja, y `Activity::latest()->first()` (ordena solo por `created_at`) puede devolver la fila
  equivocada no-determinísticamente. Fix doble: (1) `Show::render()` ahora ordena
  `orderByDesc('created_at')->orderByDesc('id')` -- `id` nunca empata, mejora real aplicable
  también en producción, no solo en tests; (2) el test limpia sus propias filas de
  `activity_log` en `tearDown()`, mismo criterio que `cleanupTenants()` ya aplica a los tenants.
  Confirmado determinístico corriendo el archivo 2 veces seguidas.
- **Vuelta a aparecer en la suite completa** -- el fix de arriba solo tocó la query de
  `Show::render()`; la propia aserción del test (`Activity::forSubject($tenant)->latest()->first()`)
  seguía sin el desempate por `id`, y ese test crea 2 `activity_log` para el mismo tenant (el
  `$tenant->update(['name' => 'Nombre Original'])` del setup + el de `guardar()`) que empatan en
  `created_at` igual. Mismo fix aplicado a la query del test (`orderByDesc('id')`, no `latest()` a
  secas) -- confirmado corriendo el archivo 3 veces seguidas.
- Tests nuevos: `tests/Feature/StageBack/EmpresaShowTest.php` (4: editar deja auditoría real,
  suspender/reactivar cambian el estado, suspender dos veces no revienta y muestra el error, la
  ruta real `/empresas/{tenant}` muestra la ficha). Suite completa del proyecto verificada sin
  regresiones.

## Frontend StageBACK — Paso 5: wizard de alta de 4 pasos (BCK-02) (22/11/2026)

- **Refactor**: `CrearEmpresaAction::rules()`/`::messages()` (métodos estáticos) reusados por
  `EmpresaController::store()` (API) y `Empresas\CrearWizard` (Livewire) -- antes estaban inline en
  el controller. No funcional, cubierto por `EmpresaOnboardingTest.php` tal cual (13/13 sin
  cambios).
- **`App\Livewire\StageBack\Empresas\CrearWizard`** -- 4 pasos: Datos (nombre/slug/dominio propio),
  Plan (plan/estado inicial), Administrador (nombre/correo), Confirmación (resumen + alta real).
  **Decisión explícita, no fabricar algo sin backend**: la spec de pantallas (BCK-02) menciona un
  paso "Primera sucursal" que no existe -- `CrearEmpresaAction` no crea ninguna sucursal hoy. Se
  mantienen los 4 pasos pero sin ese contenido inventado; el cuarto paso (plan+estado) ocupa su
  lugar.
  - Validación por paso (`reglasDelPaso()`) reusa el mismo `CrearEmpresaAction::rules()`
    completo, solo recortado a los campos de cada paso -- nunca duplica las reglas.
  - La contraseña temporal del admin se muestra una sola vez al terminar (mismo criterio ya
    establecido en todo el proyecto para secretos de un solo uso), con link directo a la ficha de
    la empresa recién creada.
- Tests nuevos: `tests/Feature/StageBack/EmpresaCrearWizardTest.php` (4: recorre los 4 pasos y
  crea una empresa real con admin que puede loguearse -- mismas aserciones de fondo que
  `EmpresaOnboardingTest`, disparadas por el componente; slug repetido se rechaza sin crear nada;
  slug con formato inválido se rechaza; la ruta real `/empresas/nueva` está protegida y
  renderiza). Suite completa del proyecto verificada sin regresiones.

## Frontend StageBACK — Paso 6: catálogos centralizados (BCK-04) (23/11/2026)

- **Refactor**: `CatalogoCentralController::reglas()` (antes privado, inline) pasó a
  `CatalogoCentralRegistry::reglasPara()` (método estático), reusado por el controller de API y
  `Catalogos\Index` (Livewire). No funcional, cubierto por `CatalogoCentralTest.php` tal cual
  (8/8 sin cambios).
- **`App\Livewire\StageBack\Catalogos\Index`** -- pestañas para los 8 tipos de
  `CatalogoCentralRegistry::TIPOS`, tabla con edición inline, formulario para agregar fila, botón
  "sincronizar" (`SincronizarCatalogoCentralAction`, push a todas las empresas). Todas las columnas
  se editan como texto plano (el registro no sabe qué columna es booleana/numérica -- mismo
  criterio ya aceptado para la API misma, "validación deliberadamente liviera, no hay panel admin
  todavía" -- ahora que SÍ hay panel, se mantiene la misma simplicidad en vez de inventar
  inferencia de tipos).
- **2 bugs reales encontrados con el smoke test manual contra Postgres real** (ninguno aparece en
  un request HTTP normal, donde el middleware de Laravel ya los resuelve solo):
  1. Un campo booleano (`tipo_carga.restringida`) dejado vacío en el form llega como `''` literal
     -- Postgres lo rechaza (`invalid input syntax for type boolean: ""`). Un request HTTP normal
     se salva porque `ConvertEmptyStringsToNull` ya corre antes de llegar al controller; estos
     arrays de Livewire nunca pasan por ese middleware.
  2. Convertir el `''` a `null` explícito tampoco alcanza: la columna es `NOT NULL` con
     `default(false)`, y un `NULL` explícito en el `INSERT` **pisa el default** -- Postgres lo
     rechaza igual (`null value ... violates not-null constraint`). Hacía falta **quitar la clave
     por completo** del array (no mandar nada), igual que un campo realmente omitido en un
     request HTTP normal -- ahí sí entra el default de la columna. `limpiarVacios()` nuevo en el
     componente (`array_filter`, no `array_map` a `null`).
- Tests nuevos: `tests/Feature/StageBack/CatalogosIndexTest.php` (5: agregar fila con booleanos
  omitidos aplica los defaults de Postgres correctamente, código vacío/repetido se rechaza sin
  crear nada, editar una fila existente, sincronizar empuja a una empresa real, ruta protegida).
  Suite completa del proyecto verificada sin regresiones.

## Frontend StageBACK — Paso 7 (último de StageBACK): monitoreo (BCK-03) (23/11/2026)

- **`App\Livewire\StageBack\Monitoreo\Index`** -- tabla con una fila por empresa, llamando
  `CalcularUsoEmpresaAction`/`EvaluarSaludEmpresaAction` directo (igual que hacen
  `EmpresaController::uso()/salud()`), una vez por empresa en `render()`. v1 limitado a lo que el
  backend ya calcula (guías del mes, excedente/cargo estimado, BD alcanzable, fallos 24h/total,
  último error) -- la spec marca BCK-03 como F2 con mucho más (gráfico por hora, colas
  pendientes, semáforo), eso queda para una iteración futura.
- **Limitación real de rendimiento encontrada y documentada, no corregida en esta entrega**: cada
  fila hace 2 conexiones reales al Postgres remoto del tenant (una por cada Action) más una
  lectura completa de `failed_jobs` (central, sin filtro SQL -- ver el hallazgo de la sección de
  "monitoreo general" del 22/11, `json_decode` en PHP por los bytes NUL). Medido con 1 sola
  empresa real: ~1 segundo. Aceptable para la cantidad de empresas reales de hoy, pero esto
  **no escala** a decenas de empresas sin alguna forma de cache/batch -- queda anotado como deuda
  conocida, no una sorpresa para cuando haga falta optimizar.
- Tests nuevos: `tests/Feature/StageBack/MonitoreoIndexTest.php` (3: muestra uso y salud reales de
  una empresa con 2 guías creadas de verdad, un fallo real en `failed_jobs` aparece en la fila de
  la empresa correcta, ruta protegida). Suite completa del proyecto verificada sin regresiones.

**Con esto, StageBACK (4.6) queda completo en el alcance de esta sesión**: empresas (listar/alta/
ficha/suspender/reactivar), catálogos centralizados, monitoreo. Sigue StageWeb (el mini-sitio
público de cada empresa, F3) según el plan.

## Fix de diseño: paleta real del prototipo Figma, no los grises default de Tailwind (23/11/2026)

El usuario notó que StageBACK no usaba los mismos colores que el prototipo Figma Make -- correcto:
todo lo construido hasta este punto usaba la paleta GRIS default de Tailwind (`bg-gray-900`, etc.),
nunca se leyó la paleta real del diseño.

- **Encontrada en `src/index.css` del prototipo Figma Make** (accedido vía MCP de Figma,
  `fileKey IhLj0SrTJRQdWt8IpbnIZx`): `--primary: #0f4c81` (azul, usado por StageCLI/StageADMIN/
  StageWeb), `--accent: #f28c28`, semánticos (`--green: #1e8e3e`, `--red: #d93025`,
  `--amber: #f2a900`, `--purple: #7357d8`, `--blue: #1a73e8`), neutros (`--ink: #1f2933`,
  `--muted: #647482`, `--line: #dce3e8`, `--bg: #f4f7f9`). Fuente real: Inter (no Instrument Sans,
  que es el default del starter kit de Laravel -- se deja así por ahora, cambiar de fuente es una
  decisión aparte, más visible que un ajuste de color).
- **Hallazgo real importante, más allá del color**: StageBACK en el prototipo usa
  `.internal-shell.backoffice { --module: #202d3a; }` -- un **sidebar izquierdo oscuro** (246px,
  colapsable a 76px) con navy `#202d3a`, no una barra superior. Lo ya construido es una barra
  superior (`<header>`), estructura distinta a la del diseño real. Se corrigió el COLOR del header
  existente (`bg-backoffice` = `#202d3a`, en vez de rehacer la estructura a sidebar) -- rehacer la
  estructura completa a sidebar es un cambio de layout más grande, no pedido explícitamente, queda
  anotado para decidir aparte si se quiere ese nivel de fidelidad visual.
- **`resources/css/app.css`** -- tokens nuevos en `@theme` (Tailwind v4): `--color-primary(-dark,
  -50)`, `--color-accent`, `--color-backoffice(-active)`, `--color-brand-{green,red,amber,purple,
  blue}` (prefijo `brand-` para no pisar la escala completa de Tailwind -- `green-100`, `green-800`,
  etc. siguen existiendo tal cual), `--color-ink`, `--color-muted`, `--color-line`, `--color-app-bg`.
- Reemplazo mecánico (`sed`, confirmado archivo por archivo) de `bg-gray-900`/`hover:bg-gray-800`
  (botones primarios) → `bg-primary`/`hover:bg-primary-dark`, y `focus:border-gray-500
  focus:ring-gray-500` → `focus:border-primary focus:ring-primary`, en las 5 vistas de StageBACK.
  Header/nav del layout (`components/layouts/stageback.blade.php`) a `bg-backoffice`, con estado
  activo real por ruta (`request()->routeIs(...)`) en vez de solo estático.
- `npm run build` corrido para que Tailwind genere las clases nuevas de verdad (confirmado en el
  CSS compilado: `.bg-backoffice{background-color:var(--color-backoffice)}`, etc.) -- sin esto el
  cambio de `@theme` no tiene efecto, Tailwind v4 compila on-demand.
- Sin verificación visual real (mismo motivo ya documentado: ninguna herramienta de browser
  conectada en esta sesión) -- verificado que las clases correctas aparecen en el HTML real
  servido (`curl` contra `/login`) y que la suite completa de StageBACK sigue en verde (19/19)
  tras el cambio.

## Fix de diseño, parte 2: sidebar real (no solo color) + Inter + íconos (23/11/2026)

El usuario pidió explícitamente que fuera "más fiel al diseño" -- no solo el color, la estructura
completa. Se rehizo el layout de StageBACK como sidebar+topbar oscuro, igual que
`.internal-shell.backoffice` del prototipo Figma Make (visto en detalle vía MCP de Figma: el
componente `InternalApp`, sección `internalMenus.backoffice`/`internalCopy.backoffice`).

- **`components/layouts/stageback.blade.php` reescrito por completo** -- sidebar fijo de 246px
  (`bg-backoffice`, marca "StageBackOffice" + kicker "PLATAFORMA STAGE", nav con íconos Material
  Symbols Rounded: `domain`/`monitor_heart`/`category`, estado activo real por ruta) + topbar
  sticky de 64px (mismo `bg-backoffice`, sin la barra de búsqueda/selector de sucursal del
  prototipo porque no aplican a StageBACK -- `module !== "backoffice"` en el propio código fuente
  del prototipo ya las oculta para este módulo -- con el nombre/iniciales del `super_admin` real
  logueado, no un nombre de ejemplo hardcodeado) + logout.
  - **Decisión explícita, no copiada 1:1**: "Ficha de empresa" aparece como item de nav en el
    prototipo (es una de las "páginas" de su estado interno de React); en esta app NO es un item
    de nav persistente -- se llega desde una fila de la tabla de Empresas, consistente con cómo
    ya funciona el ruteo real (`/empresas/{tenant}`), no con el modelo de "página activa" de una
    SPA de una sola vista.
- **Fuente real: Inter**, no Instrument Sans (default del starter kit de Laravel) --
  `vite.config.js` (`bunny('Inter', ...)`, mismo mecanismo self-hosted que ya usaba Instrument
  Sans, solo cambia el nombre).
- **Íconos reales: Material Symbols Rounded** (Google Fonts, variable, ejes FILL/GRAD/opsz) --
  sin paquete self-hosted equivalente para una fuente de íconos variable, se carga por `@import
  url(...)` en `resources/css/app.css`. **Bug real de orden de `@import` encontrado al compilar**:
  Tailwind v4 expande `@import 'tailwindcss'` a bloques `@layer` internamente: un `@import`
  posterior a un `@layer` no es válido en CSS (warning real de Lightning CSS al correr
  `npm run build`) -- hubo que poner el `@import` de Google Fonts ANTES de `@import 'tailwindcss'`,
  no después, aunque intuitivamente "lo nuevo va al final" sea lo esperable.
- Verificado con `npm run build` (sin warnings tras el fix de orden) + `curl` contra el HTML real
  servido + suite completa de StageBACK (19/19) sin regresiones.
