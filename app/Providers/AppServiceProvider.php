<?php

namespace App\Providers;

use App\Http\Middleware\InitializeTenancyForLivewireUpdate;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Facturacion\Erpbo\FacturadorNoConfigurado;
use App\Support\Facturacion\FacturadorElectronico;
use App\Support\Facturacion\FacturadorErpbo;
use App\Support\Facturacion\FacturadorSimulado;
use App\Support\Log\LectorManifiesto;
use App\Support\Log\LectorManifiestoClaude;
use App\Support\Log\LectorManifiestoNoConfigurado;
use App\Support\Pagos\ConfigPasarelaQr;
use App\Support\Pagos\PasarelaQr;
use App\Support\Pagos\PasarelaQrNoConfigurada;
use App\Support\Pagos\PasarelaQrSimulada;
use App\Support\Pagos\PasarelaQrSip;
use App\Support\Pagos\Sip\SipCliente;
use App\Support\Rutas\OptimizadorHeuristico;
use App\Support\Rutas\OptimizadorRutas;
use App\Support\Sms\LogSmsSender;
use App\Support\Sms\SmsSender;
use App\Support\WhatsApp\LogWhatsAppSender;
use App\Support\WhatsApp\MetaWhatsAppSender;
use App\Support\WhatsApp\WhatsAppSender;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // StageLOG · LOG-04: optimizador de rutas propio (cambiable por VROOM/OSRM o Google).
        $this->app->bind(OptimizadorRutas::class, OptimizadorHeuristico::class);

        // Cobros por QR: `sip` (SIP de MC4) con las credenciales de la empresa; sin ellas no se emite
        // ningún QR. `simulado` en desarrollo y pruebas.
        $this->app->bind(PasarelaQr::class, function () {
            if (config('services.qr.driver') !== 'sip') {
                return new PasarelaQrSimulada;
            }
            $c = ConfigPasarelaQr::de(tenant());
            if (($c['proveedor'] ?? null) !== 'SIP') {
                return new PasarelaQrNoConfigurada;
            }

            return new PasarelaQrSip(
                new SipCliente(Arr::only($c, ['username', 'password', 'apikey', 'apikey_servicio']), (string) tenant()->getTenantKey()),
                route('tenant.webhooks.qr.sip', ['token' => $c['callback_token']]),
            );
        });

        // Autogestión del destinatario (fase 8) -- 'log' por defecto hasta
        // que haya credenciales reales de Meta (WHATSAPP_DRIVER=meta).
        $this->app->bind(WhatsAppSender::class, function () {
            if (config('services.whatsapp.driver') !== 'meta') {
                return new LogWhatsAppSender;
            }

            return new MetaWhatsAppSender(
                token: (string) config('services.whatsapp.meta.token'),
                phoneNumberId: (string) config('services.whatsapp.meta.phone_number_id'),
                apiVersion: (string) config('services.whatsapp.meta.api_version'),
                baseUrl: (string) config('services.whatsapp.meta.base_url'),
            );
        });

        // LOG-20 -- lectura del manifiesto por foto (Claude); sin clave, responde que no está configurada.
        $this->app->bind(LectorManifiesto::class, fn () => config('services.lectura_manifiestos.driver') === 'claude' && config('services.lectura_manifiestos.api_key')
            ? new LectorManifiestoClaude : new LectorManifiestoNoConfigurado);

        // MSG-13 -- SMS (driver 'log' hasta contratar un proveedor).
        $this->app->bind(SmsSender::class, fn () => new LogSmsSender);

        // StageADMIN · ADM-13 -- facturación electrónica: `erpbo` con las credenciales de la empresa
        // (sin ellas no se factura); `simulado` en desarrollo y pruebas.
        $this->app->bind(FacturadorElectronico::class, function () {
            if (config('services.facturacion.driver') !== 'erpbo') {
                return new FacturadorSimulado;
            }
            $cliente = ErpboCliente::deEmpresa();

            return $cliente ? new FacturadorErpbo($cliente) : new FacturadorNoConfigurado;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureApiDocs();
        $this->configureLivewireUpdateRoute();
        $this->configureViteAssetPaths();
    }

    /**
     * Con `asset_helper_tenancy` activo, dentro de un tenant `asset()` apunta a
     * `/tenancy/assets/...` (archivos del storage de ESE tenant) -- y `@vite` usa
     * `asset()`, así que el CSS/JS compilado de StageWeb daba 404. El build de
     * Vite vive en `public/` y es el mismo para todos: va por `global_asset()`.
     */
    private function configureViteAssetPaths(): void
    {
        Vite::createAssetPathsUsing(fn (string $path, ?bool $secure = null) => global_asset($path));
    }

    /**
     * Esta app sirve StageBACK (dominio central) y StageWeb (dominio de
     * cada tenant) desde el mismo endpoint `/livewire/update` -- hay que
     * resolver el tenant según el Host antes de procesar la actualización
     * del componente, ver `InitializeTenancyForLivewireUpdate`. Llamar a
     * esto en `boot()` de un provider de la app (no de un paquete) hace que
     * corra antes que el `boot()` del propio `HandleRequests` de Livewire
     * (los providers de la app bootean antes que los auto-descubiertos), así
     * que Livewire nunca llega a registrar su ruta default sin esto.
     */
    private function configureLivewireUpdateRoute(): void
    {
        Livewire::setUpdateRoute(fn ($handle, $path) => RouteFacade::post($path, $handle)
            ->middleware(['web', InitializeTenancyForLivewireUpdate::class]));
    }

    /**
     * T08: 2 contratos OpenAPI separados -- central (Admin SaaS, super_admins) y
     * tenant (la API de cada empresa courier). Comparten el mismo path literal
     * (/api/login, etc, distinguidos solo por dominio), asi que el filtro por
     * path que usa Scramble por default no alcanza -- se filtra por el nombre de
     * ruta (central.* / tenant.*, ver routes/api.php y routes/tenant.php).
     */
    private function configureApiDocs(): void
    {
        // Todas las APIs usan token Bearer (Sanctum); los endpoints sin login lo declaran con `@unauthenticated`.
        // Idempotente: las APIs registradas heredan los transformadores de la configuración por defecto.
        $bearer = function (OpenApi $document) {
            if (empty($document->security)) {
                $document->secure(SecurityScheme::http('bearer')->as('bearer')->setDescription('Token de POST /api/login (Sanctum).'));
            }
        };
        // Rutas que no pasan por auth:sanctum (login, cotizador/tracking públicos, destinatario, webhooks): sin seguridad.
        $sinLogin = function (Operation $operation, RouteInfo $routeInfo) {
            if (! collect($routeInfo->route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth:sanctum'))) {
                $operation->security = [];
            }
        };

        Scramble::configure()
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), 'tenant.'))
            ->withOperationTransformers($sinLogin)
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'Courier API (tenant)';
                $bearer($document);

                return $document;
            });

        Scramble::registerApi('admin-saas')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), 'central.'))
            ->withOperationTransformers($sinLogin)
            ->expose('docs/admin-saas', 'docs/admin-saas.json')
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'Admin SaaS API';
                $bearer($document);

                return $document;
            });

        // StageADMIN: el panel de la empresa como API (apps React/Android) -- solo lo que usa esa app.
        Scramble::registerApi('stageadmin')
            ->routes(fn (Route $route) => in_array($route->getName(), ['tenant.login', 'tenant.logout', 'tenant.me', 'tenant.password'], true)
                || Str::startsWith((string) $route->getName(), ['tenant.admin.', 'tenant.mostrador.', 'tenant.caja.', 'tenant.facturas.', 'tenant.liquidaciones-cod.', 'tenant.cuentas-corrientes.', 'tenant.excepciones.', 'tenant.dispositivos.']))
            ->expose('docs/stageadmin', 'docs/stageadmin.json')
            ->withOperationTransformers($sinLogin)
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'StageADMIN API';
                $document->info->description = "Panel de la empresa courier (ADM-02 a ADM-21) para las apps React/Android.\n\n"
                    ."- Base URL: `https://{empresa}.courier-saas.test/api` (cada empresa en su subdominio).\n"
                    ."- Autenticación: `POST /login` → token; mandarlo como `Authorization: Bearer {token}`.\n"
                    ."- Si `/login` o `/me` devuelven `debe_cambiar_password: true`, llevar al usuario a `POST /password`: hasta cambiarla, el resto de la API responde 403 con `codigo: DEBE_CAMBIAR_PASSWORD`.\n"
                    ."- Permisos: cada ruta exige un permiso de la matriz de roles (`GET /admin/permisos`, `GET /admin/roles`). `/login` y `/me` devuelven los `permisos` del usuario: mostrar u ocultar menús con eso. Sin el permiso, 403 con `codigo: SIN_PERMISO` y el `permiso` que falta.\n"
                    ."- Roles por sucursal: un rol adicional puede valer solo en algunas sucursales. `/me` devuelve en `permisos_por_sucursal` esos permisos con los ids de sus sucursales (los que no figuran valen en todas). Con un permiso limitado:\n"
                    ."  - listados (facturas, cuentas corrientes, liquidaciones COD, clientes, caja, excepciones…): solo traen lo de sus sucursales; `sucursal_id` filtra dentro de ellas.\n"
                    ."  - tablero y reportes (vista previa, exportar, programados): si tiene una sola sucursal se usa esa; si tiene varias, `sucursal_id` es obligatorio (422 si falta).\n"
                    ."  - pedir o tocar algo de otra sucursal, o un registro \"de toda la empresa\" (sin sucursal), responde 403 `SIN_PERMISO` con el `permiso` y el `sucursal_id` en cuestión.\n"
                    ."- App del mensajero: login con `dispositivo`, `POST /dispositivos` en el primer ingreso y header `X-Dispositivo` en cada request. Si el celular no está aprobado: 403 con `codigo` DISPOSITIVO_PENDIENTE, DISPOSITIVO_REVOCADO, DISPOSITIVO_AJENO, DISPOSITIVO_NO_REGISTRADO o DISPOSITIVO_REQUERIDO.\n"
                    .'- Errores de validación: 422 con `errors` por campo, en español.';
                $bearer($document);

                return $document;
            });

        // StageAIR: carga aérea doméstica -- sus rutas (`/air/*`).
        Scramble::registerApi('stageair')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), ['tenant.air.'])
                || in_array($route->getName(), ['tenant.login', 'tenant.logout', 'tenant.me', 'tenant.shipments.label'], true))
            ->expose('docs/stageair', 'docs/stageair.json')
            ->withOperationTransformers($sinLogin)
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'StageAIR API';
                $document->info->description = "Carga aérea doméstica (AIR-01 a AIR-07): aceptación y AWB, inspección de seguridad, vuelos y planificación, ULD, manifiesto y cierre, llegada y entrega en aeropuerto.\n\n"
                    ."- Base URL: `https://{empresa}.courier-saas.test/api`. Login del personal: `POST /login` → token Bearer.\n"
                    ."- La AWB se muestra prefijo-número (930-12345675); el prefijo es el parámetro `aereo.awb_prefijo` de la empresa.\n"
                    ."- Sin inspección de seguridad aprobada (o expedidor conocido vigente), una AWB no se confirma en un vuelo.\n"
                    .'- Errores de validación: 422 con `errors` por campo, en español.';
                $bearer($document);

                return $document;
            });

        // StageWEB: la API pública del sitio de cada empresa (sin login).
        Scramble::registerApi('stageweb')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), ['tenant.web.']))
            ->expose('docs/stageweb', 'docs/stageweb.json')
            ->withDocumentTransformers(function (OpenApi $document) {
                $document->info->title = 'StageWEB API';
                $document->info->description = "El sitio público de cada empresa (WEB-01 a WEB-10, TRK-01): inicio con la marca publicada, rastreo (también entre empresas), cotizador, servicios, sucursales, páginas, preguntas, contacto, cuenta corporativa, consulta de factura y casillero.\n\n"
                    ."- Base URL: `https://{empresa}.courier-saas.test/api` (o el dominio propio verificado). Sin login.\n"
                    ."- Límite: 60 pedidos por minuto; los formularios, 10. El campo `sitio_web` de los formularios es una trampa contra robots: tiene que llegar vacío.\n"
                    .'- Nunca expone teléfonos, CI ni direcciones de los envíos; el receptor va abreviado ("Ana F.").';

                return $document;
            });

        // StageBOX: casillero internacional (Miami → Bolivia) -- el operador del casillero.
        Scramble::registerApi('stagebox')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), ['tenant.box.'])
                || in_array($route->getName(), ['tenant.login', 'tenant.logout', 'tenant.me', 'tenant.shipments.label'], true))
            ->expose('docs/stagebox', 'docs/stagebox.json')
            ->withOperationTransformers($sinLogin)
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'StageBOX API';
                $document->info->description = "Casillero internacional Miami → Bolivia: casilleros de los clientes (BOX1234), tarifas en USD y tipo de cambio, recepción en Miami, embarques, llegada, cobro y entrega, envíos al interior.\n\n"
                    ."- Base URL: `https://{empresa}.courier-saas.test/api`. Login del personal: `POST /login` → token Bearer.\n"
                    ."- Tarifa en USD por kg cobrable (real o mayor entre real y volumétrico, con redondeo y mínimo); el cobro y la factura son en Bs con el tipo de cambio vigente.\n"
                    ."- El cliente abre su casillero y carga sus prealertas desde StageCLI (`/cli/casillero`).\n"
                    .'- Errores de validación: 422 con `errors` por campo, en español.';
                $bearer($document);

                return $document;
            });

        // StageMESSENGER: la app Android del mensajero -- sus rutas (`/mensajero/*`), jornada, arqueo,
        // registro del celular, numeración sin conexión y alta de guías en el recojo.
        Scramble::registerApi('stagemessenger')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), ['tenant.mensajero.', 'tenant.jornada.', 'tenant.dispositivos.'])
                || in_array($route->getName(), ['tenant.login', 'tenant.logout', 'tenant.me', 'tenant.password', 'tenant.public.apps.version', 'tenant.shipments.store', 'tenant.shipments.label'], true))
            ->expose('docs/stagemessenger', 'docs/stagemessenger.json')
            ->withOperationTransformers($sinLogin)
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'StageMESSENGER API';
                $document->info->description = 'App Android del mensajero (MSG-01 a MSG-18): jornada, tablero y rutero, bolsa de recojos, carga del vehículo, entrega con prueba y cobro, recojos y cierre.

