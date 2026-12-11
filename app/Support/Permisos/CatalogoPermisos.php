<?php

namespace App\Support\Permisos;

use Illuminate\Support\Str;

/**
 * StageADMIN · ADM-04 -- catálogo de permisos (la "matriz por módulo" de la spec). Cada permiso cubre
 * un conjunto de rutas de la API por NOMBRE (`rutas`, patrones de Str::is), y el middleware
 * `EnsurePermiso` lo exige en todo el grupo autenticado: una ruta autenticada que no esté en el
 * catálogo solo la pasa el rol admin (deny-by-default; `PermisosRutasTest` controla que no quede
 * ninguna afuera).
 *
 * Roles de sistema (tabla `rol`, es_sistema): `admin` tiene todo menos lo del módulo CLI (portal
 * de comercios) y no se edita; el resto arranca con `PREDETERMINADOS` (= el acceso que había con
 * los `role:` fijos) y su matriz se puede editar. Los roles propios de la empresa se arman con
 * cualquier combinación.
 */
class CatalogoPermisos
{
    public const MODULOS = [
        'LOG' => 'StageLOG · operación',
        'MESSENGER' => 'StageMESSENGER · mensajeros',
        'ADMIN' => 'StageADMIN · gestión de la empresa',
        'CLI' => 'StageCLI · portal del cliente y API de comercios',
        'AIR' => 'StageAIR · carga aérea',
        'BOX' => 'StageBOX · casillero internacional',
    ];

