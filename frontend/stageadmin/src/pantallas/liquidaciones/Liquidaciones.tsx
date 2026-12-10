import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Selector } from '@comun/ui/campos';
import { bs, diaCorto, hoy } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Paginador } from '@comun/ui/Paginador';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type ClienteBreve = { id: number; codigo: string | null; nombre: string };
type Resumen = { id: number; cliente: ClienteBreve | null; sucursal: { id: number; abreviatura: string } | null; desde: string; hasta: string; guias: number; total_cobrado: number; comision: number; neto: number; estado: 'BORRADOR' | 'APROBADA' | 'PAGADA'; created_at: string | null };
type Detalle = Resumen & {
  detalle_guias: { id: number; numero: string; destinatario: string | null; entregada_en: string | null; importe_cod: number; comision: number }[];
  generada_por: string | null;
  aprobada_por: string | null;
  aprobada_en: string | null;
  pagada_por: string | null;
  pagada_en: string | null;
  medio_pago: string | null;
  comprobante: string | null;
  comprobante_url: string | null;
  observaciones: string | null;
};
type Pendiente = { cliente_id: number; cliente: ClienteBreve; sucursal: { id: number; abreviatura: string } | null; guias: number; total_cobrado: number };

const ESTADO: Record<Resumen['estado'], ['amarillo' | 'azul' | 'verde', string]> = { BORRADOR: ['amarillo', 'Borrador'], APROBADA: ['azul', 'Aprobada'], PAGADA: ['verde', 'Pagada'] };
const primeroDelMes = () => `${hoy().slice(0, 8)}01`;

type Seccion = 'pendientes' | 'liquidaciones';

/** ADM-14 Liquidaciones COD: lo cobrado contra entrega que hay que devolver a cada remitente, menos la comisión. */
export function Liquidaciones() {
  const [seccion, setSeccion] = useState<Seccion>('pendientes');
  const [abierta, setAbierta] = useState<number | null>(null);
  return (
    <>
      <Encabezado titulo="Liquidaciones COD" subtitulo="Lo cobrado contra entrega se liquida a cada remitente menos la comisión: generar, aprobar y pagar con comprobante." />
      <Pestanas
        actual={seccion}
        onCambiar={setSeccion}
        pestanas={[
          { valor: 'pendientes', texto: 'Por liquidar' },
          { valor: 'liquidaciones', texto: 'Liquidaciones' },
        ]}
      />
      {seccion === 'pendientes' ? (
        <Pendientes
          onGenerada={(id) => {
            setSeccion('liquidaciones');
            setAbierta(id);
          }}
          onLote={() => setSeccion('liquidaciones')}
        />
      ) : (
        <Lista onAbrir={setAbierta} />
      )}
      {abierta && <FichaLiquidacion id={abierta} onCerrar={() => setAbierta(null)} />}
    </>
  );
}

