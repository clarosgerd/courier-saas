<?php

declare(strict_types=1);

use App\Http\Controllers\Air\AceptacionController as AirAceptacion;
use App\Http\Controllers\Air\CierreVueloController as AirCierre;
use App\Http\Controllers\Air\EntregaController as AirEntrega;
use App\Http\Controllers\Air\InspeccionController as AirInspeccion;
use App\Http\Controllers\Air\InterlineaController as AirInterlinea;
use App\Http\Controllers\Air\LlegadaController as AirLlegada;
use App\Http\Controllers\Air\PlanificacionController as AirPlanificacion;
use App\Http\Controllers\Air\UldController as AirUld;
use App\Http\Controllers\Air\VueloController as AirVuelo;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\JornadaController;
use App\Http\Controllers\ArqueoController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Box\CasilleroController as BoxCasillero;
use App\Http\Controllers\Box\EmbarqueController as BoxEmbarque;
use App\Http\Controllers\Box\InteriorController as BoxInterior;
use App\Http\Controllers\Box\LlegadaController as BoxLlegada;
use App\Http\Controllers\Box\RecepcionController as BoxRecepcion;
use App\Http\Controllers\Box\SinIdentificarController as BoxSinIdentificar;
use App\Http\Controllers\Box\TableroController as BoxTablero;
use App\Http\Controllers\Box\TarifaController as BoxTarifa;
use App\Http\Controllers\DestinatarioController;
use App\Http\Controllers\Documentos\FacturaDocumentoController;
use App\Http\Controllers\Empresa\AppReactController;
use App\Http\Controllers\GuiaController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\Mensajero\AppMensajeroController;
use App\Http\Controllers\Mensajero\AvisosController as MsgAvisos;
use App\Http\Controllers\Mensajero\BolsaController as MsgBolsa;
use App\Http\Controllers\Mensajero\CargaController as MsgCarga;
use App\Http\Controllers\Mensajero\CierreController as MsgCierre;
use App\Http\Controllers\Mensajero\EntregaController as MsgEntrega;
use App\Http\Controllers\Mensajero\GuiaAsistidaController as MsgAsistida;
use App\Http\Controllers\Mensajero\MostradorMovilController as MsgMostrador;
use App\Http\Controllers\Mensajero\ObservacionController as MsgObservacion;
use App\Http\Controllers\Mensajero\RecojoController as MsgRecojo;
use App\Http\Controllers\Mensajero\SinImpresoraController as MsgSinImpresora;
use App\Http\Controllers\Mensajero\TareasController as MsgTareas;
use App\Http\Controllers\MerchantController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\SettlementController;
use App\Http\Controllers\SipQrWebhookController;
use App\Http\Controllers\StageAdmin\ActivoController as StageAdminActivo;
use App\Http\Controllers\StageAdmin\AlmacenController as StageAdminAlmacen;
use App\Http\Controllers\StageAdmin\CafcController as StageAdminCafc;
use App\Http\Controllers\StageAdmin\CajaController as StageAdminCaja;
use App\Http\Controllers\StageAdmin\CategoriaContenidoController as StageAdminCategoria;
use App\Http\Controllers\StageAdmin\ClienteController as StageAdminCliente;
use App\Http\Controllers\StageAdmin\ClienteDependientesController as StageAdminClienteDependientes;
use App\Http\Controllers\StageAdmin\ComunicadoController as StageAdminComunicado;
use App\Http\Controllers\StageAdmin\CuentaCorrienteController as StageAdminCuentaCorriente;
use App\Http\Controllers\StageAdmin\CuponController as StageAdminCupon;
use App\Http\Controllers\StageAdmin\DispositivoController as StageAdminDispositivo;
use App\Http\Controllers\StageAdmin\EmpresaController as StageAdminEmpresa;
use App\Http\Controllers\StageAdmin\ExcepcionController as StageAdminExcepcion;
use App\Http\Controllers\StageAdmin\FacturacionErpboController as StageAdminFacturacionErpbo;
use App\Http\Controllers\StageAdmin\FacturacionSinController as StageAdminFacturacionSin;
use App\Http\Controllers\StageAdmin\FacturaController as StageAdminFactura;
use App\Http\Controllers\StageAdmin\FeriadoController as StageAdminFeriado;
use App\Http\Controllers\StageAdmin\FlotaController as StageAdminFlota;
use App\Http\Controllers\StageAdmin\HorarioEspecialController as StageAdminHorarioEspecial;
use App\Http\Controllers\StageAdmin\LiquidacionCodController as StageAdminLiquidacionCod;
use App\Http\Controllers\StageAdmin\MarcaController as StageAdminMarca;
use App\Http\Controllers\StageAdmin\MensajeController as StageAdminMensaje;
use App\Http\Controllers\StageAdmin\MostradorController as StageAdminMostrador;
use App\Http\Controllers\StageAdmin\NumeracionController as StageAdminNumeracion;
use App\Http\Controllers\StageAdmin\PasarelaQrController as StageAdminPasarelaQr;
use App\Http\Controllers\StageAdmin\PersonalController as StageAdminPersonal;
use App\Http\Controllers\StageAdmin\PlantillaController as StageAdminPlantilla;
use App\Http\Controllers\StageAdmin\PuestaEnMarchaController as StageAdminPuestaEnMarcha;
use App\Http\Controllers\StageAdmin\RecargoController as StageAdminRecargo;
use App\Http\Controllers\StageAdmin\ReclamoController as StageAdminReclamo;
use App\Http\Controllers\StageAdmin\ReglaExcepcionController as StageAdminReglaExcepcion;
use App\Http\Controllers\StageAdmin\ReporteController as StageAdminReporte;
use App\Http\Controllers\StageAdmin\RolController as StageAdminRol;
use App\Http\Controllers\StageAdmin\ServicioController as StageAdminServicio;
use App\Http\Controllers\StageAdmin\SitioWebController as StageAdminSitio;
use App\Http\Controllers\StageAdmin\SolicitudServicioController as StageAdminSolicitudServicio;
use App\Http\Controllers\StageAdmin\StickerController as StageAdminSticker;
use App\Http\Controllers\StageAdmin\SucursalController as StageAdminSucursal;
use App\Http\Controllers\StageAdmin\TableroController as StageAdminTablero;
use App\Http\Controllers\StageAdmin\TalonarioController as StageAdminTalonario;
use App\Http\Controllers\StageAdmin\TarifarioController as StageAdminTarifario;
use App\Http\Controllers\StageAdmin\TarifaSeguroController as StageAdminTarifaSeguro;
use App\Http\Controllers\StageAdmin\UsuarioController as StageAdminUsuario;
use App\Http\Controllers\StageAdmin\VehiculoController as StageAdminVehiculo;
use App\Http\Controllers\StageAdmin\ZonaRepartoController as StageAdminZonaReparto;
use App\Http\Controllers\StageCli\AccesoController as CliAcceso;
use App\Http\Controllers\StageCli\CargaMasivaController as CliCargaMasiva;
use App\Http\Controllers\StageCli\CasilleroController as CliCasillero;
use App\Http\Controllers\StageCli\CatalogoController as CliCatalogo;
use App\Http\Controllers\StageCli\CotizadorController as CliCotizador;
use App\Http\Controllers\StageCli\CuentaController as CliCuenta;
use App\Http\Controllers\StageCli\CuponController as CliCupon;
use App\Http\Controllers\StageCli\DevolucionController as CliDevolucion;
use App\Http\Controllers\StageCli\EnvioController as CliEnvio;
use App\Http\Controllers\StageCli\IntegracionesController as CliIntegraciones;
use App\Http\Controllers\StageCli\LibretaController as CliLibreta;
use App\Http\Controllers\StageCli\MisEnviosController as CliMisEnvios;
use App\Http\Controllers\StageCli\PaqueteBoxController as CliPaqueteBox;
use App\Http\Controllers\StageCli\PerfilController as CliPerfil;
use App\Http\Controllers\StageCli\ReclamosController as CliReclamos;
use App\Http\Controllers\StageCli\RecojosController as CliRecojos;
use App\Http\Controllers\StageCli\ServiciosController as CliServicios;
use App\Http\Controllers\StageLog\AlmacenController as LogAlmacen;
use App\Http\Controllers\StageLog\BultosSinGuiaController as LogBultosSinGuia;
use App\Http\Controllers\StageLog\ChatController as LogChat;
use App\Http\Controllers\StageLog\ConvenioController as LogConvenio;
use App\Http\Controllers\StageLog\DescargasController as LogDescargas;
use App\Http\Controllers\StageLog\DespachosController as LogDespachos;
use App\Http\Controllers\StageLog\DevolucionesController as LogDevoluciones;
use App\Http\Controllers\StageLog\EtiquetasController as LogEtiquetas;
use App\Http\Controllers\StageLog\GuiasController as LogGuias;
use App\Http\Controllers\StageLog\ImportacionesController as LogImportaciones;
use App\Http\Controllers\StageLog\InterlineaController as LogInterlinea;
use App\Http\Controllers\StageLog\InventariosController as LogInventarios;
use App\Http\Controllers\StageLog\MinidespachosController as LogMinidespachos;
use App\Http\Controllers\StageLog\ObservacionesController as LogObservaciones;
use App\Http\Controllers\StageLog\ReclamosController as LogReclamos;
use App\Http\Controllers\StageLog\RecojosController as LogRecojos;
use App\Http\Controllers\StageLog\RedController as LogRed;
use App\Http\Controllers\StageLog\RePesoController as LogRePeso;
use App\Http\Controllers\StageLog\RutasController as LogRutas;
use App\Http\Controllers\StageLog\TorreController as LogTorre;
use App\Http\Controllers\StageWeb\SitioController as WebSitio;
use App\Http\Controllers\StageWebController;
use App\Http\Controllers\StoreWebhookController;
use App\Http\Middleware\EnsureClienteCli;
use App\Http\Middleware\EnsureDispositivoAprobado;
use App\Http\Middleware\EnsurePasswordCambiadaApi;
use App\Http\Middleware\EnsurePermiso;
use App\Http\Middleware\EnsureVersionApp;
use App\Http\Middleware\RejectSuspendedTenant;
use App\Support\Facturacion\Erpbo\ErpboCliente;
use App\Support\Integraciones\ProbadorIntegraciones;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
|--------------------------------------------------------------------------
| Tenant Routes
|--------------------------------------------------------------------------
|
| Here you can register the tenant routes for your application.
| These routes are loaded by the TenantRouteServiceProvider.
|
| Feel free to customize them however you want. Good luck!
|
*/

Route::middleware([
    'web',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
    RejectSuspendedTenant::class,
])->group(function () {
    // StageWeb (F3) -- mini-sitio público de esta empresa, resuelto por su propio dominio.
    Route::get('/', [StageWebController::class, 'home'])->name('web.home');

    // El panel Blade de la empresa se reemplazó por StageADMIN en React (/admin). Las direcciones
    // viejas redirigen para que los correos ya enviados y los marcadores sigan funcionando.
    Route::redirect('/login', '/admin')->name('empresa.login');
    Route::redirect('/password', '/admin')->name('empresa.password');
    Route::redirect('/panel', '/admin')->name('empresa.panel');

    // Apps React: resuelven sus propias rutas. StageADMIN (/admin, /admin/clientes, ...) para el
    // personal de la empresa; StageCLI (/cliente, /cliente/ingreso, ...) para sus clientes.
    Route::get('/admin/{ruta?}', [AppReactController::class, 'stageadmin'])->where('ruta', '.*')->name('empresa.stageadmin');
    Route::get('/cliente/{ruta?}', [AppReactController::class, 'stagecli'])->where('ruta', '.*')->name('empresa.stagecli');

});

