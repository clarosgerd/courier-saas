import { useState } from 'react';
import { Link } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Cargando, Icono, Vacio } from '@comun/ui/basicos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Insignia } from '@comun/ui/Tabla';
import { fechaHora } from './util';

/** `Cupones::json` para el cliente (sin datos de la venta). */
export type CuponCliente = {
  id: string;
  codigo: string;
  tipo: 'SALDO' | 'ENVIO' | 'DESCUENTO';
  valor_texto: string;
  vigente_desde: string;
  vigente_hasta: string | null;
  estado: string;
  usos: number;
  monto_usado: number;
  saldo: number | null;
  envios_restantes: number | null;
  avance: number | null;
  restricciones: { servicio: string | null; peso_max_kg: number | null; monto_minimo: number; usos_max_por_cliente: number | null };
  descripcion: string | null;
  usos_detalle: { fecha: string | null; guia: { id: string; numero: string }; monto: number }[];
};

const TIPOS = { SALDO: 'Saldo', ENVIO: 'Envíos', DESCUENTO: 'Descuento' } as const;
const ESTADOS: Record<string, { texto: string; tono: 'verde' | 'gris' | 'rojo' }> = {
  ACTIVO: { texto: 'Vigente', tono: 'verde' },
  AGOTADO: { texto: 'Agotado', tono: 'gris' },
  VENCIDO: { texto: 'Vencido', tono: 'gris' },
  ANULADO: { texto: 'Anulado', tono: 'rojo' },
};

/** Lo que le queda: "Bs 60,00 disponibles", "3 envíos disponibles" o el descuento. */
const restante = (c: CuponCliente) =>
  c.tipo === 'SALDO'
    ? `${bs(c.saldo)} disponibles`
    : c.tipo === 'ENVIO'
      ? `${c.envios_restantes} envío${c.envios_restantes === 1 ? '' : 's'} disponible${c.envios_restantes === 1 ? '' : 's'}`
      : `${c.valor_texto} de descuento`;

/** Mis cupones: tarjetas con código (copiar), saldo o envíos restantes, vigencia, condiciones y el historial de uso. */
export function Cupones() {
  const q = useQuery({ queryKey: ['cupones'], queryFn: async () => (await datos(api.GET('/cli/cupones'))).data as unknown as CuponCliente[] });
  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  if (q.data.length === 0) return <Vacio icono="confirmation_number" texto="No tienes cupones. Cuando la empresa te asigne uno, aparece aquí." />;
  const vigentes = q.data.filter((c) => c.estado === 'ACTIVO');
  const otros = q.data.filter((c) => c.estado !== 'ACTIVO');
  return (
    <div className="space-y-5">
      <p className="text-sm text-tenue">Usa el código en el último paso de "Enviar paquete", en la forma de pago.</p>
      <div className="grid gap-4 md:grid-cols-2">
        {vigentes.map((c) => (
          <Tarjeta key={c.id} c={c} />
        ))}
      </div>
      {otros.length > 0 && (
        <>
          <h2 className="pt-2 text-sm font-semibold text-tenue">Usados, vencidos o anulados</h2>
          <div className="grid gap-4 md:grid-cols-2">
            {otros.map((c) => (
              <Tarjeta key={c.id} c={c} />
            ))}
          </div>
        </>
      )}
    </div>
  );
}

function Tarjeta({ c }: { c: CuponCliente }) {
  const avisar = useAviso();
  const [historial, setHistorial] = useState(false);
  const estado = ESTADOS[c.estado] ?? { texto: c.estado, tono: 'gris' as const };
  const activo = c.estado === 'ACTIVO';
  const copiar = async () => {
    try {
      await navigator.clipboard.writeText(c.codigo);
      avisar('Código copiado');
    } catch {
      avisar('No se pudo copiar: anótalo a mano.', 'peligro');
    }
  };
  const condiciones = [
    c.restricciones.servicio && `Solo ${c.restricciones.servicio}`,
    c.restricciones.peso_max_kg != null && `Hasta ${c.restricciones.peso_max_kg} kg`,
    c.restricciones.monto_minimo > 0 && `Envíos desde ${bs(c.restricciones.monto_minimo)}`,
    c.restricciones.usos_max_por_cliente != null && `Máximo ${c.restricciones.usos_max_por_cliente} uso${c.restricciones.usos_max_por_cliente === 1 ? '' : 's'}`,
  ].filter(Boolean) as string[];

  return (
    <article aria-label={`Cupón ${c.codigo}`} className={`rounded-marca border border-borde bg-superficie p-5 shadow-tarjeta ${activo ? '' : 'opacity-70'}`}>
      <div className="flex items-start justify-between gap-3">
        <div>
          <small className="text-xs font-semibold tracking-wider text-tenue">{TIPOS[c.tipo].toUpperCase()}</small>
          <p className="text-2xl font-bold">{c.valor_texto}</p>
        </div>
        <Insignia tono={estado.tono}>{estado.texto}</Insignia>
      </div>
      <div className="mt-3 flex items-center gap-2">
        <code className="rounded-marca border border-dashed border-marca bg-marca/5 px-3 py-1.5 font-mono text-base font-semibold tracking-widest">{c.codigo}</code>
        {activo && <Boton variante="secundario" icono="content_copy" aria-label={`Copiar ${c.codigo}`} onClick={copiar} />}
      </div>
      {c.descripcion && <p className="mt-2 text-sm">{c.descripcion}</p>}
      {c.tipo !== 'DESCUENTO' && (
        <div className="mt-3">
          <div className="flex justify-between text-sm">
            <span>{restante(c)}</span>
            <span className="text-tenue">{Math.round((c.avance ?? 0) * 100)}% usado</span>
          </div>
          <div
            className="mt-1 h-2 overflow-hidden rounded-full bg-fondo"
            role="progressbar"
            aria-label="Uso del cupón"
            aria-valuenow={Math.round((c.avance ?? 0) * 100)}
            aria-valuemin={0}
            aria-valuemax={100}
          >
            <div className="h-full bg-marca" style={{ width: `${Math.min(100, (c.avance ?? 0) * 100)}%` }} />
          </div>
        </div>
      )}
      <p className="mt-3 text-xs text-tenue">
        <Icono nombre="event" className="mr-1 align-middle text-sm" />
        {c.vigente_hasta ? `Vigente hasta el ${diaCorto(c.vigente_hasta)}` : 'Sin vencimiento'}
        {condiciones.length > 0 && ` · ${condiciones.join(' · ')}`}
      </p>
      {c.usos_detalle.length > 0 && (
        <div className="mt-3 border-t border-borde pt-2">
          <button type="button" className="text-sm font-semibold text-marca-texto" aria-expanded={historial} onClick={() => setHistorial(!historial)}>
            {historial ? 'Ocultar' : 'Ver'} usos ({c.usos_detalle.length})
          </button>
          {historial && (
            <ul className="mt-2 divide-y divide-borde text-sm">
              {c.usos_detalle.map((u, i) => (
                <li key={i} className="flex justify-between gap-3 py-1.5">
                  <span>
                    <Link to={`/envios/${u.guia.id}`} className="font-semibold text-marca-texto hover:underline">
                      {u.guia.numero}
                    </Link>{' '}
                    <small className="text-tenue">{fechaHora(u.fecha)}</small>
                  </span>
                  <b>{bs(u.monto)}</b>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </article>
  );
}
