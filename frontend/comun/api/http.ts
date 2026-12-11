import createClient, { type Middleware } from 'openapi-fetch';

/**
 * Conexión a la API de la empresa (mismo dominio que la app: `/api/...`), común a StageADMIN y
 * StageCLI. Cada app la crea con su contrato (`paths` de su `schema.d.ts`) y su propia clave de token,
 * así una sesión del portal del cliente no pisa la del panel de la empresa.
 */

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

export function mensajePorEstado(status: number): string {
  if (status === 403) return 'No tenés permiso para esto.';
  if (status === 404) return 'No lo encontramos.';
  if (status === 429) return 'Demasiados intentos. Esperá un momento y probá de nuevo.';
  if (status >= 500) return 'Algo falló en el servidor. Probá de nuevo en un rato.';
  return 'No se pudo completar la operación.';
}

type Opciones = {
  /** Clave del token en `localStorage`. */
  claveToken: string;
  /** Evento de `window` que se dispara cuando la API responde 401 (sesión vencida o revocada). */
  eventoSesionVencida: string;
  /** Rutas públicas cuyo 401/422 no cierra la sesión (el ingreso), relativas a `/api`. */
  publicas?: string[];
};

export function crearConexion<Paths extends object>({ claveToken, eventoSesionVencida, publicas = [] }: Opciones) {
  const token = {
    leer: () => localStorage.getItem(claveToken),
    guardar: (t: string) => localStorage.setItem(claveToken, t),
    borrar: () => localStorage.removeItem(claveToken),
  };
  const cabeceras = (): Record<string, string> => {
    const t = token.leer();
    return { Accept: 'application/json', ...(t ? { Authorization: `Bearer ${t}` } : {}) };
  };

  const autenticacion: Middleware = {
    onRequest({ request }) {
      Object.entries(cabeceras()).forEach(([k, v]) => request.headers.set(k, v));
      return request;
    },
    onResponse({ response, request }) {
      if (response.status === 401 && !publicas.some((p) => request.url.endsWith(`/api${p}`))) {
        token.borrar();
        window.dispatchEvent(new Event(eventoSesionVencida));
      }
      return response;
    },
  };

  // `fetch` se busca en cada llamada (no al crear el cliente) para poder simularlo en las pruebas.
  const api = createClient<Paths>({ baseUrl: `${window.location.origin}/api`, fetch: (r) => globalThis.fetch(r) });
  api.use(autenticacion);

  /**
   * POST multipart con varios campos (los null/undefined no se mandan; los booleanos van como 1/0). Una
   * lista de archivos va como `campo[]`; un campo anidado se pasa con la clave ya armada (`datos[banco]`).
   */
  async function enviarFormulario<T = unknown>(ruta: string, campos: Record<string, string | number | boolean | File | File[] | null | undefined>): Promise<T> {
    const fd = new FormData();
    Object.entries(campos).forEach(([k, v]) => {
      if (v === null || v === undefined) return;
      if (Array.isArray(v)) return v.forEach((f) => fd.append(`${k}[]`, f));
      fd.append(k, v instanceof File ? v : typeof v === 'boolean' ? (v ? '1' : '0') : String(v));
    });
    const r = await globalThis.fetch(`${window.location.origin}/api${ruta}`, { method: 'POST', body: fd, headers: cabeceras() });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new ErrorApi(r.status, j.message ?? mensajePorEstado(r.status), j.errors ?? {}, j.codigo);
    return j as T;
  }

  /** Subir un archivo (multipart) a la API; devuelve el JSON de la respuesta o lanza `ErrorApi`. */
  const subir = <T = unknown>(ruta: string, campo: string, archivo: File): Promise<T> => enviarFormulario<T>(ruta, { [campo]: archivo });

  /** Descargar un archivo protegido (PDF, Excel) y abrirlo/bajarlo con su nombre. */
  async function descargar(ruta: string, nombre: string): Promise<void> {
    const t = token.leer();
    const r = await globalThis.fetch(`${window.location.origin}/api${ruta}`, { headers: t ? { Authorization: `Bearer ${t}` } : {} });
    if (!r.ok) throw new ErrorApi(r.status, mensajePorEstado(r.status));
    const url = URL.createObjectURL(await r.blob());
    const a = Object.assign(document.createElement('a'), { href: url, download: nombre });
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 10_000);
  }

  /** Un archivo protegido como URL local (para un <img> o <audio>); hay que liberarla con `URL.revokeObjectURL`. */
  async function urlArchivo(ruta: string): Promise<string> {
    const t = token.leer();
    const r = await globalThis.fetch(`${window.location.origin}/api${ruta}`, { headers: t ? { Authorization: `Bearer ${t}` } : {} });
    if (!r.ok) throw new ErrorApi(r.status, mensajePorEstado(r.status));
    return URL.createObjectURL(await r.blob());
  }

  return { api, token, enviarFormulario, subir, descargar, urlArchivo };
}

/**
 * Un UUID v4 para `Idempotency-Key`. `crypto.randomUUID` solo existe en contextos seguros (https o
 * localhost): en una demo por http se arma con `getRandomValues`, que está siempre.
 */
export function idUnico(): string {
  if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  const b = crypto.getRandomValues(new Uint8Array(16));
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}
