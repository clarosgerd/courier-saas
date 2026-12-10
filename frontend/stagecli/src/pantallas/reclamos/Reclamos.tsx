import { Link, Route, Routes, useNavigate, useSearchParams } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { Encabezado } from '@/ui/Shell';
import { Aviso, Cargando, clasesBoton, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Tabla } from '@comun/ui/Tabla';
import { DetalleReclamo } from './DetalleReclamo';
import { NuevoReclamo } from './NuevoReclamo';
import { EstadoReclamoInsignia, type EstadoReclamo, type Reclamo } from './tipos';

/** `/reclamos` (lista), `/reclamos/nuevo` y `/reclamos/:id` (la conversación). */
export function Reclamos() {
  return (
    <Routes>
      <Route index element={<Lista />} />
      <Route path="nuevo" element={<NuevoReclamo />} />
      <Route path=":id" element={<DetalleReclamo />} />
    </Routes>
  );
}

const FILTROS: { valor: '' | EstadoReclamo; texto: string }[] = [
  { valor: '', texto: 'Todos' },
  { valor: 'RECIBIDO', texto: 'Recibidos' },
  { valor: 'EN_REVISION', texto: 'En revisión' },
  { valor: 'APROBADO', texto: 'Aprobados' },
  { valor: 'PAGADO', texto: 'Pagados' },
  { valor: 'RECHAZADO', texto: 'Rechazados' },
];

/** "Respuesta hasta el 12 dic" o "Plazo vencido" mientras está abierto. */
const plazo = (r: Reclamo) =>
  r.plazo_vencido ? <span className="text-peligro">Plazo vencido</span> : r.plazo_respuesta && ['RECIBIDO', 'EN_REVISION'].includes(r.estado.codigo) ? `Hasta el ${diaCorto(r.plazo_respuesta)}` : '—';

/** CLI-16 · Mis reclamos: por estado, con el plazo de respuesta. */
function Lista() {
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const estado = (params.get('estado') ?? '') as '' | EstadoReclamo;
  const q = useQuery({
    queryKey: ['reclamos', estado],
    queryFn: async () => (await datos(api.GET('/cli/reclamos', { params: { query: (estado ? { estado } : {}) as never } }))).data as unknown as Reclamo[],
  });
  const abrir = (r: Reclamo) => navigate(`/reclamos/${r.id}`);
  const filas = q.data ?? [];

  return (
    <div className="space-y-5">
      <Encabezado
        titulo="Reclamos"
        subtitulo="Pérdidas, daños, demoras o cobros: te respondemos dentro del plazo"
        accion={
          <Link to="/reclamos/nuevo" className={clasesBoton()}>
            <Icono nombre="add_comment" className="text-lg" /> Nuevo reclamo
          </Link>
        }
      />
      <div className="flex gap-2 overflow-x-auto pb-1" role="group" aria-label="Filtrar por estado">
        {FILTROS.map((f) => (
          <button
            key={f.valor}
            type="button"
            aria-pressed={estado === f.valor}
            onClick={() => setParams(f.valor ? { estado: f.valor } : {}, { replace: true })}
            className={`shrink-0 rounded-full border px-3 py-1.5 text-sm font-medium ${estado === f.valor ? 'border-marca bg-marca text-sobre-marca' : 'border-borde bg-superficie text-tenue hover:text-tinta'}`}
          >
            {f.texto}
          </button>
        ))}
      </div>
      <Panel>
        {q.isPending ? (
          <Cargando />
        ) : q.isError ? (
          <Aviso>{q.error.message}</Aviso>
        ) : (
          <>
            <div className="hidden md:block">
              <Tabla
                filas={filas}
                clave={(r) => r.id}
                onFila={abrir}
                vacio={estado ? 'No hay reclamos en ese estado.' : 'No tienes reclamos.'}
                columnas={[
                  { titulo: 'N.º', celda: (r) => <b>{r.numero}</b> },
                  { titulo: 'Guía', celda: (r) => r.guia?.numero ?? '—' },
                  { titulo: 'Motivo', celda: (r) => r.tipo.nombre },
                  { titulo: 'Fecha', celda: (r) => (r.creado_en ? diaCorto(r.creado_en) : '—'), className: 'hidden lg:table-cell' },
                  { titulo: 'Estado', celda: (r) => <EstadoReclamoInsignia r={r} /> },
                  { titulo: 'Respuesta', celda: plazo },
                  { titulo: 'Monto', celda: (r) => (r.monto_aprobado != null ? bs(r.monto_aprobado) : r.monto_reclamado > 0 ? bs(r.monto_reclamado) : '—'), className: 'text-right' },
                ]}
              />
            </div>
            <ul className="divide-y divide-borde md:hidden" aria-label="Reclamos">
              {filas.length === 0 && <Vacio texto={estado ? 'No hay reclamos en ese estado.' : 'No tienes reclamos.'} />}
              {filas.map((r) => (
                <li key={r.id}>
                  <button type="button" onClick={() => abrir(r)} className="flex w-full items-start gap-3 py-3 text-left hover:bg-fondo">
                    <span className="min-w-0 flex-1">
                      <b className="block text-sm">
                        N.º {r.numero} · {r.tipo.nombre}
                      </b>
                      <small className="block text-xs text-tenue">
                        Guía {r.guia?.numero ?? '—'} · {plazo(r)}
                      </small>
                    </span>
                    <EstadoReclamoInsignia r={r} />
                  </button>
                </li>
              ))}
            </ul>
          </>
        )}
      </Panel>
    </div>
  );
}
