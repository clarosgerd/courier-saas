/**
 * Menú de StageADMIN (pantallas ADM-01..28 de la especificación v2). Cada entrada se muestra solo si
 * el usuario tiene su permiso (`/api/me`); `listo: false` = todavía no está hecha en esta app
 * (bloques siguientes del plan).
 */
export type EntradaMenu = { ruta: string; titulo: string; icono: string; permiso: string; adm: string; listo?: boolean };

export const SECCIONES: { titulo: string; entradas: EntradaMenu[] }[] = [
  {
    titulo: 'General',
    entradas: [{ ruta: '/', titulo: 'Tablero gerencial', icono: 'space_dashboard', permiso: 'tablero.ver', adm: 'ADM-01', listo: true }],
  },
  {
    titulo: 'Empresa',
    entradas: [
      { ruta: '/empresa', titulo: 'Empresa y parámetros', icono: 'apartment', permiso: 'empresa.configurar', adm: 'ADM-02', listo: true },
      { ruta: '/sucursales', titulo: 'Sucursales y hubs', icono: 'hub', permiso: 'empresa.configurar', adm: 'ADM-03', listo: true },
      { ruta: '/zonas-reparto', titulo: 'Zonas de reparto', icono: 'map', permiso: 'empresa.configurar', adm: 'ADM-03', listo: true },
      { ruta: '/almacenes', titulo: 'Almacenes y ubicaciones', icono: 'shelves', permiso: 'empresa.configurar', adm: 'ADM-19', listo: true },
      { ruta: '/feriados', titulo: 'Feriados', icono: 'event_busy', permiso: 'empresa.configurar', adm: 'ADM-02', listo: true },
      { ruta: '/numeracion', titulo: 'Numeración de guías', icono: 'pin', permiso: 'empresa.configurar', adm: 'ADM-18', listo: true },
    ],
  },
  {
    titulo: 'Personas y flota',
    entradas: [
      { ruta: '/usuarios', titulo: 'Usuarios y roles', icono: 'manage_accounts', permiso: 'usuario.gestionar', adm: 'ADM-04', listo: true },
      { ruta: '/personal', titulo: 'Personal y mensajeros', icono: 'badge', permiso: 'usuario.gestionar', adm: 'ADM-05', listo: true },
      { ruta: '/flota', titulo: 'Flota y asignación', icono: 'directions_car', permiso: 'flota.gestionar', adm: 'ADM-06', listo: true },
      { ruta: '/activos', titulo: 'Activos', icono: 'devices', permiso: 'activos.gestionar', adm: 'ADM-28', listo: true },
    ],
  },
  {
    titulo: 'Comercial',
    entradas: [
      { ruta: '/servicios', titulo: 'Servicios', icono: 'package_2', permiso: 'tarifa.editar', adm: 'ADM-07', listo: true },
      { ruta: '/tarifarios', titulo: 'Tarifarios', icono: 'table_view', permiso: 'tarifa.editar', adm: 'ADM-08', listo: true },
      { ruta: '/recargos', titulo: 'Recargos', icono: 'add_card', permiso: 'tarifa.editar', adm: 'ADM-09', listo: true },
      { ruta: '/clientes', titulo: 'Clientes', icono: 'groups', permiso: 'cliente.gestionar', adm: 'ADM-10', listo: true },
      { ruta: '/cupones', titulo: 'Cupones', icono: 'confirmation_number', permiso: 'cupones.gestionar', adm: 'ADM-24', listo: true },
    ],
  },
  {
    titulo: 'Caja y cobros',
    entradas: [
      { ruta: '/mostrador', titulo: 'Atención en oficina', icono: 'support_agent', permiso: 'mostrador.atender', adm: 'ADM-20/21', listo: true },
      { ruta: '/caja', titulo: 'Caja y arqueos', icono: 'point_of_sale', permiso: 'caja.gestionar', adm: 'ADM-11', listo: true },
      { ruta: '/cuentas-corrientes', titulo: 'Cuentas corrientes', icono: 'account_balance_wallet', permiso: 'cuenta_corriente.gestionar', adm: 'ADM-12', listo: true },
      { ruta: '/facturas', titulo: 'Facturación ERPbo', icono: 'receipt_long', permiso: 'factura.gestionar', adm: 'ADM-13', listo: true },
      { ruta: '/liquidaciones', titulo: 'Liquidaciones COD', icono: 'payments', permiso: 'liquidacion.gestionar', adm: 'ADM-14', listo: true },
    ],
  },
  {
    titulo: 'Comunicación y control',
    entradas: [
      { ruta: '/plantillas', titulo: 'WhatsApp y avisos', icono: 'forum', permiso: 'empresa.configurar', adm: 'ADM-15', listo: true },
      { ruta: '/excepciones', titulo: 'Excepciones y SLA', icono: 'rule', permiso: 'excepcion.configurar', adm: 'ADM-16', listo: true },
      { ruta: '/bandeja-excepciones', titulo: 'Bandeja de excepciones', icono: 'report', permiso: 'excepcion.gestionar', adm: 'LOG-02', listo: true },
      { ruta: '/reclamos', titulo: 'Reclamos', icono: 'support', permiso: 'reclamo.gestionar', adm: 'ADM-10', listo: true },
      { ruta: '/reportes', titulo: 'Reportes', icono: 'analytics', permiso: 'tablero.ver', adm: 'ADM-17', listo: true },
      { ruta: '/mensajes', titulo: 'Mensajes de contacto', icono: 'mail', permiso: 'mensajes.gestionar', adm: 'ADM-23', listo: true },
    ],
  },
  {
    titulo: 'Sitio y marca',
    entradas: [
      { ruta: '/marca', titulo: 'Identidad de marca', icono: 'palette', permiso: 'marca.gestionar', adm: 'ADM-25', listo: true },
      { ruta: '/sitio', titulo: 'Sitio web', icono: 'language', permiso: 'sitio.gestionar', adm: 'ADM-22', listo: true },
    ],
  },
  {
    titulo: 'Etiquetas',
    entradas: [
      { ruta: '/talonarios', titulo: 'Talonarios y agencias', icono: 'menu_book', permiso: 'talonarios.gestionar', adm: 'ADM-26', listo: true },
      { ruta: '/stickers', titulo: 'Stickers prenumerados', icono: 'label', permiso: 'stickers.gestionar', adm: 'ADM-27', listo: true },
    ],
  },
];

export const ENTRADAS = SECCIONES.flatMap((s) => s.entradas);
