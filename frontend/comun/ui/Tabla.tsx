import type { ReactNode } from 'react';
import { Vacio } from './basicos';

export type Columna<T> = { titulo: string; celda: (fila: T) => ReactNode; className?: string };

/** Tabla simple con encabezado fijo; `onFila` hace clickeables las filas. */
export function Tabla<T>({
  filas,
  columnas,
  clave,
  onFila,
  vacio = 'No hay registros.',
}: {
  filas: T[];
  columnas: Columna<T>[];
  clave: (f: T) => string | number;
  onFila?: (f: T) => void;
  vacio?: string;
}) {
  if (!filas.length) return <Vacio texto={vacio} />;
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead className="border-b border-borde text-xs tracking-wide text-tenue uppercase">
          <tr>
            {columnas.map((c) => (
              <th key={c.titulo} className={`px-3 py-2 font-semibold ${c.className ?? ''}`}>
                {c.titulo}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-borde">
          {filas.map((f) => (
            <tr key={clave(f)} onClick={onFila ? () => onFila(f) : undefined} className={onFila ? 'cursor-pointer hover:bg-fondo' : ''}>
              {columnas.map((c) => (
                <td key={c.titulo} className={`px-3 py-2.5 ${c.className ?? ''}`}>
                  {c.celda(f)}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

const TONOS = {
  verde: 'bg-exito/10 text-exito',
  gris: 'bg-fondo text-tenue',
  rojo: 'bg-peligro/10 text-peligro',
  amarillo: 'bg-alerta/15 text-tinta',
  azul: 'bg-info/10 text-info',
  marca: 'bg-marca/10 text-marca-texto',
};

export function Insignia({ tono = 'gris', children }: { tono?: keyof typeof TONOS; children: ReactNode }) {
  return <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ${TONOS[tono]}`}>{children}</span>;
}
