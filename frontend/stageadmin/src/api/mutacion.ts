import { useState } from 'react';
import { useMutation, useQueryClient, type QueryKey } from '@tanstack/react-query';
import { useAviso } from '@/ui/aviso';
import { ErrorApi } from './cliente';

/**
 * Guardar algo y mostrar el resultado: los errores 422 quedan por campo (`errores.campo`) para los
 * formularios; el resto, como aviso. Invalida las consultas indicadas al terminar bien.
 */
export function useGuardar<TVars, TRes>(fn: (v: TVars) => Promise<TRes>, opciones: { invalidar?: QueryKey[]; exito?: string | ((r: TRes) => string); alTerminar?: (r: TRes) => void } = {}) {
  const qc = useQueryClient();
  const avisar = useAviso();
  const [errores, setErrores] = useState<Record<string, string>>({});
  const m = useMutation({
    mutationFn: (v: TVars) => {
      setErrores({});
      return fn(v);
    },
    onSuccess: (r) => {
      opciones.invalidar?.forEach((k) => qc.invalidateQueries({ queryKey: k }));
      if (opciones.exito) avisar(typeof opciones.exito === 'function' ? opciones.exito(r) : opciones.exito);
      opciones.alTerminar?.(r);
    },
    onError: (e) => {
      if (e instanceof ErrorApi && e.status === 422 && Object.keys(e.campos).length) {
        setErrores(Object.fromEntries(Object.entries(e.campos).map(([k, v]) => [k, v[0]])));
        avisar('Revisá los datos marcados.', 'peligro');
      } else avisar(e.message, 'peligro');
    },
  });
  return { ...m, errores, limpiarErrores: () => setErrores({}) };
}
