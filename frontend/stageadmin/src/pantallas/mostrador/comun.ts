import { useQuery } from '@tanstack/react-query';
import { api, datos, ErrorApi, token } from '@/api/cliente';

export type SucursalMostrador = { id: number; nombre: string; abreviatura: string | null; ciudad_id: number | null; ciudad: string | null };
export type ServicioMostrador = { id: number; codigo: string; nombre: string; ambito: string; admite_seguro: boolean; peso_max_pieza_kg: number | null };
export type TipoEmbalaje = { codigo: string; descripcion: string; requiere_dimensiones: boolean; peso_maximo_kg: number | null };
export type CatalogoMostrador = {
  sucursales: SucursalMostrador[];
  sucursales_retiro: SucursalMostrador[];
  servicios: ServicioMostrador[];
  ciudades: { id: number; nombre: string }[];
  tipos_embalaje: TipoEmbalaje[];
};

/** Lo que necesita el formulario del mostrador (no pide permisos de administración). */
export function useCatalogoMostrador() {
  return useQuery({
    queryKey: ['mostrador', 'catalogo'],
    queryFn: async () => (await datos(api.GET('/mostrador/catalogo'))).data as unknown as CatalogoMostrador,
    staleTime: 10 * 60_000,
  });
}

export type ClienteMostrador = {
  id: number;
  codigo: string | null;
  tipo_persona: 'NATURAL' | 'CORPORATIVO';
  nombre: string;
  razon_social: string | null;
  documento: string | null;
  celular: string | null;
  estado: string;
  modalidad_pago: string | null;
  puede_enviar: boolean;
  saldo_a_favor: number;
};

export const MEDIOS = [
  { valor: 'EFECTIVO', texto: 'Efectivo' },
  { valor: 'QR', texto: 'QR (transferencia)' },
];

/** El cambio a devolver: lo recibido menos lo que se cobra (nunca negativo). */
export const cambioDe = (recibido: string, total: number) => {
  const r = Number(recibido);
  return recibido === '' || Number.isNaN(r) ? null : Math.round((r - total) * 100) / 100;
};

const espera = (ms: number) => new Promise((r) => setTimeout(r, ms));

/**
 * Abrir la etiqueta PDF de una guía. Se genera en cola: mientras responde 202 se reintenta. La
 * ventana se abre antes de esperar para que el navegador no la bloquee como emergente.
 */
export async function abrirEtiqueta(guiaId: string, intentos = 20): Promise<void> {
  const ventana = window.open('', '_blank');
  try {
    for (let i = 0; i < intentos; i++) {
      const r = await globalThis.fetch(`${window.location.origin}/api/shipments/${guiaId}/label`, {
        headers: { Accept: 'application/json', ...(token.leer() ? { Authorization: `Bearer ${token.leer()}` } : {}) },
      });
      if (r.status === 202) {
        await espera(1000);
        continue;
      }
      if (!r.ok) throw new ErrorApi(r.status, r.status === 403 ? 'No tenés permiso para imprimir la etiqueta.' : 'No se pudo abrir la etiqueta.');
      const url = URL.createObjectURL(await r.blob());
      if (ventana) ventana.location.href = url;
      else window.open(url, '_blank');
      setTimeout(() => URL.revokeObjectURL(url), 60_000);
      return;
    }
    throw new ErrorApi(202, 'La etiqueta todavía se está generando. Probá de nuevo en unos segundos.');
  } catch (e) {
    ventana?.close();
    throw e;
  }
}

/**
 * Leer el peso de una balanza por puerto serie (Web Serial, Chrome/Edge). Toma el primer número que
 * mande la balanza; si el navegador no lo soporta devuelve null.
 */
export const hayBalanza = () => typeof navigator !== 'undefined' && 'serial' in navigator;

type PuertoSerie = { open: (o: { baudRate: number }) => Promise<void>; close: () => Promise<void>; readable: ReadableStream<Uint8Array> | null };

export async function leerBalanza(): Promise<number | null> {
  if (!hayBalanza()) return null;
  const serie = (navigator as unknown as { serial: { requestPort: () => Promise<PuertoSerie> } }).serial;
  const puerto = await serie.requestPort();
  await puerto.open({ baudRate: 9600 });
  const lector = puerto.readable?.getReader();
  let texto = '';
  try {
    const limite = Date.now() + 5000;
    while (lector && Date.now() < limite) {
      const { value, done } = await lector.read();
      if (done) break;
      texto += new TextDecoder().decode(value);
      const m = texto.match(/(\d+(?:[.,]\d+)?)\s*(?:kg)?\s*[\r\n]/i);
      if (m) return Number(m[1].replace(',', '.'));
    }
    return null;
  } finally {
    await lector?.cancel().catch(() => {});
    lector?.releaseLock();
    await puerto.close().catch(() => {});
  }
}
