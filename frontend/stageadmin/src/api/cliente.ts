import createClient, { type Middleware } from 'openapi-fetch';
import type { paths } from './schema';

/**
 * Cliente de la API de la empresa, tipado con el contrato `stageadmin-api.json`
 * (`npm run tipos` lo regenera). Mismo dominio que la app: `/api/...`.
 */
const CLAVE_TOKEN = 'stageadmin.token';

export const token = {
  leer: () => localStorage.getItem(CLAVE_TOKEN),
  guardar: (t: string) => localStorage.setItem(CLAVE_TOKEN, t),
  borrar: () => localStorage.removeItem(CLAVE_TOKEN),
};

/** Se dispara cuando la API responde 401: la sesión venció o la revocaron. */
export const SESION_VENCIDA = 'stageadmin:sesion-vencida';

const autenticacion: Middleware = {
  onRequest({ request }) {
    const t = token.leer();
    if (t) request.headers.set('Authorization', `Bearer ${t}`);
    request.headers.set('Accept', 'application/json');
    return request;
  },
  onResponse({ response, request }) {
    if (response.status === 401 && !request.url.endsWith('/api/login')) {
      token.borrar();
      window.dispatchEvent(new Event(SESION_VENCIDA));
    }
    return response;
  },
};

// `fetch` se busca en cada llamada (no al crear el cliente) para poder simularlo en las pruebas.
export const api = createClient<paths>({ baseUrl: `${window.location.origin}/api`, fetch: (r) => globalThis.fetch(r) });
api.use(autenticacion);

/** Error de la API con el mensaje y, si es 422, los errores por campo de Laravel. */
export class ErrorApi extends Error {
  constructor(
    public status: number,
    message: string,
    public campos: Record<string, string[]> = {},
    public codigo?: string,
  ) {
    super(message);
  }
}

type Respuesta<T> = { data?: T; error?: unknown; response: Response };

/** Devuelve `data` o lanza `ErrorApi` (para usar con TanStack Query). */
export async function datos<T>(p: Promise<Respuesta<T>>): Promise<T> {
  const { data, error, response } = await p;
  if (error !== undefined || !response.ok) {
    const e = (error ?? {}) as { message?: string; errors?: Record<string, string[]>; codigo?: string };
    throw new ErrorApi(response.status, e.message ?? mensajePorEstado(response.status), e.errors ?? {}, e.codigo);
  }
  return data as T;
}

function mensajePorEstado(status: number): string {
  if (status === 403) return 'No tenés permiso para esto.';
  if (status === 404) return 'No lo encontramos.';
  if (status >= 500) return 'Algo falló en el servidor. Probá de nuevo en un rato.';
  return 'No se pudo completar la operación.';
}

/** Subir un archivo (multipart) a la API; devuelve el JSON de la respuesta o lanza `ErrorApi`. */
export async function subir<T = unknown>(ruta: string, campo: string, archivo: File): Promise<T> {
  return enviarFormulario<T>(ruta, { [campo]: archivo });
}

/** POST multipart con varios campos (los null/undefined no se mandan; los booleanos van como 1/0). */
export async function enviarFormulario<T = unknown>(ruta: string, campos: Record<string, string | number | boolean | File | null | undefined>): Promise<T> {
  const fd = new FormData();
  Object.entries(campos).forEach(([k, v]) => {
    if (v === null || v === undefined) return;
    fd.append(k, v instanceof File ? v : typeof v === 'boolean' ? (v ? '1' : '0') : String(v));
  });
  const r = await globalThis.fetch(`${window.location.origin}/api${ruta}`, {
    method: 'POST',
    body: fd,
    headers: { Accept: 'application/json', ...(token.leer() ? { Authorization: `Bearer ${token.leer()}` } : {}) },
  });
  const j = await r.json().catch(() => ({}));
  if (!r.ok) throw new ErrorApi(r.status, j.message ?? mensajePorEstado(r.status), j.errors ?? {}, j.codigo);
  return j as T;
}

/** Descargar un archivo protegido (PDF, Excel) y abrirlo/bajarlo con su nombre. */
export async function descargar(ruta: string, nombre: string): Promise<void> {
  const r = await globalThis.fetch(`${window.location.origin}/api${ruta}`, { headers: token.leer() ? { Authorization: `Bearer ${token.leer()}` } : {} });
  if (!r.ok) throw new ErrorApi(r.status, mensajePorEstado(r.status));
  const url = URL.createObjectURL(await r.blob());
  const a = Object.assign(document.createElement('a'), { href: url, download: nombre });
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 10_000);
}