// API de la empresa courier (login + endpoints protegidos) -- stateless, por eso 'api'
// y no 'web'. InitializeTenancyByDomain resuelve el tenant igual, sin sesion.
// RejectSuspendedTenant va antes de cualquier ruta (hasta el /login) -- StageBACK, "suspender
// una empresa" (4.6) tiene que bloquear de verdad, no ser solo un dato.
// EnsureVersionApp: las apps móviles (X-App) desactualizadas no entran ni al /login.
Route::middleware([
    'api',
    InitializeTenancyByDomain::class,
    PreventAccessFromCentralDomains::class,
    RejectSuspendedTenant::class,
    EnsureVersionApp::class,
])->prefix('api')->name('tenant.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('login');

    // T52: cotizador y tracking publicos (sin login) para la landing/WebAPP --
    // throttle aparte (mas generoso que login, pero evita scraping/DoS basico
    // contra el motor de tarifas y el lookup por tracking_number).
    Route::middleware('throttle:30,1')->prefix('public')->name('public.')->group(function () {
        Route::post('/quote', [PublicController::class, 'quote'])->name('quote');
        // where('.+') -- un codigo de pieza (Pieza::codigo, ej. "EMP-00000123-1/2") lleva un "/"
        // literal; sin esto Laravel solo captura hasta el primer "/" como {numero}.
        Route::get('/tracking/{numero}', [PublicController::class, 'tracking'])->where('numero', '.+')->name('tracking');
        Route::get('/branding', [PublicController::class, 'branding'])->name('branding');
        // Apps móviles: versión vigente y APK (pantalla de actualización de NexsolCargo Messenger).
        Route::get('/apps/{app}/version', [PublicController::class, 'versionApp'])->name('apps.version');
    });

    // PDF y XML de una factura por enlace firmado (Factura::urlDocumento): se abre sin token.
    Route::get('/documentos/facturas/{factura}/{formato}', FacturaDocumentoController::class)
        ->whereNumber('factura')->whereIn('formato', ['pdf', 'xml'])->middleware(['signed', 'throttle:60,1'])->name('documentos.factura');

    // Autogestión del destinatario (fase 8) -- público, identidad por token
    // de `enlace_destinatario` (enviado al celular real por WhatsApp), no
    // por sesión. Mismo throttle que el resto de lo público.
    // StageWEB: el sitio público de la empresa (sin login). Los formularios, con un límite más bajo.
    Route::middleware('throttle:60,1,web')->prefix('web')->name('web.')->group(function () {
        Route::get('/inicio', [WebSitio::class, 'inicio'])->name('inicio');
        Route::get('/rastreo', [WebSitio::class, 'rastrear'])->name('rastreo.index');
        Route::get('/rastreo/encadenado/{token}', [WebSitio::class, 'rastreoEncadenado'])->where('token', '[a-z0-9]{32}')->name('rastreo.encadenado');
        Route::get('/rastreo/{numero}', [WebSitio::class, 'rastreo'])->where('numero', '.+')->name('rastreo.show');
        Route::post('/cotizar', [WebSitio::class, 'cotizar'])->name('cotizar');
        Route::get('/servicios', [WebSitio::class, 'servicios'])->name('servicios.index');
        Route::get('/servicios/{codigo}', [WebSitio::class, 'servicio'])->name('servicios.show');
        Route::get('/sucursales', [WebSitio::class, 'sucursales'])->name('sucursales');
        Route::get('/preguntas', [WebSitio::class, 'preguntas'])->name('preguntas');
        Route::get('/paginas/{slug}', [WebSitio::class, 'pagina'])->where('slug', '[a-z0-9-]+')->name('paginas.show');
        Route::get('/casillero', [WebSitio::class, 'casillero'])->name('casillero');
        Route::post('/casillero/cotizar', [WebSitio::class, 'cotizarCasillero'])->name('casillero.cotizar');
        Route::middleware('throttle:10,1,web-formularios')->group(function () {
            Route::post('/contacto', [WebSitio::class, 'contacto'])->name('contacto');
            Route::post('/empresas', [WebSitio::class, 'empresas'])->name('empresas');
            Route::post('/facturas/consulta', [WebSitio::class, 'factura'])->name('facturas.consulta');
        });
    });

    Route::middleware('throttle:30,1')->prefix('destinatario')->name('destinatario.')->group(function () {
        Route::get('/{token}', [DestinatarioController::class, 'show'])->name('show');
        Route::get('/{token}/sucursales', [DestinatarioController::class, 'sucursales'])->name('sucursales');
        Route::post('/{token}/verificacion', [DestinatarioController::class, 'pedirCodigo'])->middleware('throttle:6,1,destinatario-codigo')->name('verificacion');
        Route::post('/{token}/verificacion/confirmar', [DestinatarioController::class, 'verificar'])->name('verificacion.confirmar');
        Route::post('/{token}/cambios', [DestinatarioController::class, 'store'])->name('cambios');
        Route::get('/{token}/cambios/{cambio}/pago', [DestinatarioController::class, 'pago'])->whereNumber('cambio')->name('cambios.pago');
        Route::post('/{token}/cambios/{cambio}/pago', [DestinatarioController::class, 'nuevoQr'])->whereNumber('cambio')->name('cambios.pago.nuevo');
        Route::post('/{token}/cambios/{cambio}/pago/simular', [DestinatarioController::class, 'simularPago'])->whereNumber('cambio')->name('cambios.pago.simular');
        Route::post('/{token}/calificacion', [DestinatarioController::class, 'calificar'])->name('calificacion');
    });

    // StageCLI · CLI-01/02: ingreso y registro del cliente con código por WhatsApp (público).
    Route::middleware('throttle:20,1')->prefix('cli')->name('cli.')->group(function () {
        Route::post('/acceso/codigo', [CliAcceso::class, 'codigo'])->name('acceso.codigo');
        Route::post('/acceso', [CliAcceso::class, 'ingresar'])->name('acceso');
        Route::post('/registro', [CliAcceso::class, 'registro'])->name('registro');
        Route::post('/registro/verificar', [CliAcceso::class, 'verificarRegistro'])->name('registro.verificar');
    });

    // T67: intake de pedidos Shopify/WooCommerce -- publico (esas plataformas no
    // pueden loguearse como un usuario), el webhookToken en la URL identifica al
    // comercio y la firma HMAC de cada plataforma lo autentica de verdad.
    Route::middleware('throttle:60,1')->prefix('webhooks')->name('webhooks.')->group(function () {
        Route::post('/shopify/{webhookToken}', [StoreWebhookController::class, 'shopify'])->name('shopify');
        Route::post('/woocommerce/{webhookToken}', [StoreWebhookController::class, 'woocommerce'])->name('woocommerce');
        // Aviso de pago de SIP (MC4): el token de la URL es de la empresa (ConfigPasarelaQr).
        Route::post('/qr/sip/{token}', SipQrWebhookController::class)->name('qr.sip');
    });

    // Con contraseña temporal solo /me, /password y /logout (EnsurePasswordCambiadaApi).
    // ADM-04: cada ruta exige el permiso que la cubre (EnsurePermiso + CatalogoPermisos, reemplaza a
    // los `role:` fijos) y la app del mensajero opera desde un celular aprobado (EnsureDispositivoAprobado).
    Route::middleware(['auth:sanctum', EnsurePasswordCambiadaApi::class, EnsurePermiso::class, EnsureDispositivoAprobado::class])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/password', [AuthController::class, 'cambiarPassword'])->middleware('throttle:10,1')->name('password');

        // ADM-04 · Dispositivos, lado app del mensajero: registrar el celular (queda PENDIENTE hasta
        // que lo aprueban) y consultar su estado (pantalla de espera).
        Route::post('/dispositivos', [StageAdminDispositivo::class, 'registrar'])->name('dispositivos.registrar');
        Route::get('/dispositivos/numeracion', [StageAdminDispositivo::class, 'numeracion'])->name('dispositivos.numeracion');

        // App del mensajero (StageMESSENGER): posición GPS y chat con la central.
        Route::prefix('mensajero')->name('mensajero.')->group(function () {
            Route::post('/posiciones', [AppMensajeroController::class, 'posiciones'])->middleware('throttle:120,1')->name('posiciones');
            Route::get('/chat', [AppMensajeroController::class, 'chat'])->name('chat.show');
            Route::post('/chat/mensajes', [AppMensajeroController::class, 'enviar'])->name('chat.enviar');
            Route::get('/chat/mensajes/{mensaje}/adjunto', [AppMensajeroController::class, 'adjunto'])->whereNumber('mensaje')->name('chat.adjunto');
            // MSG-03 Tablero, MSG-06 Rutero, MSG-07 Detalle de parada
            Route::get('/hoy', [MsgTareas::class, 'hoy'])->name('hoy');
            Route::get('/ruta', [MsgTareas::class, 'ruta'])->name('ruta.show');
            Route::post('/ruta/orden', [MsgTareas::class, 'reordenar'])->middleware('idempotent')->name('ruta.orden');
            Route::post('/ruta/recalcular', [MsgTareas::class, 'recalcular'])->middleware('idempotent')->name('ruta.recalcular');
            Route::get('/tareas/{tarea}', [MsgTareas::class, 'show'])->whereNumber('tarea')->name('tareas.show');
            Route::post('/tareas/{tarea}/entendido', [MsgTareas::class, 'entendido'])->whereNumber('tarea')->middleware('idempotent')->name('tareas.entendido');
            // MSG-04 Bolsa de recojos
            Route::get('/bolsa', [MsgBolsa::class, 'index'])->name('bolsa.index');
            Route::post('/bolsa/{recojo}/aceptar', [MsgBolsa::class, 'aceptar'])->whereNumber('recojo')->middleware('idempotent')->name('bolsa.aceptar');
            // MSG-05 Carga del vehículo
            Route::get('/carga', [MsgCarga::class, 'show'])->name('carga.show');
            Route::post('/carga/lecturas', [MsgCarga::class, 'leer'])->middleware('idempotent')->name('carga.lecturas');
            Route::post('/carga/salir', [MsgCarga::class, 'salir'])->middleware('idempotent')->name('carga.salir');
            Route::post('/carga/conteo', [MsgCarga::class, 'conteo'])->middleware('idempotent')->name('carga.conteo');
            Route::post('/carga/recibir-todo', [MsgCarga::class, 'recibirTodo'])->middleware('idempotent')->name('carga.recibir-todo');
            Route::post('/carga/muestra', [MsgCarga::class, 'muestra'])->middleware('idempotent')->name('carga.muestra');
            // MSG-08/09 Entrega y prueba, MSG-10 Cobro, MSG-11 Entrega fallida
            Route::get('/motivos', [MsgEntrega::class, 'motivos'])->name('entrega.motivos');
            Route::post('/tareas/{tarea}/entrega', [MsgEntrega::class, 'entregar'])->whereNumber('tarea')->middleware('idempotent')->name('entrega.entregar');
            Route::post('/tareas/{tarea}/cobros', [MsgEntrega::class, 'cobrar'])->whereNumber('tarea')->middleware('idempotent')->name('entrega.cobrar');
            Route::get('/tareas/{tarea}/cobros/{codigo}', [MsgEntrega::class, 'estadoQr'])->whereNumber('tarea')->whereUuid('codigo')->name('entrega.cobro');
            Route::post('/tareas/{tarea}/fallida', [MsgEntrega::class, 'fallida'])->whereNumber('tarea')->middleware('idempotent')->name('entrega.fallida');
            // MSG-12 Recojo con validación, MSG-13 sin pre-guía, MSG-14 Etiquetas
            Route::post('/tareas/{tarea}/recojo/guias', [MsgRecojo::class, 'nuevaGuia'])->whereNumber('tarea')->middleware('idempotent')->name('recojo.guias.store');
            Route::post('/tareas/{tarea}/recojo/guias/{guia}/medidas', [MsgRecojo::class, 'medidas'])->whereNumber('tarea')->whereUuid('guia')->middleware('idempotent')->name('recojo.medidas');
            Route::post('/tareas/{tarea}/recojo/guias/{guia}/cobros', [MsgRecojo::class, 'cobrar'])->whereNumber('tarea')->whereUuid('guia')->middleware('idempotent')->name('recojo.cobrar');
            Route::get('/tareas/{tarea}/recojo/guias/{guia}/cobros/{codigo}', [MsgRecojo::class, 'estadoQr'])->whereNumber('tarea')->whereUuid(['guia', 'codigo'])->name('recojo.cobro');
            Route::post('/tareas/{tarea}/recojo/completar', [MsgRecojo::class, 'completar'])->whereNumber('tarea')->middleware('idempotent')->name('recojo.completar');
            Route::post('/tareas/{tarea}/recojo/fallido', [MsgRecojo::class, 'fallido'])->whereNumber('tarea')->middleware('idempotent')->name('recojo.fallido');
            Route::get('/guias/{guia}/etiqueta', [MsgRecojo::class, 'etiqueta'])->whereUuid('guia')->name('recojo.etiqueta');
            // MSG-13 Guía asistida (permiso recojo.registrar)
            Route::get('/guia-asistida/remitente', [MsgAsistida::class, 'buscarRemitente'])->name('recojo.asistida.remitente.buscar');
            Route::post('/guia-asistida/remitente', [MsgAsistida::class, 'remitente'])->middleware('idempotent')->name('recojo.asistida.remitente');
            Route::post('/guia-asistida/cotizacion', [MsgAsistida::class, 'cotizacion'])->name('recojo.asistida.cotizacion');
            Route::post('/guia-asistida', [MsgAsistida::class, 'store'])->middleware('idempotent')->name('recojo.asistida.store');
            // MSG-20/21 Mostrador móvil
            Route::get('/mostrador', [MsgMostrador::class, 'inicio'])->name('mostrador.inicio');
            Route::get('/mostrador/talonario/{numero}', [MsgMostrador::class, 'talonario'])->whereNumber('numero')->name('mostrador.talonario');
            Route::post('/mostrador/guias', [MsgMostrador::class, 'registrar'])->middleware('idempotent')->name('mostrador.guias.store');
            Route::get('/mostrador/guias', [MsgMostrador::class, 'guias'])->name('mostrador.guias.index');
            Route::get('/mostrador/guias/{guia}/etiqueta', [MsgMostrador::class, 'etiqueta'])->whereUuid('guia')->name('mostrador.guias.etiqueta');
            Route::get('/mostrador/despacho', [MsgMostrador::class, 'porDespachar'])->name('mostrador.despacho.show');
            Route::post('/mostrador/despacho', [MsgMostrador::class, 'emitirDespacho'])->middleware('idempotent')->name('mostrador.despacho.store');
            Route::get('/mostrador/despachos/{despacho}/pdf', [MsgMostrador::class, 'pdf'])->whereNumber('despacho')->name('mostrador.despachos.pdf');
            // MSG-19 Observar envío
            Route::get('/observaciones/tipos', [MsgObservacion::class, 'tipos'])->name('observaciones.tipos');
            Route::post('/observaciones', [MsgObservacion::class, 'store'])->middleware('idempotent')->name('observaciones.store');
            // MSG-22 Sin impresora
            Route::get('/sin-impresora', [MsgSinImpresora::class, 'show'])->name('sin-impresora.show');
            Route::post('/sin-impresora/reporte', [MsgSinImpresora::class, 'reportar'])->middleware('idempotent')->name('sin-impresora.reporte');
            Route::post('/piezas/{pieza}/sticker', [MsgSinImpresora::class, 'sticker'])->whereUuid('pieza')->middleware('idempotent')->name('piezas.sticker');
            Route::get('/piezas/{pieza}/numero-a-mano', [MsgSinImpresora::class, 'numero'])->whereUuid('pieza')->name('piezas.numero');
            Route::post('/piezas/{pieza}/numero-a-mano', [MsgSinImpresora::class, 'manual'])->whereUuid('pieza')->middleware('idempotent')->name('piezas.manual');
            // MSG-16 Cierre de jornada, MSG-18 Sincronización
            Route::get('/cierre', [MsgCierre::class, 'show'])->name('cierre.show');
            Route::post('/cierre/descarga', [MsgCierre::class, 'descarga'])->middleware('idempotent')->name('cierre.descarga');
            Route::post('/cierre/cerrar', [MsgCierre::class, 'cerrar'])->middleware('idempotent')->name('cierre.cerrar');
            Route::get('/sincronizacion', [MsgCierre::class, 'sincronizacion'])->name('sincronizacion');
            // MSG-17 Avisos y puntaje
            Route::get('/avisos', [MsgAvisos::class, 'avisos'])->name('avisos.index');
            Route::post('/avisos/{aviso}/leido', [MsgAvisos::class, 'leido'])->whereNumber('aviso')->middleware('idempotent')->name('avisos.leido');
            Route::get('/puntaje', [MsgAvisos::class, 'puntaje'])->name('puntaje');
        });

        // StageAIR · carga aérea doméstica.
        Route::prefix('air')->name('air.')->group(function () {
            // AIR-01 Aceptación y AWB
            Route::post('/aceptaciones/cotizar', [AirAceptacion::class, 'cotizar'])->name('aceptaciones.cotizar');
            Route::post('/aceptaciones', [AirAceptacion::class, 'store'])->name('aceptaciones.store');
            Route::get('/vuelos/sugeridos', [AirAceptacion::class, 'sugeridos'])->name('vuelos.sugeridos');
            Route::get('/awb/{guia}', [AirAceptacion::class, 'show'])->whereUuid('guia')->name('awb.show');
            Route::get('/awb/{guia}/pdf', [AirAceptacion::class, 'pdf'])->whereUuid('guia')->name('awb.pdf');
            // AIR-02 Inspección de seguridad
            Route::get('/inspecciones', [AirInspeccion::class, 'cola'])->name('inspecciones.index');
            Route::post('/inspecciones', [AirInspeccion::class, 'store'])->name('inspecciones.store');
            // AIR-03 Vuelos
            Route::get('/vuelos', [AirVuelo::class, 'index'])->name('vuelos.index');
            Route::post('/vuelos', [AirVuelo::class, 'store'])->name('vuelos.store');
            Route::post('/vuelos/importar', [AirVuelo::class, 'importar'])->name('vuelos.importar');
            Route::get('/vuelos/{vuelo}', [AirVuelo::class, 'show'])->whereNumber('vuelo')->name('vuelos.show');
            Route::patch('/vuelos/{vuelo}', [AirVuelo::class, 'update'])->whereNumber('vuelo')->name('vuelos.update');
            Route::post('/vuelos/{vuelo}/estado', [AirVuelo::class, 'estado'])->whereNumber('vuelo')->name('vuelos.estado');
            // AIR-04 Planificación de carga
            Route::get('/vuelos/{vuelo}/planificacion', [AirPlanificacion::class, 'show'])->whereNumber('vuelo')->name('planificacion.show');
            Route::post('/vuelos/{vuelo}/planificacion/asignar', [AirPlanificacion::class, 'asignar'])->whereNumber('vuelo')->name('planificacion.asignar');
            Route::post('/vuelos/{vuelo}/planificacion/confirmar', [AirPlanificacion::class, 'confirmar'])->whereNumber('vuelo')->name('planificacion.confirmar');
            Route::post('/vuelos/{vuelo}/planificacion/desembarcar', [AirPlanificacion::class, 'desembarcar'])->whereNumber('vuelo')->name('planificacion.desembarcar');
            // AIR-05 Armado de ULD
            Route::get('/vuelos/{vuelo}/uld', [AirUld::class, 'index'])->whereNumber('vuelo')->name('uld.index');
            Route::post('/vuelos/{vuelo}/uld', [AirUld::class, 'store'])->whereNumber('vuelo')->name('uld.store');
            Route::get('/uld/{uld}', [AirUld::class, 'show'])->whereNumber('uld')->name('uld.show');
            Route::post('/uld/{uld}/lecturas', [AirUld::class, 'leer'])->whereNumber('uld')->name('uld.leer');
            Route::delete('/uld/{uld}/piezas/{pieza}', [AirUld::class, 'quitar'])->whereNumber('uld')->whereUuid('pieza')->name('uld.quitar');
            Route::post('/uld/{uld}/cerrar', [AirUld::class, 'cerrar'])->whereNumber('uld')->name('uld.cerrar');
            // AIR-06 Manifiesto de carga y cierre
            Route::get('/vuelos/{vuelo}/manifiesto', [AirCierre::class, 'show'])->whereNumber('vuelo')->name('manifiesto.show');
            Route::get('/vuelos/{vuelo}/manifiesto/pdf', [AirCierre::class, 'pdf'])->whereNumber('vuelo')->name('manifiesto.pdf');
            Route::post('/vuelos/{vuelo}/cerrar', [AirCierre::class, 'cerrar'])->whereNumber('vuelo')->name('manifiesto.cerrar');
            Route::post('/vuelos/{vuelo}/reabrir', [AirCierre::class, 'reabrir'])->whereNumber('vuelo')->name('manifiesto.reabrir');
            Route::post('/vuelos/{vuelo}/despegue', [AirCierre::class, 'despegue'])->whereNumber('vuelo')->name('manifiesto.despegue');
            // AIR-07 Llegada y entrega en aeropuerto
            Route::get('/llegadas', [AirLlegada::class, 'index'])->name('llegadas.index');
            Route::post('/vuelos/{vuelo}/arribo', [AirLlegada::class, 'arribo'])->whereNumber('vuelo')->name('llegadas.arribo');
            Route::get('/vuelos/{vuelo}/recepcion', [AirLlegada::class, 'recepcion'])->whereNumber('vuelo')->name('llegadas.recepcion');
            Route::post('/vuelos/{vuelo}/recepcion/lecturas', [AirLlegada::class, 'leer'])->whereNumber('vuelo')->name('llegadas.leer');
            Route::post('/vuelos/{vuelo}/recepcion/cerrar', [AirLlegada::class, 'cerrar'])->whereNumber('vuelo')->name('llegadas.cerrar');
            Route::get('/entregas', [AirEntrega::class, 'index'])->name('entregas.index');
            Route::get('/entregas/{guia}', [AirEntrega::class, 'show'])->whereUuid('guia')->name('entregas.show');
            Route::post('/entregas/{guia}', [AirEntrega::class, 'store'])->whereUuid('guia')->name('entregas.store');
            // Interlínea con couriers de la plataforma
            Route::get('/interlinea/convenios', [AirInterlinea::class, 'convenios'])->name('interlinea.convenios.index');
            Route::post('/interlinea/convenios/{convenio}/aprobar', [AirInterlinea::class, 'aprobar'])->whereNumber('convenio')->name('interlinea.convenios.aprobar');
            Route::post('/interlinea/convenios/{convenio}/estado', [AirInterlinea::class, 'estado'])->whereNumber('convenio')->name('interlinea.convenios.estado');
            Route::get('/interlinea/entregas', [AirInterlinea::class, 'entregas'])->name('interlinea.entregas.index');
            Route::post('/interlinea/entregas/{guia}', [AirInterlinea::class, 'entregar'])->whereUuid('guia')->name('interlinea.entregas.store');
        });

        // StageBOX · casillero internacional (Miami → Bolivia).
        Route::prefix('box')->name('box.')->group(function () {
            Route::get('/tablero', BoxTablero::class)->name('tablero');
            // Casilleros
            Route::get('/casilleros', [BoxCasillero::class, 'index'])->name('casilleros.index');
            Route::post('/casilleros', [BoxCasillero::class, 'store'])->name('casilleros.store');
            Route::get('/casilleros/{casillero}', [BoxCasillero::class, 'show'])->whereNumber('casillero')->name('casilleros.show');
            Route::patch('/casilleros/{casillero}', [BoxCasillero::class, 'update'])->whereNumber('casillero')->name('casilleros.update');
            // Tarifas y cambio
            Route::get('/tarifas', [BoxTarifa::class, 'index'])->name('tarifas.index');
            Route::post('/tarifas', [BoxTarifa::class, 'store'])->name('tarifas.store');
            Route::patch('/tarifas/{tarifa}', [BoxTarifa::class, 'update'])->whereNumber('tarifa')->name('tarifas.update');
            Route::get('/tipo-cambio', [BoxTarifa::class, 'tiposCambio'])->name('tipo-cambio.index');
            Route::post('/tipo-cambio', [BoxTarifa::class, 'guardarTipoCambio'])->name('tipo-cambio.store');
            Route::post('/cotizar', [BoxTarifa::class, 'cotizar'])->name('cotizar');
            // Recepción en Miami
            Route::get('/recepcion/buscar', [BoxRecepcion::class, 'buscar'])->name('recepcion.buscar');
            Route::post('/recepcion', [BoxRecepcion::class, 'store'])->name('recepcion.store');
            Route::get('/recepcion/{paquete}', [BoxRecepcion::class, 'show'])->whereNumber('paquete')->name('recepcion.show');
            Route::get('/recepcion/{paquete}/sticker', [BoxRecepcion::class, 'sticker'])->whereNumber('paquete')->name('recepcion.sticker');
            // Sin identificar
            Route::get('/sin-identificar', [BoxSinIdentificar::class, 'index'])->name('sin-identificar.index');
            Route::post('/sin-identificar/{paquete}/asignar', [BoxSinIdentificar::class, 'asignar'])->whereNumber('paquete')->name('sin-identificar.asignar');
            Route::get('/sin-identificar/{paquete}/posibles', [BoxSinIdentificar::class, 'posibles'])->whereNumber('paquete')->name('sin-identificar.posibles');
            Route::post('/sin-identificar/{paquete}/avisar', [BoxSinIdentificar::class, 'avisar'])->whereNumber('paquete')->name('sin-identificar.avisar');
            Route::post('/sin-identificar/{paquete}/devolver', [BoxSinIdentificar::class, 'devolver'])->whereNumber('paquete')->name('sin-identificar.devolver');
            // Embarques internacionales
            Route::get('/embarques', [BoxEmbarque::class, 'index'])->name('embarques.index');
            Route::post('/embarques', [BoxEmbarque::class, 'store'])->name('embarques.store');
            Route::get('/embarques/{embarque}', [BoxEmbarque::class, 'show'])->whereNumber('embarque')->name('embarques.show');
            Route::patch('/embarques/{embarque}', [BoxEmbarque::class, 'update'])->whereNumber('embarque')->name('embarques.update');
            Route::post('/embarques/{embarque}/paquetes', [BoxEmbarque::class, 'agregar'])->whereNumber('embarque')->name('embarques.paquetes.store');
            Route::delete('/embarques/{embarque}/paquetes/{paquete}', [BoxEmbarque::class, 'quitar'])->whereNumber('embarque')->whereNumber('paquete')->name('embarques.paquetes.destroy');
            Route::post('/embarques/{embarque}/documentos', [BoxEmbarque::class, 'documento'])->whereNumber('embarque')->name('embarques.documentos.store');
            Route::post('/embarques/{embarque}/avanzar', [BoxEmbarque::class, 'avanzar'])->whereNumber('embarque')->name('embarques.avanzar');
            Route::post('/embarques/{embarque}/anular', [BoxEmbarque::class, 'anular'])->whereNumber('embarque')->name('embarques.anular');
            // Llegada, cobro y entrega
            Route::get('/llegadas', [BoxLlegada::class, 'index'])->name('llegadas.index');
            Route::get('/llegadas/{embarque}', [BoxLlegada::class, 'show'])->whereNumber('embarque')->name('llegadas.show');
            Route::post('/llegadas/{embarque}/recibir-todo', [BoxLlegada::class, 'recibirTodo'])->whereNumber('embarque')->name('llegadas.recibir-todo');
            Route::post('/llegadas/{embarque}/lecturas', [BoxLlegada::class, 'leer'])->whereNumber('embarque')->name('llegadas.leer');
            Route::post('/llegadas/{embarque}/cerrar', [BoxLlegada::class, 'cerrar'])->whereNumber('embarque')->name('llegadas.cerrar');
            Route::get('/entregas', [BoxLlegada::class, 'entregas'])->name('entregas.index');
            Route::get('/entregas/{paquete}', [BoxLlegada::class, 'entrega'])->whereNumber('paquete')->name('entregas.show');
            Route::get('/entregas/{paquete}/fotos/{tipo}', [BoxLlegada::class, 'foto'])->whereNumber('paquete')->whereIn('tipo', ['paquete', 'etiqueta'])->name('entregas.foto');
            Route::post('/entregas/{paquete}', [BoxLlegada::class, 'entregar'])->whereNumber('paquete')->name('entregas.store');
            Route::post('/entregas/{paquete}/domicilio', [BoxLlegada::class, 'domicilio'])->whereNumber('paquete')->name('entregas.domicilio');
            Route::post('/entregas/{paquete}/qr', [BoxLlegada::class, 'qr'])->whereNumber('paquete')->name('entregas.qr');
            Route::get('/entregas/{paquete}/qr', [BoxLlegada::class, 'qrEstado'])->whereNumber('paquete')->name('entregas.qr.estado');
            // Envíos al interior (convenios con couriers de la plataforma)
            Route::get('/interior/convenios', [BoxInterior::class, 'convenios'])->name('interior.convenios.index');
            Route::post('/interior/convenios', [BoxInterior::class, 'solicitarConvenio'])->name('interior.convenios.store');
            Route::get('/interior', [BoxInterior::class, 'index'])->name('interior.index');
            Route::post('/interior', [BoxInterior::class, 'store'])->name('interior.store');
            Route::get('/interior/{envio}', [BoxInterior::class, 'show'])->whereNumber('envio')->name('interior.show');
            Route::post('/embarques/paquetes/{paquete}/documentos', [BoxEmbarque::class, 'documentoPaquete'])->whereNumber('paquete')->name('embarques.paquetes.documentos');
            Route::get('/embarques/{embarque}/manifiesto', [BoxEmbarque::class, 'manifiesto'])->whereNumber('embarque')->name('embarques.manifiesto');
        });

        // StageLOG · operación logística (supervisor y almacén).
        Route::prefix('log')->name('log.')->group(function () {
            Route::get('/torre', LogTorre::class)->name('torre');
            Route::get('/chats', [LogChat::class, 'index'])->name('chats.index');
            Route::post('/chats', [LogChat::class, 'abrir'])->name('chats.abrir');
            Route::get('/chats/{chat}/mensajes', [LogChat::class, 'mensajes'])->whereNumber('chat')->name('chats.mensajes');
            Route::post('/chats/{chat}/mensajes', [LogChat::class, 'enviar'])->whereNumber('chat')->name('chats.enviar');
            Route::get('/chats/{chat}/mensajes/{mensaje}/adjunto', [LogChat::class, 'adjunto'])->whereNumber(['chat', 'mensaje'])->name('chats.adjunto');
            // LOG-03 Recojos y asignación
            Route::get('/recojos', [LogRecojos::class, 'index'])->name('recojos.index');
            Route::post('/recojos', [LogRecojos::class, 'store'])->name('recojos.store');
            Route::post('/recojos/asignacion-automatica', [LogRecojos::class, 'automatica'])->name('recojos.automatica');
            Route::post('/recojos/programados', [LogRecojos::class, 'programados'])->name('recojos.programados');
            Route::post('/recojos/{recojo}/asignar', [LogRecojos::class, 'asignar'])->whereNumber('recojo')->name('recojos.asignar');
            Route::post('/recojos/{recojo}/desasignar', [LogRecojos::class, 'desasignar'])->whereNumber('recojo')->name('recojos.desasignar');
            Route::post('/recojos/{recojo}/reprogramar', [LogRecojos::class, 'reprogramar'])->whereNumber('recojo')->name('recojos.reprogramar');
            Route::post('/recojos/{recojo}/cancelar', [LogRecojos::class, 'cancelar'])->whereNumber('recojo')->name('recojos.cancelar');
            // LOG-22 Regularización de etiquetas
            Route::get('/etiquetas-manuales', [LogEtiquetas::class, 'index'])->name('etiquetas-manuales.index');
            Route::get('/etiquetas-manuales/{etiqueta}/foto', [LogEtiquetas::class, 'foto'])->whereNumber('etiqueta')->name('etiquetas-manuales.foto');
            Route::get('/etiquetas-manuales/{etiqueta}/sticker', [LogEtiquetas::class, 'sticker'])->whereNumber('etiqueta')->name('etiquetas-manuales.sticker');
            Route::post('/etiquetas-manuales/{etiqueta}/confirmar', [LogEtiquetas::class, 'confirmar'])->whereNumber('etiqueta')->name('etiquetas-manuales.confirmar');
            // LOG-06 Lecturas de almacén y LOG-08 Consolidación
            Route::post('/lecturas', [LogAlmacen::class, 'leer'])->name('lecturas.store');
            Route::get('/lecturas/sesiones/{sesion}', [LogAlmacen::class, 'sesion'])->whereUuid('sesion')->name('lecturas.sesion');
            Route::get('/contenedores', [LogAlmacen::class, 'contenedores'])->name('contenedores.index');
            Route::post('/contenedores', [LogAlmacen::class, 'crearContenedor'])->name('contenedores.store');
            Route::get('/contenedores/{contenedor}', [LogAlmacen::class, 'contenedor'])->whereNumber('contenedor')->name('contenedores.show');
            Route::post('/contenedores/{contenedor}/piezas', [LogAlmacen::class, 'agregarPieza'])->whereNumber('contenedor')->name('contenedores.piezas.store');
            Route::delete('/contenedores/{contenedor}/piezas/{pieza}', [LogAlmacen::class, 'quitarPieza'])->whereNumber('contenedor')->whereUuid('pieza')->name('contenedores.piezas.destroy');
            Route::post('/contenedores/{contenedor}/cerrar', [LogAlmacen::class, 'cerrar'])->whereNumber('contenedor')->name('contenedores.cerrar');
            Route::get('/contenedores/{contenedor}/etiqueta', [LogAlmacen::class, 'etiqueta'])->whereNumber('contenedor')->name('contenedores.etiqueta');
            Route::post('/contenedores/{contenedor}/desconsolidar', [LogAlmacen::class, 'desconsolidar'])->whereNumber('contenedor')->name('contenedores.desconsolidar');
            // LOG-20 Importación de manifiestos
            Route::get('/importaciones', [LogImportaciones::class, 'index'])->name('importaciones.index');
            Route::get('/importaciones/plantilla', [LogImportaciones::class, 'plantilla'])->name('importaciones.plantilla');
            Route::post('/importaciones', [LogImportaciones::class, 'store'])->name('importaciones.store');
            Route::post('/importaciones/foto', [LogImportaciones::class, 'storeFoto'])->name('importaciones.store-foto');
            Route::get('/importaciones/{importacion}/foto', [LogImportaciones::class, 'foto'])->whereNumber('importacion')->name('importaciones.foto');
            Route::get('/importaciones/{importacion}', [LogImportaciones::class, 'show'])->whereNumber('importacion')->name('importaciones.show');
            Route::patch('/importaciones/{importacion}/filas/{fila}', [LogImportaciones::class, 'corregir'])->whereNumber(['importacion', 'fila'])->name('importaciones.filas.update');
            Route::post('/importaciones/{importacion}/validar', [LogImportaciones::class, 'validar'])->whereNumber('importacion')->name('importaciones.validar');
            Route::post('/importaciones/{importacion}/confirmar', [LogImportaciones::class, 'confirmar'])->whereNumber('importacion')->name('importaciones.confirmar');
            Route::post('/importaciones/{importacion}/anular', [LogImportaciones::class, 'anular'])->whereNumber('importacion')->name('importaciones.anular');
            // LOG-21 Bultos sin guía
            Route::get('/bultos-sin-guia', [LogBultosSinGuia::class, 'index'])->name('bultos-sin-guia.index');
            Route::post('/bultos-sin-guia', [LogBultosSinGuia::class, 'store'])->name('bultos-sin-guia.store');
            Route::get('/bultos-sin-guia/{bulto}', [LogBultosSinGuia::class, 'show'])->whereNumber('bulto')->name('bultos-sin-guia.show');
            Route::get('/bultos-sin-guia/{bulto}/foto', [LogBultosSinGuia::class, 'foto'])->whereNumber('bulto')->name('bultos-sin-guia.foto');
            Route::get('/bultos-sin-guia/{bulto}/etiqueta', [LogBultosSinGuia::class, 'etiqueta'])->whereNumber('bulto')->name('bultos-sin-guia.etiqueta');
            Route::post('/bultos-sin-guia/{bulto}/regularizar', [LogBultosSinGuia::class, 'regularizar'])->whereNumber('bulto')->name('bultos-sin-guia.regularizar');
            Route::post('/bultos-sin-guia/{bulto}/devolver', [LogBultosSinGuia::class, 'devolver'])->whereNumber('bulto')->name('bultos-sin-guia.devolver');
            // LOG-17 Envíos observados y división de guías
            Route::get('/observaciones', [LogObservaciones::class, 'index'])->name('observaciones.index');
            Route::post('/observaciones', [LogObservaciones::class, 'store'])->name('observaciones.store');
            Route::get('/observaciones/retenidas', [LogObservaciones::class, 'retenidas'])->name('observaciones.retenidas');
            Route::get('/observaciones/{observacion}', [LogObservaciones::class, 'show'])->whereNumber('observacion')->name('observaciones.show');
            Route::post('/observaciones/{observacion}/liberar', [LogObservaciones::class, 'liberar'])->whereNumber('observacion')->name('observaciones.liberar');
            Route::get('/observaciones/{observacion}/foto', [LogObservaciones::class, 'foto'])->whereNumber('observacion')->name('observaciones.foto');
            Route::get('/observaciones/{observacion}/nota-voz', [LogObservaciones::class, 'notaVoz'])->whereNumber('observacion')->name('observaciones.nota-voz');
            Route::post('/observaciones/{observacion}/division/vista', [LogObservaciones::class, 'vistaDivision'])->whereNumber('observacion')->name('observaciones.division.vista');
            Route::post('/observaciones/{observacion}/dividir', [LogObservaciones::class, 'dividir'])->whereNumber('observacion')->name('observaciones.dividir');
            Route::post('/observaciones/{observacion}/reclasificar', [LogObservaciones::class, 'reclasificar'])->whereNumber('observacion')->name('observaciones.reclasificar');
            Route::post('/observaciones/{observacion}/resolver', [LogObservaciones::class, 'resolver'])->whereNumber('observacion')->name('observaciones.resolver');
            // LOG-18 Armado de minidespachos de reparto
            Route::get('/minidespachos', [LogMinidespachos::class, 'index'])->name('minidespachos.index');
            Route::post('/minidespachos', [LogMinidespachos::class, 'store'])->name('minidespachos.store');
            Route::get('/minidespachos/{minidespacho}', [LogMinidespachos::class, 'show'])->whereNumber('minidespacho')->name('minidespachos.show');
            Route::post('/minidespachos/{minidespacho}/lecturas', [LogMinidespachos::class, 'leer'])->whereNumber('minidespacho')->name('minidespachos.lecturas');
            Route::post('/minidespachos/{minidespacho}/quitar', [LogMinidespachos::class, 'quitar'])->whereNumber('minidespacho')->name('minidespachos.quitar');
            Route::post('/minidespachos/{minidespacho}/listo', [LogMinidespachos::class, 'listo'])->whereNumber('minidespacho')->name('minidespachos.listo');
            Route::post('/minidespachos/{minidespacho}/conteo', [LogMinidespachos::class, 'conteo'])->whereNumber('minidespacho')->name('minidespachos.conteo');
            Route::get('/minidespachos/{minidespacho}/pdf', [LogMinidespachos::class, 'pdf'])->whereNumber('minidespacho')->name('minidespachos.pdf');
            // LOG-19 Recepción de mensajeros (playa de descarga)
            Route::get('/descargas', [LogDescargas::class, 'index'])->name('descargas.index');
            Route::get('/descargas/{minidespacho}', [LogDescargas::class, 'show'])->whereNumber('minidespacho')->name('descargas.show');
            Route::post('/descargas/{minidespacho}/conteo', [LogDescargas::class, 'conteo'])->whereNumber('minidespacho')->name('descargas.conteo');
            Route::post('/descargas/{minidespacho}/recibir-todo', [LogDescargas::class, 'recibirTodo'])->whereNumber('minidespacho')->name('descargas.recibir-todo');
            Route::post('/descargas/{minidespacho}/lecturas', [LogDescargas::class, 'leer'])->whereNumber('minidespacho')->name('descargas.lecturas');
            Route::get('/descargas/{minidespacho}/buscar', [LogDescargas::class, 'buscar'])->whereNumber('minidespacho')->name('descargas.buscar');
            Route::post('/descargas/{minidespacho}/observar', [LogDescargas::class, 'observar'])->whereNumber('minidespacho')->name('descargas.observar');
            Route::post('/descargas/{minidespacho}/cerrar', [LogDescargas::class, 'cerrar'])->whereNumber('minidespacho')->name('descargas.cerrar');
            // LOG-09 Despachos y manifiestos, LOG-10 Recepción
            Route::get('/despachos', [LogDespachos::class, 'index'])->name('despachos.index');
            Route::post('/despachos', [LogDespachos::class, 'store'])->name('despachos.store');
            Route::get('/despachos/transbordo', [LogDespachos::class, 'transbordo'])->name('despachos.transbordo');
            Route::get('/despachos/{despacho}', [LogDespachos::class, 'show'])->whereNumber('despacho')->name('despachos.show');
            Route::post('/despachos/{despacho}/items', [LogDespachos::class, 'agregarItem'])->whereNumber('despacho')->name('despachos.items.store');
            Route::delete('/despachos/{despacho}/items/{item}', [LogDespachos::class, 'quitarItem'])->whereNumber(['despacho', 'item'])->name('despachos.items.destroy');
            Route::post('/despachos/{despacho}/manifiestos', [LogDespachos::class, 'agregarManifiesto'])->whereNumber('despacho')->name('despachos.manifiestos.store');
            Route::post('/despachos/{despacho}/emitir', [LogDespachos::class, 'emitir'])->whereNumber('despacho')->name('despachos.emitir');
            Route::get('/despachos/{despacho}/manifiesto', [LogDespachos::class, 'pdf'])->whereNumber('despacho')->name('despachos.pdf');
            Route::post('/despachos/{despacho}/salida', [LogDespachos::class, 'salida'])->whereNumber('despacho')->name('despachos.salida');
            Route::post('/despachos/{despacho}/conteo', [LogDespachos::class, 'contarSalida'])->whereNumber('despacho')->name('despachos.conteo');
            Route::get('/despachos/{despacho}/automaticos', [LogDespachos::class, 'vistaAutomaticos'])->whereNumber('despacho')->name('despachos.automaticos.vista');
            Route::post('/despachos/{despacho}/automaticos', [LogDespachos::class, 'armarAutomaticos'])->whereNumber('despacho')->name('despachos.automaticos.armar');
            Route::get('/recepciones/{numero}', [LogDespachos::class, 'recepcion'])->whereNumber('numero')->name('recepciones.show');
            Route::post('/recepciones/{numero}/recibir-todo', [LogDespachos::class, 'recibirTodo'])->whereNumber('numero')->name('recepciones.recibir-todo');
            Route::post('/recepciones/{numero}/lecturas', [LogDespachos::class, 'leerRecepcion'])->whereNumber('numero')->name('recepciones.lecturas');
            Route::post('/recepciones/{numero}/cerrar', [LogDespachos::class, 'cerrarRecepcion'])->whereNumber('numero')->name('recepciones.cerrar');
            Route::post('/recepciones/{numero}/conteo', [LogDespachos::class, 'contarLlegada'])->whereNumber('numero')->name('recepciones.conteo');
            Route::post('/recepciones/{numero}/muestra/verificar', [LogDespachos::class, 'verificarMuestra'])->whereNumber('numero')->name('recepciones.muestra.verificar');
            Route::post('/recepciones/{numero}/muestra/cerrar', [LogDespachos::class, 'cerrarMuestra'])->whereNumber('numero')->name('recepciones.muestra.cerrar');
            Route::post('/recepciones/{numero}/estantes', [LogDespachos::class, 'estantes'])->whereNumber('numero')->name('recepciones.estantes');
            // LOG-04 Rutas de entrega
            Route::get('/rutas', [LogRutas::class, 'index'])->name('rutas.index');
            Route::get('/rutas/planificacion', [LogRutas::class, 'planificacion'])->name('rutas.planificacion');
            Route::post('/rutas/optimizar', [LogRutas::class, 'optimizar'])->name('rutas.optimizar');
            Route::post('/rutas/publicar', [LogRutas::class, 'publicar'])->name('rutas.publicar');
            Route::post('/rutas/{ruta}/reoptimizar', [LogRutas::class, 'reoptimizar'])->whereNumber('ruta')->name('rutas.reoptimizar');
            Route::post('/rutas/{ruta}/bloquear', [LogRutas::class, 'bloquear'])->whereNumber('ruta')->name('rutas.bloquear');
            Route::post('/rutas/paradas/{tarea}/mover', [LogRutas::class, 'mover'])->whereNumber('tarea')->name('rutas.paradas.mover');
            Route::post('/rutas/paradas/{tarea}/posponer', [LogRutas::class, 'posponer'])->whereNumber('tarea')->name('rutas.paradas.posponer');
            // LOG-16 Inventarios
            Route::get('/inventarios', [LogInventarios::class, 'index'])->name('inventarios.index');
            Route::post('/inventarios', [LogInventarios::class, 'store'])->name('inventarios.store');
            Route::get('/inventarios/{inventario}', [LogInventarios::class, 'show'])->whereNumber('inventario')->name('inventarios.show');
            Route::post('/inventarios/{inventario}/lecturas', [LogInventarios::class, 'leer'])->whereNumber('inventario')->name('inventarios.lecturas');
            Route::get('/inventarios/{inventario}/items', [LogInventarios::class, 'items'])->whereNumber('inventario')->name('inventarios.items');
            Route::post('/inventarios/{inventario}/corregir-ubicacion', [LogInventarios::class, 'corregirUbicacion'])->whereNumber('inventario')->name('inventarios.corregir-ubicacion');
            Route::post('/inventarios/{inventario}/excepciones', [LogInventarios::class, 'excepciones'])->whereNumber('inventario')->name('inventarios.excepciones');
            Route::post('/inventarios/{inventario}/cerrar', [LogInventarios::class, 'cerrar'])->whereNumber('inventario')->name('inventarios.cerrar');
            Route::post('/inventarios/{inventario}/anular', [LogInventarios::class, 'anular'])->whereNumber('inventario')->name('inventarios.anular');
            Route::get('/inventarios/{inventario}/excel', [LogInventarios::class, 'excel'])->whereNumber('inventario')->name('inventarios.excel');
            // LOG-12 Búsqueda y detalle interno de guía, LOG-13 Cambios del destinatario
            Route::get('/guias/buscar', [LogGuias::class, 'buscar'])->name('guias.buscar');
            Route::get('/guias/{guia}', [LogGuias::class, 'show'])->name('guias.show');
            Route::get('/guias/{guia}/evidencia', [LogGuias::class, 'evidencia'])->name('guias.evidencia');
            Route::post('/guias/{guia}/rotulos', [LogGuias::class, 'rotulos'])->name('guias.rotulos');
            Route::post('/guias/{guia}/eventos', [LogGuias::class, 'evento'])->name('guias.eventos.store');
            Route::post('/guias/{guia}/eventos/{evento}/anular', [LogGuias::class, 'anularEvento'])->whereUuid('evento')->name('guias.eventos.anular');
            Route::post('/guias/{guia}/anular', [LogGuias::class, 'anular'])->name('guias.anular');
            Route::get('/cambios', [LogGuias::class, 'cambios'])->name('cambios.index');
            Route::post('/cambios/{cambio}/aprobar', [LogGuias::class, 'aprobarCambio'])->whereNumber('cambio')->name('cambios.aprobar');
            Route::post('/cambios/{cambio}/rechazar', [LogGuias::class, 'rechazarCambio'])->whereNumber('cambio')->name('cambios.rechazar');
            // LOG-14 Devoluciones y custodia
            Route::get('/devoluciones', [LogDevoluciones::class, 'index'])->name('devoluciones.index');
            Route::post('/devoluciones/guias/{guia}/iniciar', [LogDevoluciones::class, 'iniciar'])->whereUuid('guia')->name('devoluciones.iniciar');
            Route::post('/devoluciones/custodia', [LogDevoluciones::class, 'custodia'])->name('devoluciones.custodia.store');
            Route::post('/devoluciones/custodia/{custodia}/extender', [LogDevoluciones::class, 'extender'])->whereNumber('custodia')->name('devoluciones.custodia.extender');
            Route::post('/devoluciones/custodia/{custodia}/retiro', [LogDevoluciones::class, 'retiro'])->whereNumber('custodia')->name('devoluciones.custodia.retiro');
            Route::post('/devoluciones/custodia/{custodia}/cerrar', [LogDevoluciones::class, 'cerrar'])->whereNumber('custodia')->name('devoluciones.custodia.cerrar');
            // LOG-15 Incidencias y reclamos (tablero kanban)
            Route::get('/reclamos/tablero', [LogReclamos::class, 'tablero'])->name('reclamos.tablero');
            Route::get('/reclamos/{reclamo}', [LogReclamos::class, 'show'])->whereNumber('reclamo')->name('reclamos.show');
            // LOG-07 Re-peso y ajuste
            Route::post('/repeso/lectura', [LogRePeso::class, 'leer'])->name('repeso.lectura');
            Route::post('/repeso/calcular', [LogRePeso::class, 'calcular'])->name('repeso.calcular');
            Route::post('/repeso/ajustes', [LogRePeso::class, 'ajustar'])->name('repeso.ajustes');
            // LOG-11 Red de hubs y tramos
            Route::get('/red', [LogRed::class, 'mapa'])->name('red.mapa');
            Route::get('/red/simular', [LogRed::class, 'simular'])->name('red.simular');
            Route::get('/red/tramos', [LogRed::class, 'tramos'])->name('red.tramos.index');
            Route::post('/red/tramos', [LogRed::class, 'crearTramo'])->name('red.tramos.store');
            Route::patch('/red/tramos/{itinerario}', [LogRed::class, 'editarTramo'])->whereNumber('itinerario')->name('red.tramos.update');
            Route::post('/red/tramos/{itinerario}/desactivar', [LogRed::class, 'desactivarTramo'])->whereNumber('itinerario')->name('red.tramos.desactivar');
            Route::get('/red/transportistas', [LogRed::class, 'transportistas'])->name('red.transportistas.index');
            Route::post('/red/transportistas', [LogRed::class, 'crearTransportista'])->name('red.transportistas.store');
            Route::patch('/red/transportistas/{transportista}', [LogRed::class, 'editarTransportista'])->whereNumber('transportista')->name('red.transportistas.update');
            // LOG-23 Envíos de otras empresas (convenios)
            Route::get('/convenios', [LogConvenio::class, 'index'])->name('convenios.index');
            Route::post('/convenios/{convenio}/aprobar', [LogConvenio::class, 'aprobar'])->whereNumber('convenio')->name('convenios.aprobar');
            Route::post('/convenios/{convenio}/estado', [LogConvenio::class, 'estado'])->whereNumber('convenio')->name('convenios.estado');
            Route::get('/convenios/envios', [LogConvenio::class, 'envios'])->name('convenios.envios.index');
            Route::post('/convenios/envios/{envio}/aceptar', [LogConvenio::class, 'aceptar'])->whereNumber('envio')->name('convenios.envios.aceptar');
            Route::post('/convenios/envios/{envio}/rechazar', [LogConvenio::class, 'rechazar'])->whereNumber('envio')->name('convenios.envios.rechazar');
            Route::get('/red/transportistas/{transportista}/interlinea', [LogInterlinea::class, 'show'])->whereNumber('transportista')->name('red.transportistas.interlinea');
            Route::post('/red/transportistas/{transportista}/interlinea', [LogInterlinea::class, 'solicitar'])->whereNumber('transportista')->name('red.transportistas.interlinea.solicitar');
        });

        // StageCLI · portal del cliente (rol `cliente`, permiso cli.portal): el cliente sale del usuario
        // autenticado (EnsureClienteCli), nunca del pedido.
        Route::middleware(EnsureClienteCli::class)->prefix('cli')->name('cli.')->group(function () {
            Route::get('/me', [CliAcceso::class, 'me'])->name('me');
            Route::post('/logout', [CliAcceso::class, 'logout'])->name('logout');
            Route::get('/catalogos', [CliCatalogo::class, 'index'])->name('catalogos');
            Route::get('/zonas/ubicar', [CliCatalogo::class, 'ubicar'])->name('zonas.ubicar');
            Route::post('/cotizar', CliCotizador::class)->name('cotizar');

            // CLI-05/09 Pre-guía, pago QR, etiquetas y guía electrónica
            Route::get('/recojo/opciones', [CliEnvio::class, 'opcionesRecojo'])->name('recojo.opciones');
            Route::post('/envios/validar', [CliEnvio::class, 'validar'])->name('envios.validar');
            Route::post('/envios', [CliEnvio::class, 'crear'])->middleware('idempotent')->name('envios.store');
            Route::get('/envios/{guia}/qr', [CliEnvio::class, 'qr'])->name('envios.qr');
            Route::post('/envios/{guia}/qr', [CliEnvio::class, 'nuevoQr'])->name('envios.qr.nuevo');
            Route::get('/envios/{guia}/etiquetas', [CliEnvio::class, 'etiquetas'])->name('envios.etiquetas');
            Route::get('/envios/{guia}/guia-electronica', [CliEnvio::class, 'guiaElectronica'])->name('envios.guia-electronica');
            Route::post('/pagos-qr/{codigo}/simular-pago', [CliEnvio::class, 'simularPago'])->name('pagos-qr.simular');

            // CLI-03/11/12 Inicio, mis envíos y detalle
            Route::get('/inicio', [CliMisEnvios::class, 'inicio'])->name('inicio');
            Route::get('/envios', [CliMisEnvios::class, 'index'])->name('envios.index');
            Route::get('/envios/exportar', [CliMisEnvios::class, 'exportar'])->name('envios.exportar');
            Route::get('/envios/{guia}', [CliMisEnvios::class, 'show'])->name('envios.show');
            Route::get('/envios/{guia}/constancia', [CliMisEnvios::class, 'constancia'])->name('envios.constancia');
            Route::post('/envios/{guia}/anular', [CliMisEnvios::class, 'anular'])->name('envios.anular');
            Route::post('/envios/{guia}/duplicar', [CliMisEnvios::class, 'duplicar'])->name('envios.duplicar');

            // CLI-10 Mis recojos
            Route::get('/recojos', [CliRecojos::class, 'index'])->name('recojos.index');
            Route::patch('/recojos/{recojo}', [CliRecojos::class, 'update'])->whereNumber('recojo')->name('recojos.update');
            Route::post('/recojos/{recojo}/cancelar', [CliRecojos::class, 'cancelar'])->whereNumber('recojo')->name('recojos.cancelar');
            Route::post('/recojos/{recojo}/horario-especial', [CliRecojos::class, 'horarioEspecial'])->whereNumber('recojo')->name('recojos.horario-especial');
            Route::post('/recojos/{recojo}/reprogramar', [CliRecojos::class, 'reprogramar'])->whereNumber('recojo')->name('recojos.reprogramar');

            // CLI-15 Pagos, facturas y estado de cuenta
            Route::get('/pagos', [CliCuenta::class, 'pagos'])->name('pagos.index');
            Route::get('/facturas', [CliCuenta::class, 'facturas'])->name('facturas.index');
            Route::post('/facturas/verificar-nit', [CliCuenta::class, 'verificarNit'])->middleware('throttle:20,1')->name('facturas.verificar-nit');
            Route::get('/facturas/{factura}/pdf', [CliCuenta::class, 'facturaPdf'])->whereNumber('factura')->name('facturas.pdf');
            Route::get('/estado-cuenta', [CliCuenta::class, 'estado'])->name('estado-cuenta');
            Route::get('/saldo-a-favor', [CliCuenta::class, 'saldoFavor'])->name('saldo-a-favor');
            Route::post('/estado-cuenta/qr', [CliCuenta::class, 'pagarSaldo'])->name('estado-cuenta.qr.nuevo');
            Route::get('/estado-cuenta/qr', [CliCuenta::class, 'qrSaldo'])->name('estado-cuenta.qr');
            Route::get('/cupones', [CliCupon::class, 'index'])->name('cupones.index');
            Route::post('/cupones/validar', [CliCupon::class, 'validar'])->name('cupones.validar');

            // CLI-18 Perfil, usuarios, notificaciones y sesiones
            Route::get('/perfil', [CliPerfil::class, 'show'])->name('perfil.show');
            Route::patch('/perfil', [CliPerfil::class, 'update'])->name('perfil.update');
            Route::post('/perfil/celular', [CliPerfil::class, 'celular'])->middleware('throttle:10,1')->name('perfil.celular');
            Route::post('/perfil/celular/verificar', [CliPerfil::class, 'verificarCelular'])->middleware('throttle:10,1')->name('perfil.celular.verificar');
            Route::get('/usuarios', [CliPerfil::class, 'usuarios'])->name('usuarios.index');
            Route::post('/usuarios', [CliPerfil::class, 'crearUsuario'])->name('usuarios.store');
            Route::patch('/usuarios/{usuario}', [CliPerfil::class, 'editarUsuario'])->whereNumber('usuario')->name('usuarios.update');
            Route::get('/notificaciones', [CliPerfil::class, 'notificaciones'])->name('notificaciones.show');
            Route::put('/notificaciones', [CliPerfil::class, 'guardarNotificaciones'])->name('notificaciones.update');
            Route::get('/sesiones', [CliPerfil::class, 'sesiones'])->name('sesiones.index');
            Route::post('/sesiones/cerrar-otras', [CliPerfil::class, 'cerrarOtras'])->name('sesiones.cerrar-otras');
            Route::delete('/sesiones/{sesion}', [CliPerfil::class, 'cerrarSesion'])->whereNumber('sesion')->name('sesiones.destroy');
            Route::get('/integraciones', [CliIntegraciones::class, 'show'])->name('integraciones.show');
            Route::post('/integraciones/api-keys', [CliIntegraciones::class, 'crearKey'])->name('integraciones.api-keys.store');
            Route::delete('/integraciones/api-keys/{key}', [CliIntegraciones::class, 'revocarKey'])->whereNumber('key')->name('integraciones.api-keys.destroy');
            Route::put('/integraciones/webhook', [CliIntegraciones::class, 'webhook'])->name('integraciones.webhook');
            Route::post('/integraciones/webhook/probar', [CliIntegraciones::class, 'probarWebhook'])->name('integraciones.webhook.probar');

            // CLI-13 Carga masiva desde Excel
            Route::get('/cargas-masivas/plantilla', [CliCargaMasiva::class, 'plantilla'])->name('cargas-masivas.plantilla');
            Route::get('/cargas-masivas', [CliCargaMasiva::class, 'index'])->name('cargas-masivas.index');
            Route::post('/cargas-masivas', [CliCargaMasiva::class, 'store'])->middleware('throttle:20,1')->name('cargas-masivas.store');
            Route::get('/cargas-masivas/{carga}', [CliCargaMasiva::class, 'show'])->whereNumber('carga')->name('cargas-masivas.show');
            Route::patch('/cargas-masivas/{carga}', [CliCargaMasiva::class, 'update'])->whereNumber('carga')->name('cargas-masivas.update');
            Route::delete('/cargas-masivas/{carga}', [CliCargaMasiva::class, 'destroy'])->whereNumber('carga')->name('cargas-masivas.destroy');
            Route::patch('/cargas-masivas/{carga}/filas/{fila}', [CliCargaMasiva::class, 'corregirFila'])->whereNumber(['carga', 'fila'])->name('cargas-masivas.filas.update');
            Route::delete('/cargas-masivas/{carga}/filas/{fila}', [CliCargaMasiva::class, 'quitarFila'])->whereNumber(['carga', 'fila'])->name('cargas-masivas.filas.destroy');
            Route::post('/cargas-masivas/{carga}/confirmar', [CliCargaMasiva::class, 'confirmar'])->whereNumber('carga')->name('cargas-masivas.confirmar');
            Route::get('/cargas-masivas/{carga}/etiquetas', [CliCargaMasiva::class, 'etiquetas'])->whereNumber('carga')->name('cargas-masivas.etiquetas');
            Route::post('/cargas-masivas/{carga}/qr', [CliCargaMasiva::class, 'nuevoQr'])->whereNumber('carga')->name('cargas-masivas.qr.nuevo');
            Route::get('/cargas-masivas/{carga}/qr', [CliCargaMasiva::class, 'qr'])->whereNumber('carga')->name('cargas-masivas.qr');

            // CLI-16 Reclamos
            Route::get('/reclamos', [CliReclamos::class, 'index'])->name('reclamos.index');
            Route::post('/reclamos', [CliReclamos::class, 'store'])->name('reclamos.store');
            Route::get('/reclamos/{reclamo}', [CliReclamos::class, 'show'])->whereNumber('reclamo')->name('reclamos.show');
            Route::post('/reclamos/{reclamo}/mensajes', [CliReclamos::class, 'mensaje'])->whereNumber('reclamo')->name('reclamos.mensajes');
            Route::get('/reclamos/{reclamo}/adjuntos/{documento}', [CliReclamos::class, 'adjunto'])->whereNumber(['reclamo', 'documento'])->name('reclamos.adjunto');

            // CLI-17 Devoluciones
            Route::get('/envios/{guia}/devolucion', [CliDevolucion::class, 'show'])->name('envios.devolucion.show');
            Route::post('/envios/{guia}/devolucion', [CliDevolucion::class, 'store'])->name('envios.devolucion.store');
            Route::post('/envios/{guia}/enviar-enlace', [CliDevolucion::class, 'enviarEnlace'])->name('envios.enviar-enlace');

            // Alta de servicio (mockup)
            Route::get('/servicios', [CliServicios::class, 'index'])->name('servicios.index');
            Route::get('/servicios/solicitudes', [CliServicios::class, 'solicitudes'])->name('servicios.solicitudes.index');
            Route::post('/servicios/solicitudes', [CliServicios::class, 'solicitar'])->name('servicios.solicitudes.store');

            // CLI-14 Libreta
            // Mi casillero (StageBOX)
            Route::get('/casillero', [CliCasillero::class, 'show'])->name('casillero.show');
            Route::post('/casillero', [CliCasillero::class, 'abrir'])->name('casillero.abrir');
            Route::get('/casillero/prealertas', [CliCasillero::class, 'prealertas'])->name('casillero.prealertas.index');
            Route::post('/casillero/prealertas', [CliCasillero::class, 'prealertar'])->name('casillero.prealertas.store');
            Route::post('/casillero/prealertas/{prealerta}', [CliCasillero::class, 'editar'])->whereNumber('prealerta')->name('casillero.prealertas.update');
            Route::delete('/casillero/prealertas/{prealerta}', [CliCasillero::class, 'anular'])->whereNumber('prealerta')->name('casillero.prealertas.destroy');
            Route::get('/casillero/paquetes', [CliPaqueteBox::class, 'index'])->name('casillero.paquetes.index');
            Route::get('/casillero/paquetes/{paquete}', [CliPaqueteBox::class, 'show'])->whereNumber('paquete')->name('casillero.paquetes.show');
            Route::get('/casillero/paquetes/{paquete}/foto', [CliPaqueteBox::class, 'foto'])->whereNumber('paquete')->name('casillero.paquetes.foto');
            Route::post('/casillero/paquetes/{paquete}/pagar', [CliPaqueteBox::class, 'pagar'])->whereNumber('paquete')->name('casillero.paquetes.pagar');
            Route::get('/casillero/paquetes/{paquete}/qr', [CliPaqueteBox::class, 'qr'])->whereNumber('paquete')->name('casillero.paquetes.qr');
            Route::post('/casillero/paquetes/{paquete}/interior', [CliPaqueteBox::class, 'enviarInterior'])->whereNumber('paquete')->name('casillero.paquetes.interior');
            Route::get('/casillero/interior', [CliPaqueteBox::class, 'opcionesInterior'])->name('casillero.interior');
            Route::post('/casillero/cotizar', [CliPaqueteBox::class, 'cotizar'])->name('casillero.cotizar');
            Route::get('/direcciones', [CliLibreta::class, 'direcciones'])->name('direcciones.index');
            Route::post('/direcciones', [CliLibreta::class, 'crearDireccion'])->name('direcciones.store');
            Route::patch('/direcciones/{direccion}', [CliLibreta::class, 'editarDireccion'])->whereNumber('direccion')->name('direcciones.update');
            Route::delete('/direcciones/{direccion}', [CliLibreta::class, 'eliminarDireccion'])->whereNumber('direccion')->name('direcciones.destroy');
            Route::post('/direcciones/{direccion}/adjuntos', [CliLibreta::class, 'adjuntos'])->whereNumber('direccion')->name('direcciones.adjuntos');
            Route::get('/direcciones/{direccion}/{tipo}', [CliLibreta::class, 'adjunto'])->whereNumber('direccion')->whereIn('tipo', ['foto', 'audio'])->name('direcciones.adjunto');
            Route::get('/destinatarios', [CliLibreta::class, 'destinatarios'])->name('destinatarios.index');
            Route::post('/destinatarios', [CliLibreta::class, 'crearDestinatario'])->name('destinatarios.store');
            Route::get('/destinatarios/{destinatario}', [CliLibreta::class, 'destinatario'])->whereNumber('destinatario')->name('destinatarios.show');
            Route::patch('/destinatarios/{destinatario}', [CliLibreta::class, 'editarDestinatario'])->whereNumber('destinatario')->name('destinatarios.update');
            Route::delete('/destinatarios/{destinatario}', [CliLibreta::class, 'eliminarDestinatario'])->whereNumber('destinatario')->name('destinatarios.destroy');
            Route::post('/destinatarios/{destinatario}/direcciones', [CliLibreta::class, 'crearDireccionDestinatario'])->whereNumber('destinatario')->name('destinatarios.direcciones.store');
        });

        // StageADMIN · ADM-13 Facturación ERPbo (admin, cajero).
        Route::prefix('facturas')->name('facturas.')->group(function () {
            Route::get('/', [StageAdminFactura::class, 'index'])->name('index');
            Route::get('/{factura}', [StageAdminFactura::class, 'show'])->whereNumber('factura')->name('show');
            Route::patch('/{factura}', [StageAdminFactura::class, 'update'])->whereNumber('factura')->name('update');
            Route::post('/{factura}/reintentar', [StageAdminFactura::class, 'reintentar'])->whereNumber('factura')->name('reintentar');
            Route::post('/{factura}/anular', [StageAdminFactura::class, 'anular'])->whereNumber('factura')->name('anular');
            Route::post('/{factura}/revertir-anulacion', [StageAdminFactura::class, 'revertirAnulacion'])->whereNumber('factura')->name('revertir-anulacion');
            Route::post('/{factura}/contingencia', [StageAdminFactura::class, 'registrarContingencia'])->whereNumber('factura')->name('contingencia.store');
            Route::delete('/{factura}/contingencia', [StageAdminFactura::class, 'quitarContingencia'])->whereNumber('factura')->name('contingencia.destroy');
            Route::get('/cafc', [StageAdminFactura::class, 'talonariosCafc'])->name('cafc');
            Route::get('/motivos-anulacion', [StageAdminFactura::class, 'motivos'])->name('motivos');
            Route::post('/verificar-nit', [StageAdminFactura::class, 'verificarNit'])->middleware('throttle:30,1')->name('verificar-nit');
            Route::get('/{factura}/pdf', [StageAdminFactura::class, 'pdf'])->whereNumber('factura')->name('pdf');
        });

        // StageADMIN · ADM-12 Cuentas corrientes y cortes (admin, cajero).
        Route::prefix('cuentas-corrientes')->name('cuentas-corrientes.')->group(function () {
            Route::get('/', [StageAdminCuentaCorriente::class, 'index'])->name('index');
            Route::get('/cortes', [StageAdminCuentaCorriente::class, 'cortes'])->name('cortes');
            Route::get('/cortes/previsualizar', [StageAdminCuentaCorriente::class, 'previsualizarCorte'])->name('cortes.previsualizar');
            Route::post('/cortes', [StageAdminCuentaCorriente::class, 'generarCortes'])->name('cortes.generar');
            Route::get('/{cliente}', [StageAdminCuentaCorriente::class, 'show'])->whereNumber('cliente')->name('show');
            Route::post('/{cliente}/abonos', [StageAdminCuentaCorriente::class, 'abonar'])->whereNumber('cliente')->name('abonos');
            Route::post('/{cliente}/ajustes', [StageAdminCuentaCorriente::class, 'ajustar'])->whereNumber('cliente')->name('ajustes');
            Route::post('/{cliente}/compensaciones', [StageAdminCuentaCorriente::class, 'compensar'])->whereNumber('cliente')->name('compensaciones');
        });

        // StageADMIN · ADM-14 Liquidaciones COD (admin, cajero).
        Route::prefix('liquidaciones-cod')->name('liquidaciones-cod.')->group(function () {
            Route::get('/', [StageAdminLiquidacionCod::class, 'index'])->name('index');
            Route::get('/pendientes', [StageAdminLiquidacionCod::class, 'pendientes'])->name('pendientes');
            Route::post('/', [StageAdminLiquidacionCod::class, 'store'])->name('store');
            Route::post('/lote', [StageAdminLiquidacionCod::class, 'lote'])->name('lote');
            Route::get('/{liquidacion}', [StageAdminLiquidacionCod::class, 'show'])->whereNumber('liquidacion')->name('show');
            Route::delete('/{liquidacion}', [StageAdminLiquidacionCod::class, 'destroy'])->whereNumber('liquidacion')->name('destroy');
            Route::post('/{liquidacion}/aprobar', [StageAdminLiquidacionCod::class, 'aprobar'])->whereNumber('liquidacion')->name('aprobar');
            Route::post('/{liquidacion}/pagar', [StageAdminLiquidacionCod::class, 'pagar'])->whereNumber('liquidacion')->name('pagar');
        });

        // StageADMIN · ADM-11 Caja y arqueos (admin, cajero).
        Route::prefix('caja')->name('caja.')->group(function () {
            Route::get('/dia', [StageAdminCaja::class, 'dia'])->name('dia');
            Route::get('/bandeja', [StageAdminCaja::class, 'bandeja'])->name('bandeja');
            Route::post('/jornadas/{jornada}/arquear', [StageAdminCaja::class, 'arquearJornada'])->whereNumber('jornada')->name('jornadas.arquear');
            Route::post('/arqueos/{arqueo}/confirmar', [StageAdminCaja::class, 'confirmarArqueo'])->whereNumber('arqueo')->name('arqueos.confirmar');
            Route::post('/pagos/{pago}/conciliar', [StageAdminCaja::class, 'conciliarPago'])->whereNumber('pago')->name('pagos.conciliar');
        });

        // StageADMIN · ADM-20/21 Mostrador: atención al público en la sucursal (no solo admin).
        Route::prefix('mostrador')->name('mostrador.')->group(function () {
            Route::get('/catalogo', [StageAdminMostrador::class, 'catalogo'])->name('catalogo');
            Route::get('/clientes', [StageAdminMostrador::class, 'buscarClientes'])->name('clientes.buscar');
            Route::post('/clientes', [StageAdminMostrador::class, 'altaCliente'])->name('clientes.alta');
            Route::get('/clientes/{cliente}/destinatarios', [StageAdminMostrador::class, 'destinatarios'])->whereNumber('cliente')->name('clientes.destinatarios');
            Route::get('/clientes/{cliente}/saldo-a-favor', [StageAdminMostrador::class, 'saldoFavor'])->whereNumber('cliente')->name('clientes.saldo-a-favor');
            Route::post('/clientes/{cliente}/saldo-a-favor/devolucion', [StageAdminMostrador::class, 'devolverSaldo'])->whereNumber('cliente')->name('clientes.saldo-a-favor.devolucion');
            Route::post('/cotizar', [StageAdminMostrador::class, 'cotizar'])->name('cotizar');
            Route::post('/admisiones', [StageAdminMostrador::class, 'admitir'])->name('admitir');
            Route::post('/cupones/venta', [StageAdminMostrador::class, 'venderCupon'])->name('cupones.venta');
            Route::get('/caja', [StageAdminMostrador::class, 'caja'])->name('caja');
            Route::post('/caja/cerrar', [StageAdminMostrador::class, 'cerrarCaja'])->name('caja.cerrar');
            Route::get('/retiros', [StageAdminMostrador::class, 'retiros'])->name('retiros');
            Route::post('/retiros/{guia}/entregar', [StageAdminMostrador::class, 'entregar'])->name('retiros.entregar');
        });

        // Bandeja de excepciones (LOG-02): lo que detecta el motor de ADM-16 + lo registrado a mano.
        Route::prefix('excepciones')->name('excepciones.')->group(function () {
            Route::get('/', [StageAdminExcepcion::class, 'index'])->name('index');
            Route::post('/', [StageAdminExcepcion::class, 'store'])->name('store');
            Route::get('/{excepcion}', [StageAdminExcepcion::class, 'show'])->whereNumber('excepcion')->name('show');
            Route::patch('/{excepcion}', [StageAdminExcepcion::class, 'update'])->whereNumber('excepcion')->name('update');
            Route::post('/{excepcion}/notas', [StageAdminExcepcion::class, 'nota'])->whereNumber('excepcion')->name('notas.store');
            Route::post('/{excepcion}/resolver', [StageAdminExcepcion::class, 'resolver'])->whereNumber('excepcion')->name('resolver');
        });

        // StageADMIN (panel de la empresa, solo API para las apps React/Android) -- ADM-02/03/04.
        Route::prefix('admin')->name('admin.')->group(function () {
            // ADM-26 Talonarios y agencias
            Route::get('/talonarios', [StageAdminTalonario::class, 'index'])->name('talonarios.index');
            Route::get('/talonarios/propuesta', [StageAdminTalonario::class, 'propuesta'])->name('talonarios.propuesta');
            Route::get('/talonarios/indicador', [StageAdminTalonario::class, 'indicador'])->name('talonarios.indicador');
            Route::post('/talonarios', [StageAdminTalonario::class, 'store'])->name('talonarios.store');
            Route::get('/talonarios/{talonario}', [StageAdminTalonario::class, 'show'])->whereNumber('talonario')->name('talonarios.show');
            Route::get('/talonarios/{talonario}/pdf', [StageAdminTalonario::class, 'pdf'])->whereNumber('talonario')->name('talonarios.pdf');
            Route::post('/talonarios/{talonario}/anular', [StageAdminTalonario::class, 'anular'])->whereNumber('talonario')->name('talonarios.anular');
            Route::get('/agencias', [StageAdminTalonario::class, 'agencias'])->name('agencias.index');
            Route::get('/agencias/reporte', [StageAdminTalonario::class, 'reporte'])->name('agencias.reporte');
            Route::post('/agencias/{sucursal}/comisiones', [StageAdminTalonario::class, 'comision'])->whereNumber('sucursal')->name('agencias.comisiones.store');
            // ADM-27 Stickers prenumerados
            Route::get('/stickers/lotes', [StageAdminSticker::class, 'lotes'])->name('stickers.lotes.index');
            Route::get('/stickers/lotes/propuesta', [StageAdminSticker::class, 'propuesta'])->name('stickers.lotes.propuesta');
            Route::post('/stickers/lotes', [StageAdminSticker::class, 'crearLote'])->name('stickers.lotes.store');
            Route::get('/stickers/lotes/{lote}', [StageAdminSticker::class, 'lote'])->whereNumber('lote')->name('stickers.lotes.show');
            Route::get('/stickers/lotes/{lote}/archivo', [StageAdminSticker::class, 'archivo'])->whereNumber('lote')->name('stickers.lotes.archivo');
            Route::get('/stickers/lotes/{lote}/vista-previa', [StageAdminSticker::class, 'vistaPrevia'])->whereNumber('lote')->name('stickers.lotes.vista-previa');
            Route::get('/stickers/lotes/{lote}/nucleos', [StageAdminSticker::class, 'nucleos'])->whereNumber('lote')->name('stickers.lotes.nucleos');
            Route::post('/stickers/lotes/{lote}/enviar', [StageAdminSticker::class, 'enviar'])->whereNumber('lote')->name('stickers.lotes.enviar');
            Route::post('/stickers/lotes/{lote}/recibir', [StageAdminSticker::class, 'recibir'])->whereNumber('lote')->name('stickers.lotes.recibir');
            Route::post('/stickers/lotes/{lote}/anular', [StageAdminSticker::class, 'anular'])->whereNumber('lote')->name('stickers.lotes.anular');
            Route::get('/stickers/rollos', [StageAdminSticker::class, 'rollos'])->name('stickers.rollos.index');
            Route::post('/stickers/rollos/{rollo}/asignar', [StageAdminSticker::class, 'asignar'])->whereNumber('rollo')->name('stickers.rollos.asignar');
            Route::post('/stickers/rollos/{rollo}/devolver', [StageAdminSticker::class, 'devolver'])->whereNumber('rollo')->name('stickers.rollos.devolver');
            Route::post('/stickers/rollos/{rollo}/perdido', [StageAdminSticker::class, 'perdido'])->whereNumber('rollo')->name('stickers.rollos.perdido');
            Route::get('/stickers/consumo', [StageAdminSticker::class, 'consumo'])->name('stickers.consumo');
            // ADM-28 Activos
            Route::get('/activos', [StageAdminActivo::class, 'index'])->name('activos.index');
            Route::post('/activos', [StageAdminActivo::class, 'store'])->name('activos.store');
            Route::get('/activos/indicador', [StageAdminActivo::class, 'indicador'])->name('activos.indicador');
            Route::get('/activos/solicitudes', [StageAdminActivo::class, 'solicitudes'])->name('activos.solicitudes');
            Route::get('/activos/{activo}', [StageAdminActivo::class, 'show'])->whereNumber('activo')->name('activos.show');
            Route::patch('/activos/{activo}', [StageAdminActivo::class, 'update'])->whereNumber('activo')->name('activos.update');
            Route::post('/activos/{activo}/asignar', [StageAdminActivo::class, 'asignar'])->whereNumber('activo')->name('activos.asignar');
            Route::post('/activos/{activo}/devolver', [StageAdminActivo::class, 'devolver'])->whereNumber('activo')->name('activos.devolver');
            Route::post('/activos/{activo}/reparacion', [StageAdminActivo::class, 'reparacion'])->whereNumber('activo')->name('activos.reparacion');
            Route::post('/activos/{activo}/perdida', [StageAdminActivo::class, 'perdida'])->whereNumber('activo')->name('activos.perdida');
            Route::post('/activos/{activo}/baja', [StageAdminActivo::class, 'baja'])->whereNumber('activo')->name('activos.baja');
            // ADM-24 Cupones
            Route::get('/cupones', [StageAdminCupon::class, 'index'])->name('cupones.index');
            Route::post('/cupones', [StageAdminCupon::class, 'store'])->name('cupones.store');
            Route::post('/cupones/lotes', [StageAdminCupon::class, 'lote'])->name('cupones.lotes.store');
            Route::get('/cupones/lotes/{lote}/excel', [StageAdminCupon::class, 'loteExcel'])->where('lote', '[A-Za-z0-9-]+')->name('cupones.lotes.excel');
            Route::get('/cupones/lotes/{lote}/vales', [StageAdminCupon::class, 'loteVales'])->where('lote', '[A-Za-z0-9-]+')->name('cupones.lotes.vales');
            Route::get('/cupones/{cupon}', [StageAdminCupon::class, 'show'])->whereNumber('cupon')->name('cupones.show');
            Route::post('/cupones/{cupon}/anular', [StageAdminCupon::class, 'anular'])->whereNumber('cupon')->name('cupones.anular');
            Route::post('/cupones/{cupon}/factura-venta', [StageAdminCupon::class, 'facturarVenta'])->whereNumber('cupon')->name('cupones.factura-venta');
            Route::post('/cupones/usos/{uso}/anular', [StageAdminCupon::class, 'anularUso'])->whereNumber('uso')->name('cupones.usos.anular');
            // ADM-23 Mensajes de contacto
            Route::get('/mensajes', [StageAdminMensaje::class, 'index'])->name('mensajes.index');
            Route::get('/mensajes/{mensaje}', [StageAdminMensaje::class, 'show'])->whereNumber('mensaje')->name('mensajes.show');
            Route::get('/mensajes/{mensaje}/adjunto', [StageAdminMensaje::class, 'adjunto'])->whereNumber('mensaje')->name('mensajes.adjunto');
            Route::post('/mensajes/{mensaje}/asignar', [StageAdminMensaje::class, 'asignar'])->whereNumber('mensaje')->name('mensajes.asignar');
            Route::post('/mensajes/{mensaje}/responder', [StageAdminMensaje::class, 'responder'])->whereNumber('mensaje')->name('mensajes.responder');
            Route::post('/mensajes/{mensaje}/estado', [StageAdminMensaje::class, 'estado'])->whereNumber('mensaje')->name('mensajes.estado');
            // ADM-25 Identidad de marca
            Route::get('/marca', [StageAdminMarca::class, 'show'])->name('marca.show');
            Route::patch('/marca', [StageAdminMarca::class, 'update'])->name('marca.update');
            Route::get('/marca/contraste', [StageAdminMarca::class, 'contraste'])->name('marca.contraste');
            Route::post('/marca/archivos/{tipo}', [StageAdminMarca::class, 'subir'])->name('marca.archivos');
            Route::post('/marca/publicar', [StageAdminMarca::class, 'publicar'])->name('marca.publicar');
            Route::post('/marca/restaurar', [StageAdminMarca::class, 'restaurar'])->name('marca.restaurar');
            // ADM-22 Sitio web
            Route::get('/sitio', [StageAdminSitio::class, 'show'])->name('sitio.show');
            Route::patch('/sitio', [StageAdminSitio::class, 'update'])->name('sitio.update');
            Route::post('/sitio/portada', [StageAdminSitio::class, 'portada'])->name('sitio.portada');
            Route::post('/sitio/dominio/verificar', [StageAdminSitio::class, 'verificarDominio'])->name('sitio.dominio.verificar');
            Route::get('/sitio/banners', [StageAdminSitio::class, 'banners'])->name('sitio.banners.index');
            Route::post('/sitio/banners', [StageAdminSitio::class, 'crearBanner'])->name('sitio.banners.store');
            Route::patch('/sitio/banners/{banner}', [StageAdminSitio::class, 'editarBanner'])->whereNumber('banner')->name('sitio.banners.update');
            Route::delete('/sitio/banners/{banner}', [StageAdminSitio::class, 'borrarBanner'])->whereNumber('banner')->name('sitio.banners.destroy');
            Route::get('/sitio/paginas', [StageAdminSitio::class, 'paginas'])->name('sitio.paginas.index');
            Route::post('/sitio/paginas', [StageAdminSitio::class, 'crearPagina'])->name('sitio.paginas.store');
            Route::patch('/sitio/paginas/{pagina}', [StageAdminSitio::class, 'editarPagina'])->whereNumber('pagina')->name('sitio.paginas.update');
            Route::delete('/sitio/paginas/{pagina}', [StageAdminSitio::class, 'borrarPagina'])->whereNumber('pagina')->name('sitio.paginas.destroy');
            Route::get('/sitio/preguntas', [StageAdminSitio::class, 'preguntas'])->name('sitio.preguntas.index');
            Route::post('/sitio/preguntas', [StageAdminSitio::class, 'crearPregunta'])->name('sitio.preguntas.store');
            Route::patch('/sitio/preguntas/{pregunta}', [StageAdminSitio::class, 'editarPregunta'])->whereNumber('pregunta')->name('sitio.preguntas.update');
            Route::delete('/sitio/preguntas/{pregunta}', [StageAdminSitio::class, 'borrarPregunta'])->whereNumber('pregunta')->name('sitio.preguntas.destroy');
            Route::post('/sitio/{tipo}/orden', [StageAdminSitio::class, 'ordenar'])->whereIn('tipo', ['banners', 'paginas', 'preguntas'])->name('sitio.orden');
            Route::get('/tablero', StageAdminTablero::class)->name('tablero');

            // Zonas de reparto (polígonos GeoJSON; direcciones y guías toman su zona por trigger).
            // Feriados (nacionales o departamentales): los saltan los cálculos de días hábiles.
            Route::get('/feriados', [StageAdminFeriado::class, 'index'])->name('feriados.index');
            Route::post('/feriados', [StageAdminFeriado::class, 'store'])->name('feriados.store');
            Route::post('/feriados/importar', [StageAdminFeriado::class, 'importar'])->name('feriados.importar');
            Route::patch('/feriados/{feriado}', [StageAdminFeriado::class, 'update'])->whereNumber('feriado')->name('feriados.update');
            Route::delete('/feriados/{feriado}', [StageAdminFeriado::class, 'destroy'])->whereNumber('feriado')->name('feriados.destroy');
            Route::get('/zonas', [StageAdminZonaReparto::class, 'index'])->name('zonas.index');
            Route::get('/zonas/ubicar', [StageAdminZonaReparto::class, 'ubicar'])->name('zonas.ubicar');
            Route::post('/zonas', [StageAdminZonaReparto::class, 'store'])->name('zonas.store');
            Route::get('/zonas/{zona}', [StageAdminZonaReparto::class, 'show'])->whereNumber('zona')->name('zonas.show');
            Route::patch('/zonas/{zona}', [StageAdminZonaReparto::class, 'update'])->whereNumber('zona')->name('zonas.update');

            // ADM-17 Reportes: catálogo, vista previa, exportar (xlsx/pdf) y envíos programados por correo.
            Route::get('/reportes', [StageAdminReporte::class, 'catalogo'])->name('reportes.catalogo');
            Route::get('/reportes/programados', [StageAdminReporte::class, 'programados'])->name('reportes.programados.index');
            Route::post('/reportes/programados', [StageAdminReporte::class, 'guardarProgramado'])->name('reportes.programados.store');
            Route::patch('/reportes/programados/{programado}', [StageAdminReporte::class, 'guardarProgramado'])->whereNumber('programado')->name('reportes.programados.update');
            Route::delete('/reportes/programados/{programado}', [StageAdminReporte::class, 'eliminarProgramado'])->whereNumber('programado')->name('reportes.programados.destroy');
            Route::post('/reportes/programados/{programado}/enviar', [StageAdminReporte::class, 'enviarAhora'])->whereNumber('programado')->name('reportes.programados.enviar');
            Route::get('/reportes/{clave}', [StageAdminReporte::class, 'vistaPrevia'])->where('clave', '[a-z-]+')->name('reportes.vista-previa');
            Route::get('/reportes/{clave}/exportar', [StageAdminReporte::class, 'exportar'])->where('clave', '[a-z-]+')->name('reportes.exportar');
            Route::get('/empresa', [StageAdminEmpresa::class, 'show'])->name('empresa.show');
            Route::patch('/empresa', [StageAdminEmpresa::class, 'update'])->name('empresa.update');
            Route::post('/empresa/logo', [StageAdminEmpresa::class, 'subirLogo'])->name('empresa.logo');
            Route::delete('/empresa/logo', [StageAdminEmpresa::class, 'quitarLogo'])->name('empresa.logo.destroy');
            Route::get('/empresa/integraciones', [StageAdminEmpresa::class, 'integraciones'])->name('empresa.integraciones');
            Route::post('/empresa/integraciones/{integracion}/probar', [StageAdminEmpresa::class, 'probarIntegracion'])
                ->whereIn('integracion', array_keys(ProbadorIntegraciones::INTEGRACIONES))->name('empresa.integraciones.probar');
            Route::get('/empresa/integraciones/qr', [StageAdminPasarelaQr::class, 'show'])->name('empresa.integraciones.qr.show');
            Route::put('/empresa/integraciones/qr', [StageAdminPasarelaQr::class, 'update'])->name('empresa.integraciones.qr.update');
            Route::delete('/empresa/integraciones/qr', [StageAdminPasarelaQr::class, 'destroy'])->name('empresa.integraciones.qr.destroy');
            Route::get('/empresa/integraciones/facturacion', [StageAdminFacturacionErpbo::class, 'show'])->name('empresa.integraciones.facturacion.show');
            Route::put('/empresa/integraciones/facturacion', [StageAdminFacturacionErpbo::class, 'update'])->name('empresa.integraciones.facturacion.update');
            Route::delete('/empresa/integraciones/facturacion', [StageAdminFacturacionErpbo::class, 'destroy'])->name('empresa.integraciones.facturacion.destroy');
            Route::get('/empresa/facturacion-sin', [StageAdminFacturacionSin::class, 'show'])->name('empresa.facturacion-sin.show');
            Route::put('/empresa/facturacion-sin', [StageAdminFacturacionSin::class, 'update'])->name('empresa.facturacion-sin.update');
            Route::get('/empresa/facturacion-sin/catalogos/{catalogo}', [StageAdminFacturacionSin::class, 'catalogo'])
                ->whereIn('catalogo', array_keys(ErpboCliente::CATALOGOS))->name('empresa.facturacion-sin.catalogo');
            Route::get('/empresa/facturacion-sin/cafc', [StageAdminCafc::class, 'index'])->name('empresa.facturacion-sin.cafc.index');
            Route::post('/empresa/facturacion-sin/cafc', [StageAdminCafc::class, 'store'])->name('empresa.facturacion-sin.cafc.store');
            Route::patch('/empresa/facturacion-sin/cafc/{cafc}', [StageAdminCafc::class, 'update'])->whereNumber('cafc')->name('empresa.facturacion-sin.cafc.update');
            Route::delete('/empresa/facturacion-sin/cafc/{cafc}', [StageAdminCafc::class, 'destroy'])->whereNumber('cafc')->name('empresa.facturacion-sin.cafc.destroy');

            Route::get('/sucursales', [StageAdminSucursal::class, 'index'])->name('sucursales.index');
            Route::post('/sucursales', [StageAdminSucursal::class, 'store'])->name('sucursales.store');
            Route::get('/sucursales/{sucursal}', [StageAdminSucursal::class, 'show'])->whereNumber('sucursal')->name('sucursales.show');
            Route::patch('/sucursales/{sucursal}', [StageAdminSucursal::class, 'update'])->whereNumber('sucursal')->name('sucursales.update');

            Route::get('/usuarios', [StageAdminUsuario::class, 'index'])->name('usuarios.index');
            Route::post('/usuarios', [StageAdminUsuario::class, 'store'])->name('usuarios.store');
            Route::get('/usuarios/{usuario}', [StageAdminUsuario::class, 'show'])->whereNumber('usuario')->name('usuarios.show');
            Route::patch('/usuarios/{usuario}', [StageAdminUsuario::class, 'update'])->whereNumber('usuario')->name('usuarios.update');
            Route::post('/usuarios/{usuario}/bloquear', [StageAdminUsuario::class, 'bloquear'])->whereNumber('usuario')->name('usuarios.bloquear');
            Route::post('/usuarios/{usuario}/desbloquear', [StageAdminUsuario::class, 'desbloquear'])->whereNumber('usuario')->name('usuarios.desbloquear');
            Route::post('/usuarios/{usuario}/restablecer-acceso', [StageAdminUsuario::class, 'restablecerAcceso'])->whereNumber('usuario')->name('usuarios.restablecer');

            // ADM-07/08 -- reglas en ServicioReglas, TarifarioReglas y PreciosTarifarioAction.
            Route::get('/catalogos', [StageAdminServicio::class, 'catalogos'])->name('catalogos');
            Route::get('/servicios/categorias-contenido', [StageAdminCategoria::class, 'index'])->name('servicios.categorias.index');
            Route::patch('/servicios/categorias-contenido/{categoria}', [StageAdminCategoria::class, 'update'])->name('servicios.categorias.update');
            Route::get('/servicios', [StageAdminServicio::class, 'index'])->name('servicios.index');
            Route::post('/servicios', [StageAdminServicio::class, 'store'])->name('servicios.store');
            Route::get('/servicios/{servicio}', [StageAdminServicio::class, 'show'])->whereNumber('servicio')->name('servicios.show');
            Route::patch('/servicios/{servicio}', [StageAdminServicio::class, 'update'])->whereNumber('servicio')->name('servicios.update');

            Route::get('/tarifarios', [StageAdminTarifario::class, 'index'])->name('tarifarios.index');
            Route::post('/tarifarios', [StageAdminTarifario::class, 'store'])->name('tarifarios.store');
            Route::prefix('/tarifarios/{tarifario}')->whereNumber('tarifario')->name('tarifarios.')->group(function () {
                Route::get('/', [StageAdminTarifario::class, 'show'])->name('show');
                Route::patch('/', [StageAdminTarifario::class, 'update'])->name('update');
                Route::get('/rutas/{origen}/{destino}', [StageAdminTarifario::class, 'ruta'])->whereNumber(['origen', 'destino'])->name('rutas.show');
                Route::put('/rutas/{origen}/{destino}', [StageAdminTarifario::class, 'guardarRuta'])->whereNumber(['origen', 'destino'])->name('rutas.update');
                Route::delete('/rutas/{origen}/{destino}', [StageAdminTarifario::class, 'vaciarRuta'])->whereNumber(['origen', 'destino'])->name('rutas.destroy');
                Route::post('/rutas/{origen}/{destino}/copiar', [StageAdminTarifario::class, 'copiarRuta'])->whereNumber(['origen', 'destino'])->name('rutas.copiar');
                Route::put('/tramos', [StageAdminTarifario::class, 'guardarTramos'])->name('tramos.update');
                Route::post('/simular', [StageAdminTarifario::class, 'simular'])->name('simular');
            });

            // ADM-09 Recargos (los aplica TarifaResolver) y ADM-16 Reglas de excepción/SLA (configuración).
            Route::get('/recargos', [StageAdminRecargo::class, 'index'])->name('recargos.index');
            Route::post('/recargos', [StageAdminRecargo::class, 'store'])->name('recargos.store');
            Route::get('/recargos/{recargo}', [StageAdminRecargo::class, 'show'])->whereNumber('recargo')->name('recargos.show');
            Route::patch('/recargos/{recargo}', [StageAdminRecargo::class, 'update'])->whereNumber('recargo')->name('recargos.update');
            Route::post('/recargos/{recargo}/vigencias', [StageAdminRecargo::class, 'agregarVigencia'])->whereNumber('recargo')->name('recargos.vigencias.store');

            // ADM-04 Roles y permisos (la matriz solo la edita un admin) y dispositivos de mensajeros.
            Route::get('/permisos', [StageAdminRol::class, 'permisos'])->name('permisos');
            Route::get('/roles', [StageAdminRol::class, 'index'])->name('roles.index');
            Route::post('/roles', [StageAdminRol::class, 'store'])->name('roles.store');
            Route::get('/roles/{rol}', [StageAdminRol::class, 'show'])->whereNumber('rol')->name('roles.show');
            Route::patch('/roles/{rol}', [StageAdminRol::class, 'update'])->whereNumber('rol')->name('roles.update');
            Route::delete('/roles/{rol}', [StageAdminRol::class, 'destroy'])->whereNumber('rol')->name('roles.destroy');
            Route::get('/dispositivos', [StageAdminDispositivo::class, 'index'])->name('dispositivos.index');
            Route::post('/dispositivos/{dispositivo}/aprobar', [StageAdminDispositivo::class, 'aprobar'])->whereNumber('dispositivo')->name('dispositivos.aprobar');
            Route::post('/dispositivos/{dispositivo}/revocar', [StageAdminDispositivo::class, 'revocar'])->whereNumber('dispositivo')->name('dispositivos.revocar');

            Route::get('/reglas-excepcion', [StageAdminReglaExcepcion::class, 'index'])->name('reglas-excepcion.index');
            Route::post('/reglas-excepcion', [StageAdminReglaExcepcion::class, 'store'])->name('reglas-excepcion.store');
            Route::patch('/reglas-excepcion/{regla}', [StageAdminReglaExcepcion::class, 'update'])->whereNumber('regla')->name('reglas-excepcion.update');
            Route::post('/reglas-excepcion/evaluar', [StageAdminReglaExcepcion::class, 'evaluar'])->name('reglas-excepcion.evaluar');
            Route::post('/reglas-excepcion/predeterminadas', [StageAdminReglaExcepcion::class, 'predeterminadas'])->name('reglas-excepcion.predeterminadas');
            // Puesta en marcha de la empresa (solo admin): checklist y valores por defecto.
            Route::get('/puesta-en-marcha', [StageAdminPuestaEnMarcha::class, 'show'])->name('puesta-en-marcha.show');
            Route::post('/puesta-en-marcha/aplicar', [StageAdminPuestaEnMarcha::class, 'aplicar'])->name('puesta-en-marcha.aplicar');
            // ADM-07 Tarifas de seguro por categoría.
            Route::get('/tarifas-seguro', [StageAdminTarifaSeguro::class, 'index'])->name('tarifas-seguro.index');
            Route::put('/tarifas-seguro/{categoria}', [StageAdminTarifaSeguro::class, 'update'])->name('tarifas-seguro.update');
            Route::get('/sla', [StageAdminReglaExcepcion::class, 'sla'])->name('sla');

            // ADM-18 Numeración: rangos que consume RangoNumeracion::reservarNumero().
            Route::get('/numeracion', [StageAdminNumeracion::class, 'index'])->name('numeracion.index');
            Route::post('/numeracion', [StageAdminNumeracion::class, 'store'])->name('numeracion.store');
            Route::patch('/numeracion/{rango}', [StageAdminNumeracion::class, 'update'])->whereNumber('rango')->name('numeracion.update');

            // ADM-15 Plantillas de WhatsApp por evento (avisos al destinatario).
            Route::get('/plantillas', [StageAdminPlantilla::class, 'index'])->name('plantillas.index');
            Route::put('/plantillas/{evento}', [StageAdminPlantilla::class, 'guardar'])->name('plantillas.guardar');
            Route::post('/plantillas/{evento}/vista-previa', [StageAdminPlantilla::class, 'vistaPrevia'])->name('plantillas.vista-previa');
            Route::post('/plantillas/{evento}/probar', [StageAdminPlantilla::class, 'probar'])->name('plantillas.probar');

            // ADM-19 Almacenes, zonas y ubicaciones (las usan LOG-06/LOG-16 vía pieza.ubicacion_id).
            Route::get('/almacenes', [StageAdminAlmacen::class, 'arbol'])->name('almacenes.arbol');
            Route::post('/almacenes', [StageAdminAlmacen::class, 'guardarAlmacen'])->name('almacenes.store');
            Route::patch('/almacenes/{almacen}', [StageAdminAlmacen::class, 'guardarAlmacen'])->whereNumber('almacen')->name('almacenes.update');
            Route::post('/almacenes/{almacen}/zonas', [StageAdminAlmacen::class, 'guardarZona'])->whereNumber('almacen')->name('zonas.store');
            Route::patch('/almacenes/{almacen}/zonas/{zona}', [StageAdminAlmacen::class, 'guardarZona'])->whereNumber(['almacen', 'zona'])->name('zonas.update');
            Route::get('/zonas/{zona}/ubicaciones', [StageAdminAlmacen::class, 'ubicaciones'])->whereNumber('zona')->name('ubicaciones.index');
            Route::post('/zonas/{zona}/ubicaciones', [StageAdminAlmacen::class, 'guardarUbicacion'])->whereNumber('zona')->name('ubicaciones.store');
            Route::patch('/zonas/{zona}/ubicaciones/{ubicacion}', [StageAdminAlmacen::class, 'guardarUbicacion'])->whereNumber(['zona', 'ubicacion'])->name('ubicaciones.update');
            Route::post('/zonas/{zona}/ubicaciones/generar', [StageAdminAlmacen::class, 'generar'])->whereNumber('zona')->name('ubicaciones.generar');
            Route::get('/zonas/{zona}/etiquetas', [StageAdminAlmacen::class, 'etiquetas'])->whereNumber('zona')->name('ubicaciones.etiquetas');

            // ADM-05 Personal (los usuarios de la empresa, con datos laborales) y ADM-06 Flota.
            Route::get('/personal', [StageAdminPersonal::class, 'index'])->name('personal.index');
            Route::get('/personal/{persona}', [StageAdminPersonal::class, 'show'])->whereNumber('persona')->name('personal.show');
            Route::patch('/personal/{persona}', [StageAdminPersonal::class, 'update'])->whereNumber('persona')->name('personal.update');

            Route::get('/vehiculos', [StageAdminVehiculo::class, 'index'])->name('vehiculos.index');
            Route::post('/vehiculos', [StageAdminVehiculo::class, 'store'])->name('vehiculos.store');
            Route::get('/vehiculos/{vehiculo}', [StageAdminVehiculo::class, 'show'])->whereNumber('vehiculo')->name('vehiculos.show');
            Route::patch('/vehiculos/{vehiculo}', [StageAdminVehiculo::class, 'update'])->whereNumber('vehiculo')->name('vehiculos.update');
            Route::post('/vehiculos/{vehiculo}/asignaciones', [StageAdminVehiculo::class, 'asignar'])->whereNumber('vehiculo')->name('vehiculos.asignar');
            Route::post('/vehiculos/{vehiculo}/liberar', [StageAdminVehiculo::class, 'liberar'])->whereNumber('vehiculo')->name('vehiculos.liberar');
            // F2: alertas de la flota, inspecciones, mantenimientos y documentos con vencimiento.
            Route::get('/flota/alertas', [StageAdminFlota::class, 'alertas'])->name('vehiculos.alertas');
            Route::prefix('/vehiculos/{vehiculo}')->whereNumber('vehiculo')->name('vehiculos.')->group(function () {
                Route::get('/inspecciones', [StageAdminFlota::class, 'inspecciones'])->name('inspecciones.index');
                Route::get('/inspecciones/{inspeccion}/foto', [StageAdminFlota::class, 'fotoInspeccion'])->whereNumber('inspeccion')->name('inspecciones.foto');
                Route::get('/mantenimientos', [StageAdminFlota::class, 'mantenimientos'])->name('mantenimientos.index');
                Route::post('/mantenimientos', [StageAdminFlota::class, 'guardarMantenimiento'])->name('mantenimientos.store');
                Route::patch('/mantenimientos/{mantenimiento}', [StageAdminFlota::class, 'guardarMantenimiento'])->whereNumber('mantenimiento')->name('mantenimientos.update');
                Route::delete('/mantenimientos/{mantenimiento}', [StageAdminFlota::class, 'borrarMantenimiento'])->whereNumber('mantenimiento')->name('mantenimientos.destroy');
                Route::get('/documentos', [StageAdminFlota::class, 'documentos'])->name('documentos.index');
                Route::post('/documentos', [StageAdminFlota::class, 'guardarDocumento'])->name('documentos.store');
                Route::post('/documentos/{documento}', [StageAdminFlota::class, 'guardarDocumento'])->whereNumber('documento')->name('documentos.update');
                Route::get('/documentos/{documento}/archivo', [StageAdminFlota::class, 'archivoDocumento'])->whereNumber('documento')->name('documentos.archivo');
                Route::delete('/documentos/{documento}', [StageAdminFlota::class, 'borrarDocumento'])->whereNumber('documento')->name('documentos.destroy');
            });

            // ADM-10 Clientes: lista + bandeja de altas (?estado=PENDIENTE), ficha, usuarios del NIT y ventanas de recojo.
            // Comunicados a los mensajeros (MSG-17 Avisos).
            Route::get('/comunicados', [StageAdminComunicado::class, 'index'])->name('comunicados.index');
            Route::post('/comunicados', [StageAdminComunicado::class, 'store'])->name('comunicados.store');
            Route::delete('/comunicados/{comunicado}', [StageAdminComunicado::class, 'destroy'])->whereNumber('comunicado')->name('comunicados.destroy');
            Route::get('/clientes', [StageAdminCliente::class, 'index'])->name('clientes.index');
            // Reclamos de clientes (StageCLI CLI-16 o abiertos desde una excepción).
            Route::get('/reclamos', [StageAdminReclamo::class, 'index'])->name('reclamos.index');
            Route::get('/reclamos/{reclamo}', [StageAdminReclamo::class, 'show'])->whereNumber('reclamo')->name('reclamos.show');
            Route::post('/reclamos/{reclamo}/revisar', [StageAdminReclamo::class, 'revisar'])->whereNumber('reclamo')->name('reclamos.revisar');
            Route::post('/reclamos/{reclamo}/aprobar', [StageAdminReclamo::class, 'aprobar'])->whereNumber('reclamo')->name('reclamos.aprobar');
            Route::post('/reclamos/{reclamo}/rechazar', [StageAdminReclamo::class, 'rechazar'])->whereNumber('reclamo')->name('reclamos.rechazar');
            Route::post('/reclamos/{reclamo}/pagar', [StageAdminReclamo::class, 'pagar'])->whereNumber('reclamo')->name('reclamos.pagar');
            Route::post('/reclamos/{reclamo}/mensajes', [StageAdminReclamo::class, 'mensaje'])->whereNumber('reclamo')->name('reclamos.mensajes');
            Route::get('/reclamos/{reclamo}/adjuntos/{documento}', [StageAdminReclamo::class, 'adjunto'])->whereNumber(['reclamo', 'documento'])->name('reclamos.adjunto');

            // Horarios especiales de recojo pedidos desde StageCLI (CLI-10).
            Route::get('/clientes/horarios-especiales', [StageAdminHorarioEspecial::class, 'index'])->name('clientes.horarios-especiales.index');
            // "Alta de servicio" pedidas desde StageCLI.
            Route::get('/clientes/solicitudes-servicio', [StageAdminSolicitudServicio::class, 'index'])->name('clientes.solicitudes-servicio.index');
            Route::post('/clientes/solicitudes-servicio/{solicitud}/aprobar', [StageAdminSolicitudServicio::class, 'aprobar'])->whereNumber('solicitud')->name('clientes.solicitudes-servicio.aprobar');
            Route::post('/clientes/solicitudes-servicio/{solicitud}/rechazar', [StageAdminSolicitudServicio::class, 'rechazar'])->whereNumber('solicitud')->name('clientes.solicitudes-servicio.rechazar');
            Route::post('/clientes/solicitudes-servicio/{solicitud}/suspender', [StageAdminSolicitudServicio::class, 'suspender'])->whereNumber('solicitud')->name('clientes.solicitudes-servicio.suspender');
            Route::post('/clientes/horarios-especiales/{horario}/aprobar', [StageAdminHorarioEspecial::class, 'aprobar'])->whereNumber('horario')->name('clientes.horarios-especiales.aprobar');
            Route::post('/clientes/horarios-especiales/{horario}/rechazar', [StageAdminHorarioEspecial::class, 'rechazar'])->whereNumber('horario')->name('clientes.horarios-especiales.rechazar');
            Route::post('/clientes', [StageAdminCliente::class, 'store'])->name('clientes.store');
            Route::prefix('/clientes/{cliente}')->whereNumber('cliente')->name('clientes.')->group(function () {
                Route::get('/', [StageAdminCliente::class, 'show'])->name('show');
                Route::patch('/', [StageAdminCliente::class, 'update'])->name('update');
                Route::post('/aprobar', [StageAdminCliente::class, 'aprobar'])->name('aprobar');
                Route::post('/rechazar', [StageAdminCliente::class, 'rechazar'])->name('rechazar');
                Route::post('/bloquear', [StageAdminCliente::class, 'bloquear'])->name('bloquear');
                Route::post('/desbloquear', [StageAdminCliente::class, 'desbloquear'])->name('desbloquear');
                Route::post('/usuarios', [StageAdminClienteDependientes::class, 'guardarUsuario'])->name('usuarios.store');
                Route::patch('/usuarios/{usuario}', [StageAdminClienteDependientes::class, 'guardarUsuario'])->whereNumber('usuario')->name('usuarios.update');
                Route::post('/ventanas', [StageAdminClienteDependientes::class, 'guardarVentana'])->name('ventanas.store');
                Route::patch('/ventanas/{ventana}', [StageAdminClienteDependientes::class, 'guardarVentana'])->whereNumber('ventana')->name('ventanas.update');
            });
        });

        Route::get('/shipments', [GuiaController::class, 'apiIndex'])
            ->name('shipments.index');

        // Admision de guia (ventanilla) -- solo quien puede recibir un envio nuevo.
        Route::post('/shipments', [GuiaController::class, 'apiStore'])
            ->middleware('idempotent') // el celular reintenta al sincronizar: mismo Idempotency-Key, misma respuesta
            ->name('shipments.store');

        Route::get('/shipments/{guia}/events', [GuiaController::class, 'apiEvents'])
            ->name('shipments.events');

        // Etiqueta PDF (T21) -- mismos roles que ven la guia.
        Route::get('/shipments/{guia}/label', [GuiaController::class, 'label'])
            ->name('shipments.label');

        // Sync offline-first de la app del mensajero (T45) -- estado + POD + GPS,
        // idempotente (ver EnsureIdempotency). El controller valida ademas que
        // un mensajero solo toque sus propias guias.
        Route::post('/shipments/{guia}/record-event', [GuiaController::class, 'recordEvent'])
            ->middleware('idempotent')
            ->name('shipments.record-event');

        // Autogestión del destinatario (fase 8), lado interno: generar un
        // enlace nuevo y registrar a mano un cambio que pidieron por
        // teléfono (canal CALLCENTER, el único que no exige verificado_otp
        // para DIRECCION/RETIRO_SUCURSAL/AUTORIZADO).
        Route::post('/shipments/{guia}/enlace-destinatario', [GuiaController::class, 'enlaceDestinatario'])
            ->name('shipments.enlace-destinatario');
        Route::post('/shipments/{guia}/cambios-entrega', [GuiaController::class, 'registrarCambioEntrega'])
            ->name('shipments.cambios-entrega');

        // "Cierre de mensajero" sobre pago+jornada -- diseño nuevo (no una
        // traduccion de una funcion de Postgres existente), ver
        // DeclararArqueoAction. Settlement/SettlementController (T22) sigue
        // activo en paralelo, sin tocarse.
        // MSG-02 / ADM-06 F2: iniciar jornada (vehículo, km, checklist) y km final.
        Route::post('/jornada/iniciar', [JornadaController::class, 'iniciar'])->name('jornada.iniciar');
        Route::post('/jornada/finalizar', [JornadaController::class, 'finalizar'])->name('jornada.finalizar');
        Route::post('/jornada/arqueo', [ArqueoController::class, 'declarar'])
            ->name('jornada.arqueo.declarar');
        Route::post('/arqueos/{arqueo}/confirmar', [ArqueoController::class, 'confirmar'])
            ->name('arqueos.confirmar');

        // Manifiestos y bodega (T19, cutover a manifiesto/despacho/manifiesto_item
        // en la fase 6 de STAGE-CARGO) -- solo despachador/admin maneja esto.
        Route::prefix('manifests')->name('manifests.')->group(function () {
            Route::get('/', [ManifestController::class, 'index'])->name('index');
            Route::post('/', [ManifestController::class, 'store'])->name('store');
            Route::get('/{manifiesto}', [ManifestController::class, 'show'])->name('show');
            Route::post('/{manifiesto}/shipments', [ManifestController::class, 'addShipment'])->name('add-shipment');
            Route::post('/{manifiesto}/dispatch', [ManifestController::class, 'dispatch'])->name('dispatch');
            Route::post('/{manifiesto}/recepcion-teorica', [ManifestController::class, 'receiveTeorica'])->name('receive-teorica');
            Route::post('/{manifiesto}/items/{item}/recibir', [ManifestController::class, 'receiveItem'])->name('receive-item');
            Route::post('/{manifiesto}/recepcion-fisica', [ManifestController::class, 'receiveFisica'])->name('receive-fisica');
        });

        // Liquidaciones COD (T22) -- cierra cajero, aprueba solo admin (separacion
        // de funciones, prevencion de fraude interno, mismo criterio que el charter
        // pide para cambios de tarifa).
        Route::prefix('settlements')->name('settlements.')->group(function () {
            Route::get('/', [SettlementController::class, 'index'])->name('index');
            Route::get('/{settlement}', [SettlementController::class, 'show'])->name('show');
            Route::post('/', [SettlementController::class, 'store'])->name('store');

            Route::post('/{settlement}/approve', [SettlementController::class, 'approve'])
                ->name('approve');
        });

        // Auditoria (T23) -- exclusivo admin (el charter dice admin/supervisor,
        // no existe rol supervisor en nuestro modelo de 5 roles).
        Route::get('/audit-logs', [AuditLogController::class, 'index'])
            ->name('audit-logs.index');

        // API para comercios (T62) -- siempre scoped al propio comercio
        // autenticado (ver MerchantController), nunca confía en un merchant_id
        // del request.
        Route::prefix('merchant')->name('merchant.')->group(function () {
            Route::get('/shipments', [MerchantController::class, 'shipments'])->name('shipments.index');
            Route::post('/shipments', [MerchantController::class, 'storeShipment'])->name('shipments.store');
            Route::post('/shipments/bulk', [MerchantController::class, 'bulkUpload'])->name('shipments.bulk');
            Route::get('/bulk-uploads', [MerchantController::class, 'bulkUploads'])->name('bulk-uploads.index');
            Route::get('/account-statement', [MerchantController::class, 'accountStatement'])->name('account-statement');
            Route::patch('/webhook', [MerchantController::class, 'updateWebhook'])->name('webhook.update');
            Route::patch('/integrations', [MerchantController::class, 'updateIntegrations'])->name('integrations.update');
            Route::get('/api-keys', [MerchantController::class, 'apiKeys'])->name('api-keys.index');
            Route::post('/api-keys', [MerchantController::class, 'storeApiKey'])->name('api-keys.store');
            Route::delete('/api-keys/{tokenId}', [MerchantController::class, 'destroyApiKey'])->name('api-keys.destroy');
        });
    });
});
