import { useState, type ReactNode } from 'react';
import type { paths } from '@/api/schema';
import { Icono } from '@comun/ui/basicos';
import { bs } from '@comun/ui/formato';

export type Cotizacion = paths['/cli/cotizar']['post']['responses']['200']['content']['application/json']['data'];
export type OpcionServicio = Cotizacion['servicios'][number];

const MOTIVOS: Record<string, string> = {
  SIN_TARIFA: 'No hace esa ruta',
  SIN_SEGURO: 'No admite seguro',
  SIN_COBERTURA: 'No llegamos a esa zona todavía',
  EXCEDE_PESO: 'Excede el peso',
};

/** "Llega el jueves 21". */
export const llega = (iso: string | null | undefined) =>
  iso ? `Llega el ${new Date(`${iso.slice(0, 10)}T12:00:00`).toLocaleDateString('es-BO', { weekday: 'long', day: 'numeric', timeZone: 'America/La_Paz' })}` : 'Sin plazo comprometido';

/** Tarjeta de un servicio cotizado: total en grande, fecha estimada y el desglose plegable. */
export function TarjetaServicio({ opcion, elegido, onElegir, accion }: { opcion: OpcionServicio; elegido?: boolean; onElegir?: () => void; accion?: ReactNode }) {
  const [abierto, setAbierto] = useState(false);
  const d = opcion.desglose;
  const seguro = Number(d?.seguro ?? 0);
  return (
    <article
      className={`flex flex-col gap-3 rounded-marca border bg-superficie p-4 shadow-tarjeta ${elegido ? 'border-marca ring-2 ring-marca/30' : 'border-borde'} ${opcion.disponible ? '' : 'opacity-60'}`}
      aria-label={opcion.servicio.nombre}
    >
      <div className="flex items-start justify-between gap-3">
        <div>
          <b className="block">{opcion.servicio.nombre}</b>
          <small className="text-tenue">{opcion.disponible ? llega(opcion.fecha_estimada) : (MOTIVOS[opcion.motivo ?? ''] ?? 'No disponible')}</small>
        </div>
        {opcion.disponible && <b className="text-2xl whitespace-nowrap">{bs(opcion.total)}</b>}
      </div>
      {opcion.aviso && <p className="text-sm text-peligro">{opcion.aviso}</p>}
      {opcion.zona_extendida && opcion.disponible && <p className="text-xs text-tenue">Incluye el recargo por zona extendida.</p>}
      {opcion.disponible && d && (
        <>
          <button type="button" onClick={() => setAbierto(!abierto)} className="flex items-center gap-1 self-start text-sm text-marca-texto" aria-expanded={abierto}>
            <Icono nombre={abierto ? 'expand_less' : 'expand_more'} /> Ver desglose
          </button>
          {abierto && (
            <dl className="space-y-1 text-sm">
              <Fila t="Flete" v={d.flete} />
              {d.recargos.map((r) => (
                <Fila key={r.codigo} t={r.nombre} v={Number(r.importe)} />
              ))}
              {seguro > 0 && <Fila t="Seguro" v={seguro} />}
              <p className="pt-1 text-xs text-tenue">
                Peso cobrado: {opcion.peso_tarifable_kg} kg{opcion.peso_volumetrico_kg != null && ` (real ${opcion.peso_real_kg} kg, volumétrico ${opcion.peso_volumetrico_kg} kg)`}
              </p>
            </dl>
          )}
        </>
      )}
      {onElegir && opcion.disponible && (
        <label className="flex cursor-pointer items-center gap-2 text-sm font-semibold">
          <input type="radio" name="servicio" checked={!!elegido} onChange={onElegir} className="size-4 accent-[var(--brand-primary)]" />
          Elegir {opcion.servicio.nombre}
        </label>
      )}
      {accion}
    </article>
  );
}

function Fila({ t, v }: { t: string; v: number | null }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="text-tenue">{t}</dt>
      <dd>{bs(v)}</dd>
    </div>
  );
}