'
                    .'- Base URL: `https://{empresa}.courier-saas.test/api`. Login: `POST /login` con `dispositivo` → token Bearer; header `X-Dispositivo` en cada request (403 `DISPOSITIVO_*` si el celular no está aprobado).
'
                    .'- Versión de la app (NexsolCargo Messenger): headers `X-App: nc-messenger` y `X-App-Version: 1.2.3` en cada request. Si falta una versión mayor o menor → 426 `APP_DESACTUALIZADA` con `apk_url` (también en `/login`); si solo falta un parche, la respuesta trae `X-App-Actualizacion: OPCIONAL`. Versión vigente: `GET /public/apps/nc-messenger/version`.
'
                    .'- Sin conexión: cada acción acepta `Idempotency-Key` (la app reintenta su cola en orden; repetir con la misma clave devuelve la respuesta original con `Idempotency-Replayed: true`) y la hora real del celular en `ocurrido_en` (ISO 8601).
'
                    .'- Horas en hora de La Paz. Errores de validación: 422 con `errors` por campo, en español.';
                $bearer($document);

                return $document;
            });

        // StageLOG: la consola de operación (supervisor y almacén) -- sus rutas y las que reusa de StageADMIN
        // (excepciones, zonas de reparto, reclamos, horarios especiales).
        Scramble::registerApi('stagelog')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), [
                'tenant.log.', 'tenant.excepciones.', 'tenant.admin.zonas.', 'tenant.shipments.label', 'tenant.admin.reclamos.', 'tenant.admin.clientes.horarios-especiales.',
            ]) || in_array($route->getName(), ['tenant.login', 'tenant.logout', 'tenant.me'], true))
            ->expose('docs/stagelog', 'docs/stagelog.json')
            ->withOperationTransformers($sinLogin)
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'StageLOG API';
                $document->info->description = "Consola de operación logística del courier (LOG-01 a LOG-16) para la app React: torre de control, recojos, rutas de entrega, almacén, despachos y recepción, red de hubs y búsqueda de guías.\n\n"
                    ."- Base URL: `https://{empresa}.courier-saas.test/api`. Login del personal: `POST /login` → token Bearer.\n"
                    ."- Selector de sucursal: `sucursal_id` en cada pantalla. Con un rol limitado a algunas sucursales (ver `/me` → `permisos_por_sucursal`) es obligatorio si tiene varias; pedir otra responde 403 `SIN_PERMISO`.\n"
                    ."- Permisos por pantalla (matriz de roles de StageADMIN): sin el permiso, 403 `SIN_PERMISO` con el `permiso` que falta.\n"
                    ."- Reusa de StageADMIN: Excepciones (LOG-02, `/excepciones`), Zonas de reparto (LOG-05, `/admin/zonas`), reclamos y horarios especiales.\n"
                    .'- Errores de validación: 422 con `errors` por campo, en español.';
                $bearer($document);

                return $document;
            });

        // StageCLI: el portal del cliente del courier (PWA React) -- solo sus rutas (`/cli/*`).
        Scramble::registerApi('stagecli')
            ->routes(fn (Route $route) => Str::startsWith((string) $route->getName(), 'tenant.cli.'))
            ->expose('docs/stagecli', 'docs/stagecli.json')
            ->withOperationTransformers($sinLogin)
            ->withDocumentTransformers(function (OpenApi $document) use ($bearer) {
                $document->info->title = 'StageCLI API';
                $document->info->description = "Portal del cliente del courier (CLI-01 a CLI-18): persona natural o empresa (NIT) que cotiza, registra sus envíos, sigue su recorrido y paga.\n\n"
                    ."- Base URL: `https://{empresa}.courier-saas.test/api` (cada courier en su subdominio).\n"
                    ."- Ingreso sin contraseña, con código por WhatsApp: `POST /cli/acceso/codigo` (persona: carnet + celular; corporativo: NIT + usuario o correo + celular) → `solicitud`; `POST /cli/acceso` con la `solicitud` y el código → token. Mandarlo como `Authorization: Bearer {token}`.\n"
                    ."- Registro: `POST /cli/registro` → código al celular → `POST /cli/registro/verificar` crea la cuenta y devuelve el token.\n"
                    ."- Códigos: valen 5 minutos, se reenvían a los 45 s (429 `REENVIO_PRONTO`), 3 intentos fallidos bloquean el celular 15 minutos (429 `OTP_BLOQUEADO`).\n"
                    ."- Cuenta no activa (`cliente.estado` PENDIENTE, RECHAZADO o BLOQUEADO; `acceso: LIMITADO`): solo `/cli/me`, cotizar y salir; el resto responde 403 `CLIENTE_NO_ACTIVO`.\n"
                    ."- Todo es del cliente de la sesión: nunca se manda un `cliente_id`.\n"
                    .'- Errores de validación: 422 con `errors` por campo, en español.';
                $bearer($document);

                return $document;
            });
    }
}