function Pendientes({ onGenerada, onLote }: { onGenerada: (id: number) => void; onLote: () => void }) {
  const sucursales = useSucursales();
  const [hasta, setHasta] = useState(hoy());
  const [sucursal, setSucursal] = useState('');
  const [generar, setGenerar] = useState<Pendiente | 'lote' | null>(null);
  const q = useQuery({
    queryKey: ['liquidaciones', 'pendientes', hasta, sucursal],
    queryFn: async () => (await datos(api.GET('/liquidaciones-cod/pendientes', { params: { query: { hasta, ...(sucursal ? { sucursal_id: sucursal } : {}) } as never } }))).data as unknown as Pendiente[],
  });
  const total = (q.data ?? []).reduce((t, p) => t + p.total_cobrado, 0);

  return (
    <div className="space-y-5">
      <Panel
        titulo="Cobros contra entrega sin liquidar"
        subtitulo="Guías COD entregadas y cobradas que todavía no están en ninguna liquidación."
        accion={
          <Boton icono="playlist_add" disabled={!q.data?.length} onClick={() => setGenerar('lote')}>
            Generar en lote
          </Boton>
        }
      >
        <div className="mb-4 grid gap-3 sm:grid-cols-[12rem_12rem]">
          <Campo etiqueta="Cobrado hasta" type="date" value={hasta} onChange={(e) => setHasta(e.target.value)} />
          <Selector etiqueta="Sucursal" value={sucursal} vacio="Todas" onChange={(e) => setSucursal(e.target.value)} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: s.abreviatura }))} />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <>
            {q.data.length > 0 && (
              <p className="mb-3 text-sm">
                {q.data.length} remitente(s) con <b>{bs(total)}</b> por liquidar.
              </p>
            )}
            <Tabla
              filas={q.data}
              clave={(p) => p.cliente_id}
              vacio="No hay cobros contra entrega pendientes de liquidar."
              columnas={[
                {
                  titulo: 'Remitente',
                  celda: (p) => (
                    <div>
                      <b>{p.cliente.nombre}</b>
                      <small className="block text-tenue">{[p.cliente.codigo, p.sucursal?.abreviatura].filter(Boolean).join(' · ')}</small>
                    </div>
                  ),
                },
                { titulo: 'Guías', className: 'text-right', celda: (p) => p.guias },
                { titulo: 'Cobrado', className: 'text-right', celda: (p) => <b>{bs(p.total_cobrado)}</b> },
                {
                  titulo: '',
                  className: 'text-right',
                  celda: (p) => (
                    <Boton variante="secundario" onClick={() => setGenerar(p)}>
                      Generar
                    </Boton>
                  ),
                },
              ]}
            />
          </>
        )}
      </Panel>
      {generar && (
        <Generar
          p={generar === 'lote' ? null : generar}
          hasta={hasta}
          onCerrar={() => setGenerar(null)}
          onListo={(id) => {
            setGenerar(null);
            if (id) onGenerada(id);
            else onLote();
          }}
        />
      )}
    </div>
  );
}

function Generar({ p, hasta, onCerrar, onListo }: { p: Pendiente | null; hasta: string; onCerrar: () => void; onListo: (id: number | null) => void }) {
  const [f, setF] = useState({ desde: primeroDelMes(), hasta });
  const g = useGuardar(
    async () =>
      p
        ? ((await datos(api.POST('/liquidaciones-cod', { body: { cliente_id: p.cliente_id, ...f } as never }))) as unknown as { data: Resumen | Resumen[] })
        : ((await datos(api.POST('/liquidaciones-cod/lote', { body: f as never }))) as unknown as { data: Resumen | Resumen[] }),
    {
      invalidar: [['liquidaciones']],
      exito: (r) => (Array.isArray(r.data) ? `${r.data.length} liquidación(es) generada(s) en borrador` : 'Liquidación generada en borrador'),
      alTerminar: (r) => onListo(Array.isArray(r.data) ? null : r.data.id),
    },
  );
  return (
    <Modal
      abierto
      titulo={p ? `Liquidar a ${p.cliente.nombre}` : 'Generar liquidaciones en lote'}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="check" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
            Generar borrador{p ? '' : 'es'}
          </Boton>
        </>
      }
    >
      <p className="text-sm text-tenue">{p ? 'Entran las guías cobradas en el período.' : 'Una liquidación por cada remitente con cobros en el período.'} Quedan en borrador para revisar antes de aprobar.</p>
      <Grilla>
        <Campo etiqueta="Desde *" type="date" value={f.desde} onChange={(e) => setF({ ...f, desde: e.target.value })} error={g.errores.desde} />
        <Campo etiqueta="Hasta *" type="date" value={f.hasta} onChange={(e) => setF({ ...f, hasta: e.target.value })} error={g.errores.hasta} />
      </Grilla>
      {g.errores.cliente_id && <Aviso>{g.errores.cliente_id}</Aviso>}
    </Modal>
  );
}