    /** @var array<string, array{modulo: string, descripcion: string, rutas: list<string>}> */
    public const PERMISOS = [
        // LOG
        'guia.ver' => ['modulo' => 'LOG', 'descripcion' => 'Ver guías, su historial y reimprimir etiquetas.', 'rutas' => ['tenant.shipments.index', 'tenant.shipments.events', 'tenant.shipments.label', 'tenant.log.guias.buscar', 'tenant.log.guias.show', 'tenant.log.guias.evidencia', 'tenant.log.guias.rotulos']],
        'guia.crear' => ['modulo' => 'LOG', 'descripcion' => 'Registrar guías nuevas (ventanilla, API interna o el mensajero en el recojo, con la numeración de su celular).', 'rutas' => ['tenant.shipments.store']],
        'guia.evento' => ['modulo' => 'LOG', 'descripcion' => 'Registrar eventos de tracking (estado, POD, GPS).', 'rutas' => ['tenant.shipments.record-event', 'tenant.log.guias.eventos.*']],
        'guia.anular' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Anular una guía desde su detalle interno (con motivo).', 'rutas' => ['tenant.log.guias.anular']],
        'cambio_destinatario.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Solicitudes de cambio del destinatario: ver y aprobar o rechazar las pendientes.', 'rutas' => ['tenant.log.cambios.*']],
        'destinatario.enlace' => ['modulo' => 'LOG', 'descripcion' => 'Generar el enlace de autogestión del destinatario.', 'rutas' => ['tenant.shipments.enlace-destinatario']],
        'destinatario.cambios' => ['modulo' => 'LOG', 'descripcion' => 'Registrar cambios de entrega pedidos por teléfono.', 'rutas' => ['tenant.shipments.cambios-entrega']],
        'manifiesto.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'Armar, despachar y recibir manifiestos.', 'rutas' => ['tenant.manifests.*']],
        'torre.ver' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Torre de control: operación del día, mapa de mensajeros y salidas troncales.', 'rutas' => ['tenant.log.torre']],
        'recojo.asignar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Recojos: bolsa, asignar a mensajeros (manual o automática), reprogramar, cancelar y aprobar horarios especiales.', 'rutas' => ['tenant.log.recojos.*', 'tenant.admin.clientes.horarios-especiales.*']],
        'red.configurar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Red de hubs y tramos: transportistas, itinerarios (tramos), mapa y simulador de ruta.', 'rutas' => ['tenant.log.red.*']],
        'almacen.operar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Almacén: lecturas (llegada, ubicar, salida), consolidación en sacas y contenedores, inventarios y minidespachos (armado del reparto y recepción de los mensajeros).', 'rutas' => ['tenant.log.lecturas.*', 'tenant.log.contenedores.*', 'tenant.log.inventarios.*', 'tenant.log.minidespachos.*', 'tenant.log.descargas.*', 'tenant.log.repeso.*']],
        'despacho.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Despachos y manifiestos (armar, emitir, salida, transbordo) y recepción de despachos (teórica y física).', 'rutas' => ['tenant.log.despachos.*', 'tenant.log.recepciones.*']],
        'ruta.planificar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Rutas de entrega: planificar, optimizar, mover paradas, bloquear y publicar.', 'rutas' => ['tenant.log.rutas.*']],
        'devolucion.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Devoluciones y custodia: iniciar devoluciones, pasar a custodia, extender plazos, registrar retiros y cerrar vencidas.', 'rutas' => ['tenant.log.devoluciones.*']],
        'chat.central' => ['modulo' => 'LOG', 'descripcion' => 'Chat con los mensajeros (lado central).', 'rutas' => ['tenant.log.chats.*']],
        'excepcion.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'Bandeja de excepciones: asignar, comentar y resolver.', 'rutas' => ['tenant.excepciones.*']],
        // MESSENGER
        'aire.aceptar' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Aceptación en mostrador: emitir AWB, cobrar y reservar vuelo.', 'rutas' => ['tenant.air.aceptaciones.*', 'tenant.air.awb.*', 'tenant.air.vuelos.sugeridos']],
        'aire.inspeccionar' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Inspección de seguridad de las AWB.', 'rutas' => ['tenant.air.inspecciones.*']],
        'aire.vuelos' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Vuelos: crear, importar la programación, cambiar y cancelar.', 'rutas' => ['tenant.air.vuelos.index', 'tenant.air.vuelos.show', 'tenant.air.vuelos.store', 'tenant.air.vuelos.update', 'tenant.air.vuelos.importar', 'tenant.air.vuelos.estado']],
        'aire.planificar' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Planificación de carga: asignar, confirmar y desembarcar AWB de un vuelo.', 'rutas' => ['tenant.air.planificacion.*']],
        'aire.uld' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Armado de ULD: crear, leer piezas y cerrar con precinto.', 'rutas' => ['tenant.air.uld.*']],
        'aire.cerrar' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Manifiesto de carga, cierre del vuelo y despegue.', 'rutas' => ['tenant.air.manifiesto.*']],
        'aire.llegadas' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Llegadas: arribo del vuelo y recepción por lectura con faltantes.', 'rutas' => ['tenant.air.llegadas.*']],
        'aire.entregar' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Entrega en aeropuerto: almacenaje, cobro y CI, foto y firma de quien retira.', 'rutas' => ['tenant.air.entregas.*']],
        'aire.interlinea' => ['modulo' => 'AIR', 'descripcion' => 'StageAIR · Interlínea: aprobar convenios con couriers y entregar sus sacas en destino.', 'rutas' => ['tenant.air.interlinea.*']],
        'box.casilleros' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Casilleros de los clientes (código BOX, ciudad de entrega, tarifa, estado).', 'rutas' => ['tenant.box.casilleros.*']],
        'box.tarifas' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Tarifas en USD, tipo de cambio diario y cotizador.', 'rutas' => ['tenant.box.tarifas.*', 'tenant.box.tipo-cambio.*', 'tenant.box.cotizar']],
        'box.recibir' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Recepción de paquetes en el warehouse de Miami.', 'rutas' => ['tenant.box.recepcion.*']],
        'box.identificar' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Paquetes sin identificar: asignar a un casillero o descartar.', 'rutas' => ['tenant.box.sin-identificar.*']],
        'box.embarcar' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Embarques internacionales, documentos y aduana.', 'rutas' => ['tenant.box.embarques.*']],
        'box.entregar' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Llegada a Bolivia, cobro y entrega de paquetes.', 'rutas' => ['tenant.box.llegadas.*', 'tenant.box.entregas.*']],
        'box.interior' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Envíos al interior con couriers de la red (convenio).', 'rutas' => ['tenant.box.interior.*']],
        'importacion.manifiestos' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Importar manifiestos en Excel de una sucursal de origen (validar, corregir y crear las guías).', 'rutas' => ['tenant.log.importaciones.*']],
        'bultos_sin_guia.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Bultos sin guía: retenerlos con etiqueta provisional, regularizarlos con su guía o devolverlos.', 'rutas' => ['tenant.log.bultos-sin-guia.*']],
        'observaciones.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Envíos observados: la bandeja, dividir o reclasificar la guía, sin cambios, retener o devolver.', 'rutas' => ['tenant.log.observaciones.*']],
        'etiquetas.regularizar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Regularización de etiquetas: imprimir y pegar el sticker a las piezas con el número escrito a mano.', 'rutas' => ['tenant.log.etiquetas-manuales.*']],
        'convenio.gestionar' => ['modulo' => 'LOG', 'descripcion' => 'StageLOG · Envíos de otras empresas: convenios de entrega y su bandeja (aceptar o rechazar).', 'rutas' => ['tenant.log.convenios.*']],
        'box.tablero' => ['modulo' => 'BOX', 'descripcion' => 'StageBOX · Tablero: en Miami, en tránsito, por cobrar y sin identificar.', 'rutas' => ['tenant.box.tablero']],
        'mostrador.movil' => ['modulo' => 'MESSENGER', 'descripcion' => 'Mostrador móvil (sucursales pequeñas y agencias): registrar guías desde el celular (talonario o sin conexión), guías del día y despacho del día.', 'rutas' => ['tenant.mensajero.mostrador.*']],
        'envio.observar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Observar un envío mal confeccionado (tipo, foto y detalle o nota de voz) al recogerlo o al descargar.', 'rutas' => ['tenant.mensajero.observaciones.*']],
        'etiqueta.contingencia' => ['modulo' => 'MESSENGER', 'descripcion' => 'Sin impresora: usar un sticker del kit, escribir el número a mano con foto, reportar la impresora y pedir una de repuesto.', 'rutas' => ['tenant.mensajero.sin-impresora.*', 'tenant.mensajero.piezas.*']],
        'gps.reportar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Reportar la posición del celular durante la jornada (cada 30–60 s).', 'rutas' => ['tenant.mensajero.posiciones']],
        'tareas.ejecutar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Ver sus tareas del día, el rutero y el detalle de cada parada; reordenar y recalcular su ruta.', 'rutas' => ['tenant.mensajero.hoy', 'tenant.mensajero.ruta.*', 'tenant.mensajero.tareas.*', 'tenant.mensajero.sincronizacion']],
        'recojo.aceptar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Bolsa de recojos: ver los cercanos y aceptarlos (hasta el tope de recojos simultáneos).', 'rutas' => ['tenant.mensajero.bolsa.*']],
        'carga.vehiculo' => ['modulo' => 'MESSENGER', 'descripcion' => 'Cargar el vehículo leyendo cada pieza de su ruta y salir a ruta (acta de carga).', 'rutas' => ['tenant.mensajero.carga.*']],
        'entrega.registrar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Entregar con prueba (receptor, fotos, firma, GPS), cobrar en efectivo o QR y registrar entregas fallidas.', 'rutas' => ['tenant.mensajero.entrega.*']],
        'recojo.registrar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Recojo con validación (peso y medidas reales, cobro al contado), recojo sin pre-guía y etiquetas ZPL.', 'rutas' => ['tenant.mensajero.recojo.*']],
        'avisos.ver' => ['modulo' => 'MESSENGER', 'descripcion' => 'Avisos de la empresa (marcar leídos) y su puntaje del mes con el ranking de la sucursal.', 'rutas' => ['tenant.mensajero.avisos.*', 'tenant.mensajero.puntaje']],
        'chat.usar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Chat con la central desde la app del mensajero.', 'rutas' => ['tenant.mensajero.chat.*']],
        'jornada.km' => ['modulo' => 'MESSENGER', 'descripcion' => 'Iniciar y terminar la jornada: vehículo, kilometraje e inspección del vehículo.', 'rutas' => ['tenant.jornada.show', 'tenant.jornada.iniciar', 'tenant.jornada.finalizar']],
        'jornada.cerrar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Cerrar la jornada: descarga de piezas en la oficina, efectivo por denominación y kilometraje final.', 'rutas' => ['tenant.jornada.arqueo.declarar', 'tenant.mensajero.cierre.*']],
        'dispositivo.registrar' => ['modulo' => 'MESSENGER', 'descripcion' => 'Registrar el celular para usar la app de mensajero.', 'rutas' => ['tenant.dispositivos.*']],
        // ADMIN
        'mostrador.atender' => ['modulo' => 'ADMIN', 'descripcion' => 'Mostrador: admitir y cobrar envíos, entregar en ventanilla, caja propia.', 'rutas' => ['tenant.mostrador.*']],
        'caja.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Caja del día, arqueos de mensajeros y conciliación de pagos.', 'rutas' => ['tenant.caja.*', 'tenant.arqueos.confirmar']],
        'factura.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Facturación ERPbo: ver, corregir, reintentar y anular.', 'rutas' => ['tenant.facturas.*']],
        'cuenta_corriente.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Cuentas corrientes: abonos, ajustes y cortes mensuales.', 'rutas' => ['tenant.cuentas-corrientes.*']],
        'liquidacion.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Liquidaciones COD a comercios.', 'rutas' => ['tenant.liquidaciones-cod.*', 'tenant.settlements.index', 'tenant.settlements.show', 'tenant.settlements.store']],
        'liquidacion.aprobar' => ['modulo' => 'ADMIN', 'descripcion' => 'Aprobar liquidaciones del sistema anterior.', 'rutas' => ['tenant.settlements.approve']],
        'tablero.ver' => ['modulo' => 'ADMIN', 'descripcion' => 'Tablero gerencial y reportes (con envío programado).', 'rutas' => ['tenant.admin.tablero', 'tenant.admin.reportes.*']],
        'auditoria.ver' => ['modulo' => 'ADMIN', 'descripcion' => 'Historial de auditoría.', 'rutas' => ['tenant.audit-logs.index']],
        'talonarios.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Talonarios de guías prenumeradas (entregar, imprimir, anular), comisión de agencias, su reporte mensual y el indicador de registro en origen.', 'rutas' => ['tenant.admin.talonarios.*', 'tenant.admin.agencias.*']],
        'stickers.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Stickers prenumerados: pedidos a la imprenta, recepción, rollos (asignar, devolver, perdido) y consumo.', 'rutas' => ['tenant.admin.stickers.*']],
        'activos.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Activos (impresoras, lectores, celulares, balanzas, tabletas): alta, asignación, devolución, reparación, pérdida, baja e indicador.', 'rutas' => ['tenant.admin.activos.*']],
        'cupones.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Cupones: emitir (uno o en lote), anular, anular un uso, facturar la venta y ver su uso.', 'rutas' => ['tenant.admin.cupones.*']],
        'mensajes.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Mensajes de contacto y solicitudes corporativas del sitio: asignar, responder, cerrar.', 'rutas' => ['tenant.admin.mensajes.*']],
        'marca.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Identidad de marca: logos, colores, tipografía e historia; publicar y restaurar.', 'rutas' => ['tenant.admin.marca.*']],
        'sitio.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Sitio web (StageWEB): dominio, portada, banners, páginas, preguntas, contacto y redes.', 'rutas' => ['tenant.admin.sitio.*']],
        'empresa.configurar' => ['modulo' => 'ADMIN', 'descripcion' => 'Empresa, sucursales, almacenes, zonas, feriados, numeración, plantillas y catálogos.', 'rutas' => [
            'tenant.admin.empresa.*', 'tenant.admin.sucursales.*', 'tenant.admin.almacenes.*', 'tenant.admin.ubicaciones.*',
            'tenant.admin.zonas.*', 'tenant.admin.feriados.*', 'tenant.admin.numeracion.*', 'tenant.admin.plantillas.*', 'tenant.admin.catalogos', 'tenant.admin.puesta-en-marcha.*',
        ]],
        'usuario.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Usuarios, personal y dispositivos de mensajeros (los roles solo los edita un admin).', 'rutas' => [
            'tenant.admin.usuarios.*', 'tenant.admin.personal.*', 'tenant.admin.roles.*', 'tenant.admin.permisos', 'tenant.admin.dispositivos.*',
        ]],
        'flota.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Vehículos, asignación, inspecciones, mantenimientos y documentos.', 'rutas' => ['tenant.admin.vehiculos.*']],
        'tarifa.editar' => ['modulo' => 'ADMIN', 'descripcion' => 'Servicios, tarifarios y recargos.', 'rutas' => ['tenant.admin.servicios.*', 'tenant.admin.tarifarios.*', 'tenant.admin.recargos.*', 'tenant.admin.tarifas-seguro.*', 'tenant.admin.catalogos']],
        'comunicado.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Publicar comunicados a los mensajeros (de toda la empresa o de una sucursal).', 'rutas' => ['tenant.admin.comunicados.*']],
        'cliente.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Clientes: alta, aprobación, bloqueo, crédito, usuarios y ventanas.', 'rutas' => ['tenant.admin.clientes.*']],
        'reclamo.gestionar' => ['modulo' => 'ADMIN', 'descripcion' => 'Reclamos de clientes: revisar, aprobar, rechazar, pagar y responder.', 'rutas' => ['tenant.admin.reclamos.*', 'tenant.log.reclamos.*']],
        'excepcion.configurar' => ['modulo' => 'ADMIN', 'descripcion' => 'Reglas de excepción y SLA.', 'rutas' => ['tenant.admin.reglas-excepcion.*', 'tenant.admin.sla']],
        // CLI
        'cli.portal' => ['modulo' => 'CLI', 'descripcion' => 'StageCLI: el portal del cliente (sus envíos, recojos, libreta, pagos y perfil).', 'rutas' => ['tenant.cli.*']],
        'comercio.api' => ['modulo' => 'CLI', 'descripcion' => 'Portal/API del comercio: sus envíos, cargas masivas, estado de cuenta e integraciones.', 'rutas' => ['tenant.merchant.*']],
    ];

    /** Rutas autenticadas que cualquiera con sesión puede usar (perfil propio). */
    public const LIBRES = ['tenant.login', 'tenant.logout', 'tenant.me', 'tenant.password'];

    /** Permisos con los que nacen los roles de sistema (= los `role:` fijos que había). */
    public const PREDETERMINADOS = [
        'operador' => ['torre.ver', 'recojo.asignar', 'cambio_destinatario.gestionar', 'devolucion.gestionar', 'chat.central', 'guia.ver', 'guia.crear', 'destinatario.enlace', 'destinatario.cambios', 'excepcion.gestionar', 'mostrador.atender', 'observaciones.gestionar', 'importacion.manifiestos', 'bultos_sin_guia.gestionar'],
        'despachador' => ['torre.ver', 'red.configurar', 'convenio.gestionar', 'almacen.operar', 'despacho.gestionar', 'ruta.planificar', 'devolucion.gestionar', 'chat.central', 'guia.ver', 'guia.evento', 'destinatario.enlace', 'manifiesto.gestionar', 'excepcion.gestionar', 'etiquetas.regularizar', 'observaciones.gestionar', 'importacion.manifiestos', 'bultos_sin_guia.gestionar'],
        'agente_movil' => ['mostrador.movil', 'mostrador.atender', 'guia.ver', 'dispositivo.registrar', 'etiqueta.contingencia', 'envio.observar'],
        'cajero' => ['guia.ver', 'mostrador.atender', 'caja.gestionar', 'factura.gestionar', 'cuenta_corriente.gestionar', 'liquidacion.gestionar'],
        'mensajero' => ['tareas.ejecutar', 'recojo.aceptar', 'carga.vehiculo', 'entrega.registrar', 'recojo.registrar', 'avisos.ver', 'gps.reportar', 'chat.usar', 'guia.crear', 'guia.evento', 'jornada.km', 'jornada.cerrar', 'dispositivo.registrar', 'etiqueta.contingencia', 'envio.observar'],
        'merchant' => ['comercio.api'],
        'cliente' => ['cli.portal'],
        'operador_box' => ['box.casilleros', 'box.tarifas', 'box.recibir', 'box.identificar', 'box.embarcar', 'box.entregar', 'box.interior', 'box.tablero'],
        'agente_aereo' => ['aire.aceptar', 'aire.inspeccionar', 'aire.vuelos', 'aire.planificar', 'aire.uld', 'aire.cerrar', 'aire.llegadas', 'aire.entregar', 'aire.interlinea'],
    ];

    /** Roles de usuarios externos (clientes): no son personal de la empresa ni se asignan desde StageADMIN. */
    public const ROLES_PORTAL = ['merchant', 'cliente'];

    public const ROLES_SISTEMA = [
        'admin' => ['Administrador', 'Configura la empresa, usuarios, sucursales, servicios y tarifas. Tiene todos los permisos.'],
        'operador' => ['Operador', 'Crea guías y atiende a clientes.'],
        'despachador' => ['Despachador', 'Arma manifiestos, despacha y recibe carga.'],
        'cajero' => ['Cajero', 'Cobros, arqueos y liquidaciones.'],
        'mensajero' => ['Mensajero', 'Recojos y entregas desde la app.'],
        'agente_aereo' => ['Agente de carga aérea', 'StageAIR: aceptación de AWB, inspección, vuelos y llegadas.'],
        'operador_box' => ['Operador de casillero', 'StageBOX: casilleros, recepción en Miami, embarques, llegada y entrega.'],
        'agente_movil' => ['Agente de mostrador móvil', 'Sucursal pequeña o agencia: atiende al público con un celular (nueva guía, despacho del día y caja).'],
        'merchant' => ['Comercio', 'Cliente e-commerce: carga sus envíos por portal o API.'],
        'cliente' => ['Cliente', 'Usuario del portal StageCLI (persona o empleado de un cliente corporativo).'],
    ];

    /** Todo lo de la empresa (lo que tiene el admin): todo menos el portal de comercios. */
    public static function deAdmin(): array
    {
        return array_keys(array_filter(self::PERMISOS, fn ($p) => $p['modulo'] !== 'CLI'));
    }

    /** @return list<string> permisos que cubren la ruta (vacío = no está en el catálogo) */
    public static function paraRuta(?string $nombre): array
    {
        if (! $nombre) {
            return [];
        }

        return array_keys(array_filter(self::PERMISOS, fn ($p) => Str::is($p['rutas'], $nombre)));
    }

    public static function existe(string $permiso): bool
    {
        return isset(self::PERMISOS[$permiso]);
    }
}
