import { createContext, useContext, useEffect, useState, type ReactNode } from 'react';
import { aplicarMarca, cargarMarca, type Marca } from './marca';

const Contexto = createContext<Marca | null>(null);

/** Carga la marca publicada de la empresa una vez y la aplica a toda la app. */
export function MarcaProvider({ children }: { children: ReactNode }) {
  const [marca, setMarca] = useState<Marca | null>(null);
  useEffect(() => {
    cargarMarca().then((m) => {
      aplicarMarca(m);
      setMarca(m);
    });
  }, []);
  return <Contexto.Provider value={marca}>{children}</Contexto.Provider>;
}

export const useMarca = () => useContext(Contexto);
