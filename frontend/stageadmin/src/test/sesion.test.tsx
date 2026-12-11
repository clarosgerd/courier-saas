import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { App } from '@/App';
import { SesionProvider } from '@/auth/sesion';
import { MarcaProvider } from '@comun/marca/contexto';

const perfil = (permisos: string[], extra = {}) => ({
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

type Ruta = (req: Request) => Response | Promise<Response>;
let rutas: Record<string, Ruta> = {};
const json = (cuerpo: unknown, status = 200) => new Response(JSON.stringify(cuerpo), { status, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
  rutas = { 'GET /api/web/inicio': () => json({ data: { marca: null } }) };
  vi.stubGlobal('fetch', async (entrada: RequestInfo, init?: RequestInit) => {
    const req = entrada instanceof Request ? entrada : new Request(new URL(String(entrada), 'http://demo.test'), init);
    const clave = `${req.method} ${new URL(req.url).pathname}`;
    return rutas[clave]?.(req) ?? json({ message: `sin ruta ${clave}` }, 404);
  });
});
afterEach(() => vi.unstubAllGlobals());

function montar() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={qc}>
      <MemoryRouter>
        <MarcaProvider>
          <SesionProvider>
            <App />
          </SesionProvider>
        </MarcaProvider>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('ingreso y menú', () => {
  it('muestra el error de credenciales de Laravel', async () => {
    rutas['POST /api/login'] = () => json({ message: 'Credenciales inválidas.', errors: { email: ['Credenciales inválidas.'] } }, 422);
    montar();
    await userEvent.type(screen.getByLabelText('Correo'), 'x@demo.test');
    await userEvent.type(screen.getByLabelText('Contraseña'), 'mala');
    await userEvent.click(screen.getByRole('button', { name: 'Ingresar' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Credenciales inválidas.');
  });

  it('entra, guarda el token y muestra solo el menú permitido', async () => {
    rutas['POST /api/login'] = () => json({ user: perfil(['caja.gestionar']), token: 'tok-1' });
    rutas['POST /api/logout'] = () => json({});
    montar();
    await userEvent.type(screen.getByLabelText('Correo'), 'maria@demo.test');
    await userEvent.type(screen.getByLabelText('Contraseña'), 'Clave2026x');
    await userEvent.click(screen.getByRole('button', { name: 'Ingresar' }));

    expect(await screen.findByText('Caja y arqueos')).toBeInTheDocument();
    expect(localStorage.getItem('stageadmin.token')).toBe('tok-1');
    expect(screen.queryByText('Tablero gerencial')).not.toBeInTheDocument();
    expect(screen.queryByText('Clientes')).not.toBeInTheDocument();

    await userEvent.click(screen.getByTitle('Salir'));
    expect(await screen.findByRole('button', { name: 'Ingresar' })).toBeInTheDocument();
    expect(localStorage.getItem('stageadmin.token')).toBeNull();
  });

  it('con contraseña temporal pide cambiarla', async () => {
    localStorage.setItem('stageadmin.token', 'tok-2');
    rutas['GET /api/me'] = (req) => {
      expect(req.headers.get('Authorization')).toBe('Bearer tok-2');
      return json(perfil([], { debe_cambiar_password: true }));
    };
    montar();
    expect(await screen.findByText('Elegí tu contraseña')).toBeInTheDocument();
  });

  it('si la API responde 401 vuelve al ingreso', async () => {
    localStorage.setItem('stageadmin.token', 'vencido');
    rutas['GET /api/me'] = () => json({ message: 'Unauthenticated.' }, 401);
    montar();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Ingresar' })).toBeInTheDocument());
    expect(localStorage.getItem('stageadmin.token')).toBeNull();
  });
});
