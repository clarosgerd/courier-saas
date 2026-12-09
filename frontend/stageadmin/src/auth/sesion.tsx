import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, SESION_VENCIDA, token } from '@/api/cliente';
import type { paths } from '@/api/schema';

export type Perfil = paths['/me']['get']['responses']['200']['content']['application/json'];

type Sesion = {
  perfil: Perfil | null;
  cargando: boolean;
  ingresar: (email: string, password: string) => Promise<Perfil>;
  salir: () => Promise<void>;
  actualizar: (p: Perfil) => void;
  /** Tiene el permiso (en toda la empresa o en alguna sucursal). */
  puede: (permiso: string) => boolean;
};

const Contexto = createContext<Sesion | null>(null);

export function SesionProvider({ children }: { children: ReactNode }) {
  const qc = useQueryClient();
  const [hayToken, setHayToken] = useState(() => token.leer() !== null);

  const me = useQuery({
    queryKey: ['me'],
    queryFn: () => datos(api.GET('/me')),
    enabled: hayToken,
    staleTime: 5 * 60_000,
    retry: false,
  });

  useEffect(() => {
    const vencida = () => {
      setHayToken(false);
      qc.clear();
    };
    window.addEventListener(SESION_VENCIDA, vencida);
    return () => window.removeEventListener(SESION_VENCIDA, vencida);
  }, [qc]);

  const ingresar = useCallback(
    async (email: string, password: string) => {
      const r = await datos(api.POST('/login', { body: { email, password } }));
      token.guardar(r.token);
      qc.setQueryData(['me'], r.user);
      setHayToken(true);
      return r.user as Perfil;
    },
    [qc],
  );

  const salir = useCallback(async () => {
    await api.POST('/logout').catch(() => undefined);
    token.borrar();
    setHayToken(false);
    qc.clear();
  }, [qc]);

  const perfil = hayToken ? (me.data ?? null) : null;

  const valor = useMemo<Sesion>(
    () => ({
      perfil,
      cargando: hayToken && me.isPending,
      ingresar,
      salir,
      actualizar: (p) => qc.setQueryData(['me'], p),
      puede: (permiso) => !!perfil && ((perfil.permisos ?? []).includes(permiso) || permiso in (perfil.permisos_por_sucursal ?? {})),
    }),
    [perfil, hayToken, me.isPending, ingresar, salir, qc],
  );

  return <Contexto.Provider value={valor}>{children}</Contexto.Provider>;
}

export function useSesion(): Sesion {
  const s = useContext(Contexto);
  if (!s) throw new Error('useSesion fuera de SesionProvider');
  return s;
}

/** Admin: por rol principal o adicional. Solo un admin edita roles y da el rol admin. */
export function useEsAdmin(): boolean {
  const { perfil } = useSesion();
  const p = perfil as unknown as { role?: string; roles?: string[] } | null;
  return p?.role === 'admin' || !!p?.roles?.includes('admin');
}
