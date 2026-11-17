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

## Explícitamente NO hecho todavía (fuera de alcance de "scaffold")

- Ningún tenant real creado (comando de alta de cliente, `tenant_<id>` por empresa — ver guía de
  instalación sección 5).
- Ningún módulo de negocio (shipments, settlements, notificaciones, auditoría, etc. — fases 1-7
  del charter).
- Redis / Laravel Reverb (no instalados todavía, el charter los pide para notificaciones en
  tiempo real).
- `.env` sigue con credenciales de desarrollo compartidas con el LMS (`postgres`/`postgres`) — no
  apto para nada más allá de esta máquina de desarrollo.
- Sin git remoto — solo `git init` local.

## Pendiente de decisión (recordar para la próxima sesión)

La revisión técnica del charter recomendaba **single-tenant o multi-tenant trivial** en Fase 1-2
(sin provisioning automático ni Admin SaaS hasta tener un 3er cliente confirmado). La guía de
instalación, el whiteboard y el sheet ya construidos (ver Claude Docs) asumen multi-tenant
automático completo desde el día uno. Este scaffold siguió esa decisión ya tomada (se creó
`central_db` con ese nombre, patrón `stancl/tenancy`) — no se volvió a cuestionar acá, pero queda
anotado por si en algún momento se quiere revisar.
