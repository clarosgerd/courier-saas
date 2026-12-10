import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react';
import { aplicarMarca, cargarMarca, type Marca } from './marca';

const Contexto = createContext<Marca | null>(null);
const Recargar = createContext<() => void>(() => {});

/** Carga la marca publicada de la empresa y la aplica a toda la app; `recargar` la vuelve a traer. */
export function MarcaProvider({ app = 'StageADMIN', children }: { app?: string; children: ReactNode }) {
  const [marca, setMarca] = useState<Marca | null>(null);
  const [version, setVersion] = useState(0);
  useEffect(() => {
    let vigente = true;
    cargarMarca().then((m) => {
      if (!vigente) return;
      aplicarMarca(m, document.documentElement, app);
      setMarca(m);
    });
    return () => {
      vigente = false;
    };
  }, [version, app]);
  const recargar = useCallback(() => setVersion((v) => v + 1), []);
  return (
    <Recargar.Provider value={recargar}>
      <Contexto.Provider value={marca}>{children}</Contexto.Provider>
    </Recargar.Provider>
  );
}

export const useMarca = () => useContext(Contexto);

/** Volver a cargar y aplicar la marca publicada (después de publicar o restaurar en ADM-25). */
export const useRecargarMarca = () => useContext(Recargar);
