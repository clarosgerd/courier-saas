import { api, datos } from '@/api/cliente';

/** Resumen de la validación (`CargaMasivaCliente::resumen`). */
export type Resumen = { filas: number; validas: number; advertencias: number; errores: number; a_crear: number; total: number; aseguradas: number; qr_pendiente: number };

/** Una carga en la lista (`CargaMasivaController::json`). BORRADOR → PROCESANDO → COMPLETADA, o CANCELADA. */
export type Carga = {
  id: number;
  archivo: string;
  estado: 'BORRADOR' | 'PROCESANDO' | 'COMPLETADA' | 'CANCELADA';
  origen: { direccion_recojo_id: number | null; sucursal_origen_id: number | null };
  servicio_id: number | null;
  resumen: Resumen;
  progreso: { creadas: number; fallidas: number; total: number };
  tiene_etiquetas: boolean;
  creada_en: string | null;
  terminada_en: string | null;
};

export type Mensaje = { campo: string; tipo: 'ERROR' | 'ADVERTENCIA'; mensaje: string };
export type Fila = {
  id: number;
  fila: number;
  datos: Record<string, string | null>;
  estado: 'VALIDA' | 'ADVERTENCIA' | 'ERROR';
  mensajes: Mensaje[];
  total: number | null;
  guia: { id: string; numero: string } | null;
  error_creacion: string | null;
};
export type Columna = { clave: string; titulo: string; obligatoria: boolean };
export type DetalleCarga = Carga & { columnas: Columna[]; filas: Fila[] };

export const claveDetalle = (id: number | string, soloErrores = false) => ['carga-masiva', String(id), { soloErrores }];

export const traerDetalle = async (id: number | string, soloErrores = false) =>
  (await datos(api.GET('/cli/cargas-masivas/{carga}', { params: { path: { carga: Number(id) }, query: (soloErrores ? { solo_errores: 1 } : {}) as never } }))).data as unknown as DetalleCarga;

export const ESTADO_CARGA: Record<Carga['estado'], { texto: string; tono: 'gris' | 'azul' | 'verde' | 'rojo' }> = {
  BORRADOR: { texto: 'Revisando', tono: 'azul' },
  PROCESANDO: { texto: 'Creando guías', tono: 'azul' },
  COMPLETADA: { texto: 'Completada', tono: 'verde' },
  CANCELADA: { texto: 'Descartada', tono: 'gris' },
};
