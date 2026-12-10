import { Insignia } from '@comun/ui/Tabla';

/** `Reclamos::json` como lo ve el cliente (las fechas, 'Y-m-d H:i' en hora de Bolivia). */
export type Reclamo = {
  id: string;
  numero: number;
  guia: { id: string; numero: string } | null;
  tipo: { codigo: string; nombre: string };
  estado: { codigo: EstadoReclamo; nombre: string };
  monto_reclamado: number;
  monto_aprobado: number | null;
  tope_asegurado: number | null;
  plazo_respuesta: string | null;
  plazo_vencido: boolean;
  creado_en: string | null;
};

export type ReclamoDetalle = Reclamo & {
  descripcion: string;
  resolucion: string | null;
  datos_bancarios: { banco?: string; cuenta?: string; titular?: string; documento?: string } | null;
  pagado_en: string | null;
  timeline: {
    id: string;
    tipo: 'ESTADO' | 'MENSAJE' | 'FOTO' | 'DOCUMENTO';
    autor: 'CLIENTE' | 'EMPRESA';
    texto: string | null;
    archivo: { nombre: string; mime: string } | null;
    fecha: string | null;
  }[];
};

export type EstadoReclamo = 'RECIBIDO' | 'EN_REVISION' | 'APROBADO' | 'RECHAZADO' | 'PAGADO';

export const TIPOS = [
  { codigo: 'PERDIDA', nombre: 'Pérdida', detalle: 'El paquete no llegó' },
  { codigo: 'DANO', nombre: 'Daño', detalle: 'Llegó roto o dañado (adjunta al menos una foto)' },
  { codigo: 'DEMORA', nombre: 'Demora', detalle: 'Llegó tarde' },
  { codigo: 'FALTANTE', nombre: 'Faltante de piezas', detalle: 'Faltan piezas o contenido' },
  { codigo: 'COBRO', nombre: 'Cobro incorrecto', detalle: 'Te cobraron de más' },
] as const;

export const TONO_ESTADO: Record<EstadoReclamo, 'azul' | 'amarillo' | 'verde' | 'rojo' | 'gris'> = {
  RECIBIDO: 'azul',
  EN_REVISION: 'amarillo',
  APROBADO: 'verde',
  RECHAZADO: 'rojo',
  PAGADO: 'verde',
};

export const EstadoReclamoInsignia = ({ r }: { r: Pick<Reclamo, 'estado'> }) => <Insignia tono={TONO_ESTADO[r.estado.codigo] ?? 'gris'}>{r.estado.nombre}</Insignia>;
