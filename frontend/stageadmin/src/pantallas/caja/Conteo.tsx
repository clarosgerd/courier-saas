import { useState } from 'react';
import { Campo } from '@comun/ui/basicos';
import { bs } from '@comun/ui/formato';

export const DENOMINACIONES = ['200', '100', '50', '20', '10', '5', '2', '1', '0.5', '0.2', '0.1'];
export type Denominaciones = Record<string, number>;

const etiqueta = (d: string) => (Number(d) < 1 ? `${Math.round(Number(d) * 100)} ctv.` : `Bs ${d}`);

/** Suma del conteo por denominación, redondeada a centavos. */
export const sumaConteo = (c: Denominaciones) => Math.round(Object.entries(c).reduce((t, [d, n]) => t + Number(d) * n, 0) * 100) / 100;

/**
 * Conteo opcional por billete y moneda. Si se usa, el total sale de acá y el backend exige que
 * coincida con el monto.
 */
export function ConteoEfectivo({ valor, onCambiar }: { valor: Denominaciones; onCambiar: (c: Denominaciones) => void }) {
  const [texto, setTexto] = useState<Record<string, string>>(() => Object.fromEntries(Object.entries(valor).map(([d, n]) => [d, String(n)])));
  const cambiar = (d: string, s: string) => {
    const nuevo = { ...texto, [d]: s.replace(/\D/g, '') };
    setTexto(nuevo);
    onCambiar(Object.fromEntries(Object.entries(nuevo).filter(([, v]) => v !== '' && Number(v) > 0).map(([k, v]) => [k, Number(v)])));
  };
  return (
    <div className="space-y-2">
      <div className="grid grid-cols-3 gap-2 sm:grid-cols-4">
        {DENOMINACIONES.map((d) => (
          <Campo key={d} etiqueta={etiqueta(d)} inputMode="numeric" placeholder="0" value={texto[d] ?? ''} onChange={(e) => cambiar(d, e.target.value)} />
        ))}
      </div>
      <p className="text-right text-sm">
        Total contado: <b>{bs(sumaConteo(valor))}</b>
      </p>
    </div>
  );
}
