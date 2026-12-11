import { useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { useSesion } from '@/auth/sesion';
import { Encabezado } from '@/ui/Shell';
import { Aviso, Boton, Campo, Cargando, Panel, Vacio } from '@comun/ui/basicos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Paginador } from '@comun/ui/Paginador';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { Cupones } from './Cupones';
import { EstadoCuenta } from './EstadoCuenta';
import { fechaHora, useAbrirFactura } from './util';

type PagoFila = paths['/cli/pagos']['get']['responses']['200']['content']['application/json']['data'][number];
type FacturaFila = paths['/cli/facturas']['get']['responses']['200']['content']['application/json']['data'][number];
type SaldoFavor = paths['/cli/saldo-a-favor']['get']['responses']['200']['content']['application/json']['data'];
type Pestana = 'cuenta' | 'pagos' | 'facturas' | 'cupones';

const CONCEPTOS: Record<string, string> = { FLETE: 'Envío', COD: 'Contra entrega', ABONO_CC: 'Pago de saldo', VENTA_CUPON: 'Compra de cupón' };
const MEDIOS: Record<string, string> = { QR: 'QR', EFECTIVO: 'Efectivo', TARJETA: 'Tarjeta', TRANSFERENCIA: 'Transferencia', SALDO_FAVOR: 'Saldo a favor', CUPON: 'Cupón' };
const ESTADOS_FACTURA: Record<string, { texto: string; tono: 'verde' | 'amarillo' | 'rojo' }> = {
  EMITIDA: { texto: 'Emitida', tono: 'verde' },
  PENDIENTE: { texto: 'En proceso', tono: 'amarillo' },
  ENVIADA: { texto: 'En proceso', tono: 'amarillo' },
  RECHAZADA: { texto: 'Rechazada', tono: 'rojo' },
};

/**
 * CLI-15 · Pagos y facturas. A crédito, primero el estado de cuenta (saldo, vencido, disponible y
 * "Pagar saldo con QR"); para todos, los pagos hechos, las facturas con su PDF, los cupones y el
 * saldo a favor (lo que la empresa le debe, que se usa al pagar un envío).
 */
export function Pagos() {
  const { perfil } = useSesion();
  const credito = perfil?.cliente.modalidad_pago === 'CREDITO';
  const [params, setParams] = useSearchParams();
  const pedida = params.get('ver') as Pestana | null;
  const pestana: Pestana = pedida && (pedida !== 'cuenta' || credito) ? pedida : credito ? 'cuenta' : 'pagos';
  const inicial: Pestana = credito ? 'cuenta' : 'pagos';

  return (
    <div className="space-y-5">
      <Encabezado titulo="Pagos y facturas" subtitulo={credito ? 'Tu cuenta a crédito, tus pagos y tus facturas' : 'Tus pagos, facturas y cupones'} />
      <SaldoAFavor />
      <Pestanas<Pestana>
        actual={pestana}
        onCambiar={(v) => setParams(v === inicial ? {} : { ver: v }, { replace: true })}
        pestanas={[
          ...(credito ? [{ valor: 'cuenta' as const, texto: 'Estado de cuenta' }] : []),
          { valor: 'pagos', texto: 'Pagos' },
          { valor: 'facturas', texto: 'Facturas' },
          { valor: 'cupones', texto: 'Mis cupones' },
        ]}
      />
      {pestana === 'cuenta' ? <EstadoCuenta /> : pestana === 'pagos' ? <MisPagos /> : pestana === 'facturas' ? <MisFacturas /> : <Cupones />}
    </div>
  );
}

/** Solo si hay saldo a favor: cuánto y de dónde salió. */
function SaldoAFavor() {
  const q = useQuery({ queryKey: ['saldo-a-favor'], queryFn: async () => (await datos(api.GET('/cli/saldo-a-favor'))).data as SaldoFavor });
  const [viendo, setViendo] = useState(false);
  if (!q.data || q.data.saldo_a_favor <= 0) return null;
  return (
    <>
      <Aviso tono="exito">
        Tienes <b>{bs(q.data.saldo_a_favor)}</b> de saldo a favor: se usa al pagar tu próximo envío.{' '}
        <button type="button" className="font-semibold underline" onClick={() => setViendo(true)}>
          Ver movimientos
        </button>
      </Aviso>
      <Modal abierto={viendo} onCerrar={() => setViendo(false)} titulo="Saldo a favor">
        <ul className="divide-y divide-borde text-sm">
          {q.data.movimientos.map((m, i) => (
            <li key={i} className="flex items-start justify-between gap-3 py-2">
              <span>
                <span className="block">{m.descripcion ?? m.tipo}</span>
                <small className="text-tenue">
                  {fechaHora(m.fecha)}
                  {m.guia && ` · ${m.guia}`}
                </small>
              </span>
              <b className={m.importe < 0 ? 'text-exito' : ''}>{bs(Math.abs(m.importe))}</b>
            </li>
          ))}
        </ul>
      </Modal>
    </>
  );
}

/** Filtro de fechas en la URL (`desde`, `hasta`), compartido por pagos y facturas. */
function useRango() {
  const [params, setParams] = useSearchParams();
  const desde = params.get('desde') ?? '';
  const hasta = params.get('hasta') ?? '';
  const pagina = Number(params.get('pagina') ?? 1);
  const poner = (cambios: Record<string, string>) => {
    const p = new URLSearchParams(params);
    Object.entries(cambios).forEach(([k, v]) => (v ? p.set(k, v) : p.delete(k)));
    if (!('pagina' in cambios)) p.delete('pagina');
    setParams(p, { replace: true });
  };
  const consulta = Object.fromEntries(Object.entries({ desde, hasta }).filter(([, v]) => v));
  const filtros = (
    <div className="mb-4 grid grid-cols-2 gap-3 sm:max-w-md">
      <Campo etiqueta="Desde" name="desde" type="date" value={desde} max={hasta || undefined} onChange={(e) => poner({ desde: e.target.value })} />
      <Campo etiqueta="Hasta" name="hasta" type="date" value={hasta} min={desde || undefined} onChange={(e) => poner({ hasta: e.target.value })} />
    </div>
  );
  return { consulta, pagina, filtros, irA: (p: number) => poner({ pagina: String(p) }) };
}

function MisPagos() {
  const { consulta, pagina, filtros, irA } = useRango();
  const q = useQuery({
    queryKey: ['pagos', consulta, pagina],
    queryFn: () => datos(api.GET('/cli/pagos', { params: { query: { ...consulta, page: pagina } as never } })),
    placeholderData: keepPreviousData,
  });
  const filas = q.data?.data ?? [];
  const guia = (p: PagoFila) =>
    p.guia ? (
      <Link to={`/envios/${p.guia.id}`} className="font-semibold text-marca-texto hover:underline">
        {p.guia.numero}
      </Link>
    ) : (
      '—'
    );

  return (
    <Panel>
      {filtros}
      {q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : (
        <>
          <div className="hidden md:block">
            <Tabla
              filas={filas}
              clave={(p) => p.id}
              vacio="No hay pagos en esas fechas."
              columnas={[
                { titulo: 'Fecha', celda: (p) => fechaHora(p.fecha) },
                { titulo: 'Concepto', celda: (p) => CONCEPTOS[p.concepto] ?? p.concepto },
                { titulo: 'Guía', celda: guia },
                { titulo: 'Medio', celda: (p) => MEDIOS[p.medio] ?? p.medio },
                { titulo: 'Importe', celda: (p) => <b>{bs(p.importe)}</b>, className: 'text-right' },
              ]}
            />
          </div>
          <ul className="divide-y divide-borde md:hidden" aria-label="Pagos">
            {filas.length === 0 && <Vacio texto="No hay pagos en esas fechas." />}
            {filas.map((p) => (
              <li key={p.id} className="flex items-start justify-between gap-3 py-3 text-sm">
                <span>
                  <b className="block">{CONCEPTOS[p.concepto] ?? p.concepto}</b>
                  <small className="text-tenue">
                    {fechaHora(p.fecha)} · {MEDIOS[p.medio] ?? p.medio}
                    {p.guia && ` · ${p.guia.numero}`}
                  </small>
                </span>
                <b>{bs(p.importe)}</b>
              </li>
            ))}
          </ul>
          <Paginador meta={q.data.meta} pagina={pagina} onPagina={irA} nombre="pagos" />
        </>
      )}
    </Panel>
  );
}

function MisFacturas() {
  const { consulta, pagina, filtros, irA } = useRango();
  const { abrir, abriendo } = useAbrirFactura();
  const q = useQuery({
    queryKey: ['facturas', consulta, pagina],
    queryFn: () => datos(api.GET('/cli/facturas', { params: { query: { ...consulta, page: pagina } as never } })),
    placeholderData: keepPreviousData,
  });
  const filas = q.data?.data ?? [];
  const estado = (f: FacturaFila) => {
    const e = ESTADOS_FACTURA[f.estado] ?? { texto: f.estado, tono: 'amarillo' as const };
    return <Insignia tono={e.tono}>{e.texto}</Insignia>;
  };
  const detalle = (f: FacturaFila) => (f.tipo === 'AGRUPADA' && f.periodo ? `Corte ${f.periodo}` : `${f.guias} guía${f.guias === 1 ? '' : 's'}`);
  const pdf = (f: FacturaFila) =>
    f.tiene_pdf ? (
      <Boton variante="secundario" icono="picture_as_pdf" cargando={abriendo === f.id} onClick={() => abrir(f.id)} aria-label={`PDF de la factura ${f.numero ?? f.id}`}>
        PDF
      </Boton>
    ) : null;

  return (
    <Panel>
      {filtros}
      {q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : (
        <>
          <div className="hidden md:block">
            <Tabla
              filas={filas}
              clave={(f) => f.id}
              vacio="No hay facturas en esas fechas."
              columnas={[
                { titulo: 'Fecha', celda: (f) => (f.fecha ? diaCorto(f.fecha) : '—') },
                { titulo: 'Número', celda: (f) => <b>{f.numero ?? '—'}</b> },
                { titulo: 'Detalle', celda: detalle },
                { titulo: 'Estado', celda: estado },
                { titulo: 'Importe', celda: (f) => <b>{bs(f.importe)}</b>, className: 'text-right' },
                { titulo: '', celda: pdf, className: 'text-right' },
              ]}
            />
          </div>
          <ul className="divide-y divide-borde md:hidden" aria-label="Facturas">
            {filas.length === 0 && <Vacio texto="No hay facturas en esas fechas." />}
            {filas.map((f) => (
              <li key={f.id} className="flex items-center justify-between gap-3 py-3 text-sm">
                <span className="min-w-0 flex-1">
                  <b className="block">
                    N.º {f.numero ?? '—'} · {bs(f.importe)}
                  </b>
                  <small className="text-tenue">
                    {f.fecha ? diaCorto(f.fecha) : '—'} · {detalle(f)}
                  </small>
                </span>
                {estado(f)}
                {pdf(f)}
              </li>
            ))}
          </ul>
          <Paginador meta={q.data.meta} pagina={pagina} onPagina={irA} nombre="facturas" />
        </>
      )}
    </Panel>
  );
}
