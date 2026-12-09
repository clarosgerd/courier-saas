import { Icono } from './basicos';

type Tono = 'azul' | 'verde' | 'naranja' | 'rojo';

const TONOS: Record<Tono, string> = {
  azul: 'bg-info/10 text-info',
  verde: 'bg-exito/10 text-exito',
  naranja: 'bg-acento/15 text-acento',
  rojo: 'bg-peligro/10 text-peligro',
};

/** Tarjeta de indicador (como `InternalKpi` del prototipo). */
export function Kpi({ icono, etiqueta, valor, detalle, tono = 'azul', tendencia }: { icono: string; etiqueta: string; valor: string; detalle?: string; tono?: Tono; tendencia?: number | null }) {
  return (
    <article className="rounded-marca border border-borde bg-superficie p-5 shadow-tarjeta">
      <div className="flex items-center gap-3">
        <span className={`grid size-10 place-items-center rounded-marca ${TONOS[tono]}`}>
          <Icono nombre={icono} className="text-xl" />
        </span>
        <small className="text-sm text-tenue">{etiqueta}</small>
      </div>
      <strong className="mt-3 block text-3xl font-bold">{valor}</strong>
      {(detalle || tendencia != null) && (
        <p className={`mt-1 text-sm ${tendencia == null ? 'text-tenue' : tendencia >= 0 ? 'text-exito' : 'text-peligro'}`}>
          {tendencia != null && <Icono nombre={tendencia >= 0 ? 'trending_up' : 'trending_down'} className="mr-1" />}
          {detalle}
        </p>
      )}
    </article>
  );
}
