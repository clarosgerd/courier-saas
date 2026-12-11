import { render } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router';
import { vi } from 'vitest';
import { App } from '@/App';
import { SesionProvider } from '@/auth/sesion';
import { MarcaProvider } from '@comun/marca/contexto';
import { AvisosProvider } from '@comun/ui/aviso';

export type Ruta = (req: Request) => Response | Promise<Response>;
export const json = (cuerpo: unknown, status = 200) => new Response(JSON.stringify(cuerpo), { status, headers: { 'Content-Type': 'application/json' } });

export const perfil = (permisos: string[], extra = {}) => ({
  id: 1,
  name: 'María Salinas',
  email: 'maria@demo.test',
  role: 'admin',
  roles: ['admin'],
  debe_cambiar_password: false,
  permisos,
  permisos_por_sucursal: {},
  sucursales: [],
  ...extra,
});

/** API falsa: `rutas['METODO /api/...']`; las llamadas quedan en `llamadas` con su cuerpo JSON. */
export function apiFalsa(rutas: Record<string, Ruta>) {
  const llamadas: { clave: string; cuerpo: unknown; url: URL }[] = [];
  rutas['GET /api/web/inicio'] ??= () => json({ data: { marca: null } });
  vi.stubGlobal('fetch', async (entrada: RequestInfo, init?: RequestInit) => {
    const req = entrada instanceof Request ? entrada : new Request(new URL(String(entrada), 'http://demo.test'), init);
    const url = new URL(req.url);
    const clave = `${req.method} ${url.pathname}`;
    // Multipart (archivos): el cuerpo queda como objeto campo → valor (los archivos, como File).
    if ((req.headers.get('content-type') ?? '').includes('multipart/form-data')) {
      llamadas.push({ clave, url, cuerpo: Object.fromEntries((await req.clone().formData()).entries()) });
      return rutas[clave]?.(req) ?? json({ message: `sin ruta ${clave}` }, 404);
    }
    const texto = req.method === 'GET' ? '' : await req.clone().text();
    llamadas.push({ clave, url, cuerpo: texto ? JSON.parse(texto) : undefined });
    return rutas[clave]?.(req) ?? json({ message: `sin ruta ${clave}` }, 404);
  });
  return llamadas;
}

/** La app entera ya logueada (token guardado y `/api/me` con esos permisos), en la ruta dada. */
export function montarLogueado(ruta: string, rutas: Record<string, Ruta>, permisos = ['empresa.configurar', 'tablero.ver']) {
  localStorage.setItem('stageadmin.token', 'tok');
  rutas['GET /api/me'] ??= () => json(perfil(permisos));
  const llamadas = apiFalsa(rutas);
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={[ruta]}>
        <MarcaProvider>
          <SesionProvider>
            <AvisosProvider>
              <App />
            </AvisosProvider>
          </SesionProvider>
        </MarcaProvider>
      </MemoryRouter>
    </QueryClientProvider>,
  );
  return llamadas;
}
