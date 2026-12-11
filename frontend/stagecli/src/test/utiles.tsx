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

/** `GET /cli/me` de un cliente (por defecto, una persona con la cuenta activa). */
export const perfil = (cliente: Record<string, unknown> = {}, usuario: Record<string, unknown> = {}) => {
  const estado = (cliente.estado as string) ?? 'ACTIVO';
  return {
    usuario: { id: '7', nombre: 'Carla Rojas', usuario: 'carla', email: 'carla@demo.test', celular: '+59171234521', cargo: '', area: '', es_admin: true, puede_credito: false, ...usuario },
    cliente: {
      id: '3',
      codigo: 'CLI-0003',
      tipo_persona: 'NATURAL',
      nombre: 'Carla Rojas',
      razon_social: '',
      nit: '',
      documento: null,
      email: 'carla@demo.test',
      celular: '+59171234521',
      modalidad_pago: 'CONTADO',
      estado,
      motivo_rechazo: null,
      ...cliente,
    },
    acceso: estado === 'ACTIVO' ? 'COMPLETO' : 'LIMITADO',
  };
};

export const inicioVacio = {
  data: { saludo: 'Hola, Carla', kpis: { activos: 0, entregados_mes: 0, con_incidencia: 0, saldo_por_pagar: 0 }, en_camino_hoy: [], activos: [], credito: null },
};

/** API falsa: `rutas['METODO /api/...']`; las llamadas quedan en `llamadas` con su cuerpo JSON. */
export function apiFalsa(rutas: Record<string, Ruta>) {
  const llamadas: { clave: string; cuerpo: unknown; url: URL; headers: Headers }[] = [];
  rutas['GET /api/web/inicio'] ??= () => json({ data: { marca: null } });
  vi.stubGlobal('fetch', async (entrada: RequestInfo, init?: RequestInit) => {
    const req = entrada instanceof Request ? entrada : new Request(new URL(String(entrada), 'http://demo.test'), init);
    const url = new URL(req.url);
    const clave = `${req.method} ${url.pathname}`;
    const texto = req.method === 'GET' ? '' : await req.clone().text();
    llamadas.push({ clave, url, headers: req.headers, cuerpo: texto ? JSON.parse(texto) : undefined });
    return rutas[clave]?.(req) ?? json({ message: `sin ruta ${clave}` }, 404);
  });
  return llamadas;
}

/** La app entera en una ruta, sin sesión. */
export function montar(ruta: string, rutas: Record<string, Ruta>) {
  const llamadas = apiFalsa(rutas);
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={[ruta]}>
        <MarcaProvider app="StageCLI">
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

/** La app ya logueada (token guardado y `/api/cli/me` con ese perfil). */
export function montarLogueado(ruta: string, rutas: Record<string, Ruta>, me = perfil()) {
  localStorage.setItem('stagecli.token', 'tok');
  rutas['GET /api/cli/me'] ??= () => json(me);
  return montar(ruta, rutas);
}
