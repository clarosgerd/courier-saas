import type { ReactNode } from 'react';
import { Icono } from '@comun/ui/basicos';
import type { Borrador } from './borrador';

/** Lo que recibe cada paso del asistente. */
export type PropsPaso = { b: Borrador; cambiar: (parcial: Partial<Borrador>) => void; errores: Record<string, string> };

/** Una opción grande para elegir (recojo o sucursal, domicilio o sucursal, medio de pago). */
export function Opcion({ elegida, onElegir, icono, titulo, detalle, nombre }: { elegida: boolean; onElegir: () => void; icono: string; titulo: string; detalle?: ReactNode; nombre: string }) {
  return (
    <label className={`flex cursor-pointer items-start gap-3 rounded-marca border p-4 ${elegida ? 'border-marca bg-marca/5 ring-1 ring-marca/30' : 'border-borde hover:bg-fondo'}`}>
      <input type="radio" name={nombre} checked={elegida} onChange={onElegir} className="sr-only" />
      <span className={`grid size-10 shrink-0 place-items-center rounded-marca ${elegida ? 'bg-marca text-sobre-marca' : 'bg-fondo text-tenue'}`}>
        <Icono nombre={icono} />
      </span>
      <span className="min-w-0">
        <b className="block text-sm">{titulo}</b>
        {detalle && <small className="block text-sm text-tenue">{detalle}</small>}
      </span>
    </label>
  );
}

/** Errores de un prefijo sin el prefijo (`entrega.direccion.calle` → `calle`). */
export const erroresDe = (errores: Record<string, string>, prefijo: string) =>
  Object.fromEntries(
    Object.entries(errores)
      .filter(([k]) => k.startsWith(prefijo))
      .map(([k, v]) => [k.slice(prefijo.length), v]),
  );
