/** Formatos de Bolivia: Bs con coma decimal, fechas en hora de La Paz. */
const ZONA = 'America/La_Paz';

export const bs = (n: number | null | undefined, decimales = 2) => (n == null ? '—' : `Bs ${n.toLocaleString('es-BO', { minimumFractionDigits: decimales, maximumFractionDigits: decimales })}`);

/** Bs abreviado para KPIs: Bs 684K, Bs 1,2M. */
export const bsCorto = (n: number) => (n >= 1_000_000 ? `Bs ${(n / 1_000_000).toLocaleString('es-BO', { maximumFractionDigits: 1 })}M` : n >= 10_000 ? `Bs ${Math.round(n / 1000)}K` : bs(n, 0));

export const entero = (n: number | null | undefined) => (n == null ? '—' : n.toLocaleString('es-BO'));

export const pct = (n: number | null | undefined, decimales = 1) => (n == null ? '—' : `${n.toLocaleString('es-BO', { minimumFractionDigits: decimales, maximumFractionDigits: decimales })}%`);

/*
 * Fechas que manda la API (convención en docs/guia-desarrolladores.md):
 * - sin zona (`2026-12-10`, `2026-12-10 14:30`): ya están en hora de La Paz y se muestran tal cual;
 *   así llegan las horas de pared (ventanas de recojo) y los instantes que el backend ya convirtió;
 * - con zona (`2026-12-10T18:30:00+00:00`, `…Z`): es un instante y se pasa a hora de La Paz.
 */
const CON_ZONA = /[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}(:?\d{2})?)$/;
const PARTES = new Intl.DateTimeFormat('en-CA', { timeZone: ZONA, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });

/** Fecha (`YYYY-MM-DD`) y hora (`HH:MM`, o null si no trae) en La Paz. */
export const enLaPaz = (valor: string): { fecha: string; hora: string | null } => {
  if (!CON_ZONA.test(valor)) return { fecha: valor.slice(0, 10), hora: valor.length > 10 ? valor.slice(11, 16) : null };
  // `+00` sin minutos (Postgres) no lo entienden todos los navegadores.
  const p = Object.fromEntries(PARTES.formatToParts(new Date(valor.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00'))).map((x) => [x.type, x.value]));
  return { fecha: `${p.year}-${p.month}-${p.day}`, hora: `${p.hour}:${p.minute}` };
};

/** `2026-12-08` → `08 dic` (según el navegador, es-BO da `08-dic` o `08 dic.`). */
export const diaCorto = (valor: string) =>
  new Date(`${enLaPaz(valor).fecha}T12:00:00`).toLocaleDateString('es-BO', { day: '2-digit', month: 'short', timeZone: ZONA }).replace('.', '').replace('-', ' ');

/** `08/12/2026`. */
export const fechaNum = (valor: string | null | undefined) => {
  if (!valor) return '—';
  const { fecha } = enLaPaz(valor);
  return `${fecha.slice(8, 10)}/${fecha.slice(5, 7)}/${fecha.slice(0, 4)}`;
};

/** `08/12 14:30`, o `08/12/2026 14:30` con `anio`. */
export const fechaHora = (valor: string | null | undefined, { anio = false, vacio = '—' }: { anio?: boolean; vacio?: string } = {}) => {
  if (!valor) return vacio;
  const { fecha, hora } = enLaPaz(valor);
  return `${fecha.slice(8, 10)}/${fecha.slice(5, 7)}${anio ? `/${fecha.slice(0, 4)}` : ''}${hora ? ` ${hora}` : ''}`;
};

/** Solo la hora en La Paz: `14:30`. */
export const hora = (valor: string | null | undefined) => (valor ? (enLaPaz(valor).hora ?? '—') : '—');

/** Hoy en La Paz como `YYYY-MM-DD`. */
export const hoy = () => new Date().toLocaleDateString('en-CA', { timeZone: ZONA });

export const restarDias = (iso: string, dias: number) => {
  const d = new Date(`${iso}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() - dias);
  return d.toISOString().slice(0, 10);
};

/** Un instante en hora de La Paz: `10 dic, 14:30`. */
export const momento = (valor: string | null | undefined) => {
  if (!valor) return '—';
  const { hora: h } = enLaPaz(valor);
  return h ? `${diaCorto(valor)}, ${h}` : diaCorto(valor);
};
