/** Mi casillero (`Casilleros::json` con detalle) y el tipo de cambio de hoy. */
export type Casillero = {
  id: number;
  codigo: string;
  estado: string;
  warehouse: { id: number; nombre: string | null };
  sucursal_destino: { id: number; nombre: string | null; ciudad: string | null };
  tarifa: { nombre: string; modalidad: string; usd_kg: number; cobrable: string; factor_volumetrico: number; redondeo_kg: number; minimo_kg: number } | null;
  paquetes_mes: number;
  prealertas_pendientes: number;
  direccion_de_compra: { nombre: string; direccion: string; telefono: string | null; indicacion: string };
  tipo_cambio: number | null;
};

/** PENDIENTE (esperando el paquete), RECIBIDA (llegó a Miami) o CANCELADA. */
export type Prealerta = {
  id: number;
  tienda: string;
  transportista_ext: string | null;
  tracking: string;
  contenido: string;
  valor_usd: number;
  categoria: string | null;
  tiene_factura: boolean;
  estado: 'PENDIENTE' | 'RECIBIDA' | 'CANCELADA';
  guia_id: string | null;
  creada_en: string;
};

export type Paquete = {
  id: number;
  codigo: string;
  estado: string;
  estado_publico: string | null;
  tienda: string | null;
  contenido: string | null;
  categoria: string | null;
  tiene_foto: boolean;
  peso_cobrable_kg: number;
  importe_usd: number;
  importe_bs_hoy: number | null;
  pagado: boolean;
  recibido_en: string;
};

export type Evento = { estado: string; nombre: string; ocurrido_en: string };
export type DetallePaquete = Paquete & {
  tracking: string | null;
  peso_real_kg: number;
  peso_volumetrico_kg: number | null;
  embarque: { codigo: string; modalidad: string } | null;
  factura_id: number | null;
  /** Los tramos: el casillero y, si fue a otra ciudad, la courier del interior. */
  rastreo: { empresa: string; guia?: string | null; eventos: Evento[] }[];
};

export const ESTADO_PAQUETE: Record<string, { texto: string; tono: 'azul' | 'amarillo' | 'verde' | 'gris' | 'marca' }> = {
  EN_MIAMI: { texto: 'En Miami', tono: 'azul' },
  EMBARCADO: { texto: 'Salió de Miami', tono: 'azul' },
  EN_ADUANA: { texto: 'En aduana', tono: 'amarillo' },
  LIBERADO: { texto: 'Liberado', tono: 'azul' },
  EN_BOLIVIA: { texto: 'En Bolivia', tono: 'azul' },
  EN_CAMINO: { texto: 'En camino a tu sucursal', tono: 'azul' },
  LISTO: { texto: 'Listo para retirar', tono: 'verde' },
  EN_REPARTO: { texto: 'En reparto', tono: 'marca' },
  ENTREGADO: { texto: 'Entregado', tono: 'gris' },
};

/** Se puede mandar a otra ciudad cuando ya está en Bolivia camino a la sucursal o listo (y pagado). */
export const SE_MANDA_AL_INTERIOR = ['EN_CAMINO', 'LISTO'];

export const usd = (n: number | null | undefined) => (n == null ? '—' : `USD ${n.toLocaleString('es-BO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`);
