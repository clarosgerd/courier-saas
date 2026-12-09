import { Icono } from './basicos';

export type Cambio = { por: string | null; el: string; descripcion: string | null } | null;

const EVENTO: Record<string, string> = { created: 'alta', updated: 'edición', deleted: 'baja' };

/** "Último cambio: Ana, 08/12/2026 14:30" (de la auditoría). */
export function UltimoCambio({ cambio }: { cambio: Cambio }) {
  if (!cambio) return null;
  const fecha = new Date(cambio.el).toLocaleString('es-BO', { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/La_Paz' });
  return (
    <p className="flex items-center gap-1 text-xs text-tenue">
      <Icono nombre="history" className="text-sm" />
      Último cambio: {cambio.por ?? 'sistema'}, {fecha}
      {cambio.descripcion && ` · ${EVENTO[cambio.descripcion] ?? cambio.descripcion}`}
    </p>
  );
}
