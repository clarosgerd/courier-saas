import { useState, type FormEvent } from 'react';
import { Link, Route, Routes, useNavigate, useSearchParams } from 'react-router';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { existe } from '@/rutas';
import { EstadoGuia } from '@/ui/estado';
import { Encabezado } from '@/ui/Shell';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, clasesBoton, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Paginador } from '@comun/ui/Paginador';
import { Tabla } from '@comun/ui/Tabla';
import { Detalle } from './Detalle';
import { Devolucion } from './Devolucion';

export type EnvioFila = paths['/cli/envios']['get']['responses']['200']['content']['application/json']['data'][number];

const FILTROS = [
  { valor: 'todos', texto: 'Todos' },
  { valor: 'activos', texto: 'En curso' },
  { valor: 'entregados', texto: 'Entregados' },
  { valor: 'incidencia', texto: 'Con incidencia' },
  { valor: 'por_cobrar', texto: 'Por cobrar' },
] as const;

/** `/envios` (lista), `/envios/:guia` (detalle) y `/envios/:guia/devolucion`. */
export function Envios() {
  return (
    <Routes>
      <Route index element={<Lista />} />
      <Route path=":guia" element={<Detalle />} />
      <Route path=":guia/devolucion" element={<Devolucion />} />
    </Routes>
  );
}

/** "Llega el 12 dic" o "Entregado el 10 dic". */
export const cuando = (e: Pick<EnvioFila, 'entregada_en' | 'fecha_estimada'>) =>
  e.entregada_en ? `Entregado el ${diaCorto(e.entregada_en)}` : e.fecha_estimada ? `Llega el ${diaCorto(e.fecha_estimada)}` : '—';

/**
 * CLI-11 · Mis envíos: chips de estado, búsqueda por guía, destinatario o celular, rango de fechas y
 * "Exportar a Excel" con los mismos filtros. Los filtros quedan en la URL (volver desde el detalle los mantiene).
 */
function Lista() {
  const navigate = useNavigate();
  const avisar = useAviso();
  const [params, setParams] = useSearchParams();
  const filtro = params.get('filtro') ?? 'todos';
  const q = params.get('q') ?? '';
  const desde = params.get('desde') ?? '';
  const hasta = params.get('hasta') ?? '';
  const pagina = Number(params.get('pagina') ?? 1);
  const [texto, setTexto] = useState(q);
  const [exportando, setExportando] = useState(false);

  const filtros = { filtro, q, desde, hasta };
  const consulta = Object.fromEntries(Object.entries(filtros).filter(([k, v]) => v && !(k === 'filtro' && v === 'todos')));
  const lista = useQuery({
    queryKey: ['envios', consulta, pagina],
    queryFn: () => datos(api.GET('/cli/envios', { params: { query: { ...consulta, page: pagina } as never } })),
    placeholderData: keepPreviousData,
  });

  const poner = (cambios: Record<string, string>) => {
    const p = new URLSearchParams(params);
    Object.entries(cambios).forEach(([k, v]) => (v ? p.set(k, v) : p.delete(k)));
    if (!('pagina' in cambios)) p.delete('pagina');
    setParams(p, { replace: true });
  };
  const buscar = (e: FormEvent) => {
    e.preventDefault();
    poner({ q: texto.trim() });
  };
  const exportar = async () => {
    setExportando(true);
    try {
      await descargar(`/cli/envios/exportar?${new URLSearchParams(consulta as Record<string, string>)}`, 'mis-envios.xlsx');
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setExportando(false);
    }
  };
  const abrir = (e: EnvioFila) => navigate(`/envios/${e.id}`);
  const filas = lista.data?.data ?? [];

  return (
    <div className="space-y-5">
      <Encabezado
        titulo="Mis envíos"
        accion={
          <div className="flex flex-wrap gap-2">
            <Boton variante="secundario" icono="download" cargando={exportando} onClick={exportar}>
              Exportar a Excel
            </Boton>
            {existe('/enviar') && (
              <Link to="/enviar" className={clasesBoton()}>
                <Icono nombre="add_box" className="text-lg" /> Enviar un paquete
              </Link>
            )}
          </div>
        }
      />

      <div className="flex gap-2 overflow-x-auto pb-1" role="group" aria-label="Filtrar por estado">
        {FILTROS.map((f) => (
          <button
            key={f.valor}
            type="button"
            aria-pressed={filtro === f.valor}
            onClick={() => poner({ filtro: f.valor === 'todos' ? '' : f.valor })}
            className={`shrink-0 rounded-full border px-3 py-1.5 text-sm font-medium ${filtro === f.valor ? 'border-marca bg-marca text-sobre-marca' : 'border-borde bg-superficie text-tenue hover:text-tinta'}`}
          >
            {f.texto}
          </button>
        ))}
      </div>

      <Panel>
        <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-[1fr_auto_auto]">
          <form onSubmit={buscar} role="search" className="col-span-2 flex items-end gap-2 md:col-span-1">
            <div className="flex-1">
              <Campo etiqueta="Buscar" name="q" placeholder="Guía, destinatario o celular" value={texto} onChange={(e) => setTexto(e.target.value)} />
            </div>
            <Boton type="submit" variante="secundario" icono="search" aria-label="Buscar" />
          </form>
          <Campo etiqueta="Desde" name="desde" type="date" value={desde} max={hasta || undefined} onChange={(e) => poner({ desde: e.target.value })} />
          <Campo etiqueta="Hasta" name="hasta" type="date" value={hasta} min={desde || undefined} onChange={(e) => poner({ hasta: e.target.value })} />
        </div>

        {lista.isPending ? (
          <Cargando />
        ) : lista.isError ? (
          <Aviso>{lista.error.message}</Aviso>
        ) : (
          <>
            <div className="hidden md:block">
              <Tabla
                filas={filas}
                clave={(e) => e.id}
                onFila={abrir}
                vacio="No hay envíos con esos filtros."
                columnas={[
                  { titulo: 'Guía', celda: (e) => <b>{e.numero}</b> },
                  { titulo: 'Fecha', celda: (e) => (e.creada_en ? diaCorto(e.creada_en) : '—'), className: 'hidden lg:table-cell' },
                  { titulo: 'Destinatario', celda: (e) => e.destinatario ?? '—' },
                  { titulo: 'Destino', celda: (e) => e.destino ?? '—' },
                  { titulo: 'Estado', celda: (e) => <EstadoGuia estado={e.estado} incidencia={e.con_incidencia} /> },
                  { titulo: 'Llega', celda: cuando, className: 'hidden lg:table-cell' },
                  { titulo: 'Total', celda: (e) => bs(e.total), className: 'text-right' },
                ]}
              />
            </div>
            <ul className="divide-y divide-borde md:hidden" aria-label="Envíos">
              {filas.length === 0 && <Vacio texto="No hay envíos con esos filtros." />}
              {filas.map((e) => (
                <li key={e.id}>
                  <button type="button" onClick={() => abrir(e)} className="flex w-full items-start gap-3 py-3 text-left hover:bg-fondo">
                    <span className="min-w-0 flex-1">
                      <b className="block text-sm">
                        {e.numero} · {e.destinatario ?? '—'}
                      </b>
                      <small className="block text-xs text-tenue">
                        {e.destino} · {cuando(e)}
                      </small>
                    </span>
                    <EstadoGuia estado={e.estado} incidencia={e.con_incidencia} />
                  </button>
                </li>
              ))}
            </ul>
            <Paginador meta={lista.data.meta} pagina={pagina} onPagina={(p) => poner({ pagina: String(p) })} nombre="envíos" />
          </>
        )}
      </Panel>
    </div>
  );
}
