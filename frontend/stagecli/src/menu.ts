/**
 * Menú de StageCLI (como `ClientApp` del prototipo). `movil`: aparece en la barra inferior del
 * celular; `limitado`: se puede usar mientras la cuenta no está activa (EnsureClienteCli::SIN_ACTIVAR).
 * Una entrada sin pantalla todavía (ver `rutas.ts`) no se muestra.
 */
export type Entrada = { ruta: string; titulo: string; corto?: string; icono: string; movil?: boolean; limitado?: boolean };

export const ENTRADAS: Entrada[] = [
  { ruta: '/', titulo: 'Inicio', icono: 'space_dashboard', movil: true },
  { ruta: '/enviar', titulo: 'Enviar paquete', corto: 'Enviar', icono: 'add_box', movil: true },
  { ruta: '/cotizar', titulo: 'Cotizador', icono: 'calculate', limitado: true },
  { ruta: '/envios', titulo: 'Mis envíos', corto: 'Envíos', icono: 'inventory_2', movil: true },
  { ruta: '/recojos', titulo: 'Mis recojos', icono: 'local_shipping' },
  { ruta: '/carga-masiva', titulo: 'Carga masiva', icono: 'upload_file' },
  { ruta: '/casillero', titulo: 'Mi casillero', icono: 'deployed_code' },
  { ruta: '/pagos', titulo: 'Pagos y facturas', corto: 'Pagos', icono: 'receipt_long', movil: true },
  { ruta: '/libreta', titulo: 'Libreta de direcciones', corto: 'Libreta', icono: 'home_pin', movil: true },
  { ruta: '/reclamos', titulo: 'Reclamos', icono: 'support_agent' },
  { ruta: '/servicios', titulo: 'Alta de servicio', icono: 'add_business' },
  { ruta: '/perfil', titulo: 'Mi perfil', icono: 'person' },
];