function Lista({ onAbrir }: { onAbrir: (id: number) => void }) {
  const sucursales = useSucursales();
  const [filtro, setFiltro] = useState({ estado: '', sucursal_id: '' });
  const [page, setPage] = useState(1);
  const q = useQuery({
    queryKey: ['liquidaciones', { ...filtro, page }],
    placeholderData: keepPreviousData,
    queryFn: async () => {
      const query = { ...Object.fromEntries(Object.entries(filtro).filter(([, v]) => v)), page };
      return (await datos(api.GET('/liquidaciones-cod', { params: { query: query as never } }))) as unknown as { data: Resumen[]; meta: { current_page: number; last_page: number; total: number } };
    },
  });
  const set = (k: keyof typeof filtro) => (e: React.ChangeEvent<HTMLSelectElement>) => {
    setFiltro({ ...filtro, [k]: e.target.value });
    setPage(1);
  };
  return (
    <Panel>
      <div className="mb-4 grid gap-3 sm:grid-cols-[12rem_12rem]">
        <Selector etiqueta="Estado" value={filtro.estado} vacio="Todos" onChange={set('estado')} opciones={Object.entries(ESTADO).map(([valor, [, texto]]) => ({ valor, texto }))} />
        <Selector etiqueta="Sucursal" value={filtro.sucursal_id} vacio="Todas" onChange={set('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: s.abreviatura }))} />
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <>
          <Tabla
            filas={q.data.data}
            clave={(l) => l.id}
            onFila={(l) => onAbrir(l.id)}
            vacio="No hay liquidaciones."
            columnas={[
              {
                titulo: 'Remitente',
                celda: (l) => (
                  <div>
                    <b>{l.cliente?.nombre ?? '—'}</b>
                    <small className="block text-tenue">
                      #{l.id} · {diaCorto(l.desde)} – {diaCorto(l.hasta)}
                    </small>
                  </div>
                ),
              },
              { titulo: 'Guías', className: 'text-right', celda: (l) => l.guias },
              { titulo: 'Cobrado', className: 'text-right', celda: (l) => bs(l.total_cobrado) },
              { titulo: 'Comisión', className: 'text-right', celda: (l) => <span className="text-tenue">{bs(l.comision)}</span> },
              { titulo: 'A pagar', className: 'text-right', celda: (l) => <b>{bs(l.neto)}</b> },
              { titulo: 'Estado', celda: (l) => <Insignia tono={ESTADO[l.estado][0]}>{ESTADO[l.estado][1]}</Insignia> },
            ]}
          />
          <Paginador meta={q.data.meta} pagina={page} onPagina={setPage} nombre="liquidaciones" />
        </>
      )}
    </Panel>
  );
}

