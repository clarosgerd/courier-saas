import { createContext, useCallback, useContext, useState, type ReactNode } from 'react';
import { Icono } from './basicos';

type Aviso = { id: number; texto: string; tono: 'exito' | 'peligro' };
const Contexto = createContext<(texto: string, tono?: Aviso['tono']) => void>(() => undefined);

/** Avisos breves abajo a la derecha ("Guardado", "No se pudo…"). */
export function AvisosProvider({ children }: { children: ReactNode }) {
  const [avisos, setAvisos] = useState<Aviso[]>([]);
  const avisar = useCallback((texto: string, tono: Aviso['tono'] = 'exito') => {
    const id = Date.now() + Math.random();
    setAvisos((a) => [...a, { id, texto, tono }]);
    setTimeout(() => setAvisos((a) => a.filter((x) => x.id !== id)), 4000);
  }, []);
  return (
    <Contexto.Provider value={avisar}>
      {children}
      <div className="fixed right-6 bottom-6 z-50 space-y-2" aria-live="polite">
        {avisos.map((a) => (
          <div key={a.id} className={`flex items-center gap-2 rounded-marca px-4 py-3 text-sm text-white shadow-lg ${a.tono === 'exito' ? 'bg-tinta' : 'bg-peligro'}`}>
            <Icono nombre={a.tono === 'exito' ? 'check_circle' : 'error'} />
            {a.texto}
          </div>
        ))}
      </div>
    </Contexto.Provider>
  );
}

export const useAviso = () => useContext(Contexto);
