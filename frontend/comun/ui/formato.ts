/** Formatos de Bolivia: Bs con coma decimal, fechas en hora de La Paz. */
const ZONA = 'America/La_Paz';

export const bs = (n: number | null | undefined, decimales = 2) => (n == null ? '—' : `Bs ${n.toLocaleString('es-BO', { minimumFractionDigits: decimales, maximumFractionDigits: decimales })}`);

/** Bs abreviado para KPIs: Bs 684K, Bs 1,2M. */
export const bsCorto = (n: number) => (n >= 1_000_000 ? `Bs ${(n / 1_000_000).toLocaleString('es-BO', { maximumFractionDigits: 1 })}M` : n >= 10_000 ? `Bs ${Math.round(n / 1000)}K` : bs(n, 0));

export const entero = (n: number | null | undefined) => (n == null ? '—' : n.toLocaleString('es-BO'));

export const pct = (n: number | null | undefined, decimales = 1) => (n == null ? '—' : `${n.toLocaleString('es-BO', { minimumFractionDigits: decimales, maximumFractionDigits: decimales })}%`);

/** `2026-12-08` → `08 dic` (según el navegador, es-BO da `08-dic` o `08 dic.`). */
export const diaCorto = (iso: string) => new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('es-BO', { day: '2-digit', month: 'short', timeZone: ZONA }).replace('.', '').replace('-', ' ');

/** Hoy en La Paz como `YYYY-MM-DD`. */
export const hoy = () => new Date().toLocaleDateString('en-CA', { timeZone: ZONA });

export const restarDias = (iso: string, dias: number) => {
  const d = new Date(`${iso}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() - dias);
  return d.toISOString().slice(0, 10);
};

/** Un instante ISO 8601 (con zona) en hora de La Paz: `10 dic, 14:30`. */
export const momento = (iso: string | null | undefined) => {
  if (!iso) return '—';
  const d = new Date(iso);
  const dia = d.toLocaleDateString('es-BO', { day: '2-digit', month: 'short', timeZone: ZONA }).replace('.', '').replace('-', ' ');
  return `${dia}, ${d.toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: ZONA })}`;
};