function FichaLiquidacion({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const [pagando, setPagando] = useState(false);
  const q = useQuery({
    queryKey: ['liquidaciones', 'ficha', id],
    queryFn: async () => (await datos(api.GET('/liquidaciones-cod/{liquidacion}', { params: { path: { liquidacion: id } as never } }))).data as unknown as Detalle,
  });
  const invalidar = [['liquidaciones']];
  const aprobar = useGuardar(() => datos(api.POST('/liquidaciones-cod/{liquidacion}/aprobar', { params: { path: { liquidacion: id } as never } })), { invalidar, exito: 'Liquidación aprobada' });
  const descartar = useGuardar(() => datos(api.DELETE('/liquidaciones-cod/{liquidacion}', { params: { path: { liquidacion: id } as never } })), { invalidar, exito: 'Borrador descartado: las guías vuelven a quedar pendientes', alTerminar: onCerrar });
  const l = q.data;

  return (
    <Modal abierto lateral ancho="max-w-3xl" titulo={l ? `Liquidación #${l.id} · ${l.cliente?.nombre ?? ''}` : 'Liquidación'} onCerrar={onCerrar}>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {l && (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <Insignia tono={ESTADO[l.estado][0]}>{ESTADO[l.estado][1]}</Insignia>
            <span className="text-sm text-tenue">
              {diaCorto(l.desde)} – {diaCorto(l.hasta)}
            </span>
            <span className="ml-auto flex gap-2">
              {l.estado === 'BORRADOR' && (
                <>
                  <Boton variante="fantasma" icono="delete" cargando={descartar.isPending} onClick={() => descartar.mutate(undefined)}>
                    Descartar
                  </Boton>
                  <Boton icono="check" cargando={aprobar.isPending} onClick={() => aprobar.mutate(undefined)}>
                    Aprobar
                  </Boton>
                </>
              )}
              {l.estado === 'APROBADA' && (
                <Boton icono="payments" onClick={() => setPagando(true)}>
                  Marcar pagada
                </Boton>
              )}
            </span>
          </div>
          <div className="grid gap-3 sm:grid-cols-3">
            <Kpi icono="payments" etiqueta="Cobrado" valor={bs(l.total_cobrado)} detalle={`${l.guias} guías`} />
            <Kpi icono="percent" etiqueta="Comisión" valor={bs(l.comision)} tono="naranja" />
            <Kpi icono="send_money" etiqueta="A pagar al remitente" valor={bs(l.neto)} tono="verde" />
          </div>
          {l.estado === 'PAGADA' && (
            <Aviso tono="exito">
              Pagada {l.pagada_en ? `el ${diaCorto(l.pagada_en)}` : ''} por {l.medio_pago?.toLowerCase()} · comprobante {l.comprobante}
              {l.comprobante_url && (
                <>
                  {' · '}
                  <a href={l.comprobante_url} target="_blank" rel="noreferrer" className="underline">
                    ver
                  </a>
                </>
              )}
              {l.pagada_por && ` · ${l.pagada_por}`}
            </Aviso>
          )}
          <Panel titulo="Guías">
            <Tabla
              filas={l.detalle_guias}
              clave={(g) => g.id}
              columnas={[
                { titulo: 'Guía', celda: (g) => <b>{g.numero}</b> },
                { titulo: 'Destinatario', celda: (g) => g.destinatario ?? '—' },
                { titulo: 'Entregada', celda: (g) => (g.entregada_en ? diaCorto(g.entregada_en) : '—') },
                { titulo: 'Cobrado', className: 'text-right', celda: (g) => bs(g.importe_cod) },
                { titulo: 'Comisión', className: 'text-right', celda: (g) => <span className="text-tenue">{bs(g.comision)}</span> },
              ]}
            />
          </Panel>
          <p className="text-xs text-tenue">
            {[l.generada_por && `Generada por ${l.generada_por}`, l.aprobada_por && `aprobada por ${l.aprobada_por}${l.aprobada_en ? ` el ${diaCorto(l.aprobada_en)}` : ''}`].filter(Boolean).join(', ')}
          </p>
          {pagando && <Pagar l={l} onCerrar={() => setPagando(false)} />}
        </>
      )}
    </Modal>
  );
}

function Pagar({ l, onCerrar }: { l: Detalle; onCerrar: () => void }) {
  const [f, setF] = useState({ medio: 'TRANSFERENCIA', comprobante: '', comprobante_url: '', observaciones: '' });
  const g = useGuardar(
    () => datos(api.POST('/liquidaciones-cod/{liquidacion}/pagar', { params: { path: { liquidacion: l.id } as never }, body: { ...f, comprobante_url: f.comprobante_url || null, observaciones: f.observaciones || null } as never })),
    { invalidar: [['liquidaciones']], exito: 'Liquidación pagada', alTerminar: onCerrar },
  );
  const e = g.errores;
  return (
    <Modal
      abierto
      titulo={`Pagar ${bs(l.neto)} a ${l.cliente?.nombre ?? 'el remitente'}`}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="check" cargando={g.isPending} disabled={!f.comprobante.trim()} onClick={() => g.mutate(undefined)}>
            Marcar pagada
          </Boton>
        </>
      }
    >
      <Grilla>
        <Selector
          etiqueta="Medio *"
          value={f.medio}
          onChange={(x) => setF({ ...f, medio: x.target.value })}
          opciones={[
            { valor: 'TRANSFERENCIA', texto: 'Transferencia' },
            { valor: 'EFECTIVO', texto: 'Efectivo' },
            { valor: 'QR', texto: 'QR' },
            { valor: 'CHEQUE', texto: 'Cheque' },
          ]}
          error={e.medio}
        />
        <Campo etiqueta="Nro. de comprobante *" value={f.comprobante} onChange={(x) => setF({ ...f, comprobante: x.target.value })} error={e.comprobante} />
      </Grilla>
      <Campo etiqueta="Enlace al comprobante" type="url" placeholder="https://…" value={f.comprobante_url} onChange={(x) => setF({ ...f, comprobante_url: x.target.value })} error={e.comprobante_url} />
      <AreaTexto etiqueta="Observaciones" value={f.observaciones} onChange={(x) => setF({ ...f, observaciones: x.target.value })} error={e.observaciones} />
    </Modal>
  );
}
