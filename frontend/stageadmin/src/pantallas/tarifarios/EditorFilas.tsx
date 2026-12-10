import { useState } from 'react';
import { Aviso, Boton, Icono } from '@comun/ui/basicos';

export type Fila = Record<string, number | null>;
export type ColumnaFila = { campo: string; titulo: string; opcional?: boolean; ayuda?: string };

const aTexto = (n: number | null | undefined) => (n == null ? '' : String(n).replace('.', ','));
const aNumero = (s: string) => (s.trim() === '' ? null : Number(s.replace(',', '.')));

/**
 * Tabla editable de tramos (rangos de peso de una ruta o tramos de km): agregar, quitar y guardar
 * todo junto (el backend reemplaza los anteriores y valida que no se superpongan).
 */
export function EditorFilas({
  filas,
  columnas,
  nueva,
  errores,
  guardando,
  onGuardar,
}: {
  filas: Fila[];
  columnas: ColumnaFila[];
  nueva: (ultima: Fila | undefined) => Fila;
  errores: Record<string, string>;
  guardando: boolean;
  onGuardar: (filas: Fila[]) => void;
}) {
  const [texto, setTexto] = useState<Record<string, string>[]>(() => filas.map((f) => Object.fromEntries(columnas.map((c) => [c.campo, aTexto(f[c.campo])]))));
  const numericas = () => texto.map((f) => Object.fromEntries(columnas.map((c) => [c.campo, aNumero(f[c.campo] ?? '')])) as Fila);
  const cambiar = (i: number, campo: string, valor: string) => setTexto(texto.map((f, j) => (j === i ? { ...f, [campo]: valor } : f)));
  const agregar = () => {
    const n = nueva(numericas().at(-1));
    setTexto([...texto, Object.fromEntries(columnas.map((c) => [c.campo, aTexto(n[c.campo])]))]);
  };

  return (
    <div className="space-y-3">
      {errores.filas && <Aviso>{errores.filas}</Aviso>}
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead>
            <tr className="text-left text-xs text-tenue">
              {columnas.map((c) => (
                <th key={c.campo} className="px-1 pb-1 font-medium" title={c.ayuda}>
                  {c.titulo}
                </th>
              ))}
              <th />
            </tr>
          </thead>
          <tbody>
            {texto.map((f, i) => (
              <tr key={i}>
                {columnas.map((c) => {
                  const error = errores[`filas.${i}.${c.campo}`];
                  return (
                    <td key={c.campo} className="p-1 align-top">
                      <input
                        inputMode="decimal"
                        aria-label={`${c.titulo} fila ${i + 1}`}
                        placeholder={c.opcional ? '∞' : '0'}
                        value={f[c.campo]}
                        onChange={(e) => cambiar(i, c.campo, e.target.value)}
                        title={error}
                        aria-invalid={!!error}
                        className={`w-full min-w-20 rounded-marca border bg-superficie px-2 py-1.5 text-right outline-none focus:ring-2 focus:ring-marca/30 ${error ? 'border-peligro' : 'border-borde'}`}
                      />
                    </td>
                  );
                })}
                <td className="p-1">
                  <button onClick={() => setTexto(texto.filter((_, j) => j !== i))} className="rounded-marca p-1.5 text-tenue hover:bg-fondo hover:text-peligro" aria-label={`Quitar fila ${i + 1}`}>
                    <Icono nombre="delete" />
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {texto.length === 0 && <p className="text-sm text-tenue">Sin precios todavía. Agregá el primer tramo.</p>}
      <div className="flex justify-between gap-2">
        <Boton variante="secundario" icono="add" onClick={agregar}>
          Agregar tramo
        </Boton>
        <Boton icono="save" cargando={guardando} disabled={texto.length === 0} onClick={() => onGuardar(numericas())}>
          Guardar precios
        </Boton>
      </div>
    </div>
  );
}
