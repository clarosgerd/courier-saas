import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, ErrorApi, SESION_VENCIDA, token } from '@/api/cliente';
import type { paths } from '@/api/schema';

/** `GET /cli/me`: el usuario, su cuenta de cliente y si tiene acceso COMPLETO o LIMITADO. */
export type Perfil = paths['/cli/me']['get']['responses']['200']['content']['application/json'];
/** Lo que devuelven el ingreso y la verificación del registro: el perfil más el token. */
export type SesionNueva = Perfil & { token: string; expira_en: string };

type Sesion = {
  perfil: Perfil | null;
  cargando: boolean;
  /** Por qué se cerró la sesión sin que el usuario saliera (cuenta sin acceso al portal). */
  motivo: string | null;
  /** Guarda la sesión que devolvió `/cli/acceso` o `/cli/registro/verificar`. */
  iniciar: (s: SesionNueva) => void;
  salir: () => Promise<void>;
  /** La cuenta está ACTIVA: puede usar todo el portal (si no, solo cotizar). */
  activa: boolean;
};

const Contexto = createContext<Sesion | null>(null);

export function SesionProvider({ children }: { children: ReactNode }) {
  const qc = useQueryClient();
  const [hayToken, setHayToken] = useState(() => token.leer() !== null);

  const me = useQuery({
    queryKey: ['me'],
    queryFn: () => datos(api.GET('/cli/me')),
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

  // Un usuario sin cuenta de cliente activa (p. ej. personal de la empresa) no puede usar el portal.
  const sinCuenta = me.error instanceof ErrorApi && me.error.status === 403;
  useEffect(() => {
    if (sinCuenta) token.borrar();
  }, [sinCuenta]);

  const iniciar = useCallback(
    ({ token: t, ...perfil }: SesionNueva) => {
      token.guardar(t);
      qc.setQueryData(['me'], { usuario: perfil.usuario, cliente: perfil.cliente, acceso: perfil.acceso });
      setHayToken(true);
    },
    [qc],
  );

  const salir = useCallback(async () => {
    await api.POST('/cli/logout').catch(() => undefined);
    token.borrar();
    setHayToken(false);
    qc.clear();
  }, [qc]);

  const perfil = hayToken && !sinCuenta ? (me.data ?? null) : null;

  const valor = useMemo<Sesion>(
    () => ({
      perfil,
      cargando: hayToken && me.isPending,
      motivo: sinCuenta ? (me.error as ErrorApi).message : null,
      iniciar,
      salir,
      activa: perfil?.acceso === 'COMPLETO',
    }),
    [perfil, hayToken, me.isPending, me.error, sinCuenta, iniciar, salir],
  );

  return <Contexto.Provider value={valor}>{children}</Contexto.Provider>;
}

export function useSesion(): Sesion {
  const s = useContext(Contexto);
  if (!s) throw new Error('useSesion fuera de SesionProvider');
  return s;
}
