import { Link, useNavigate } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { existe } from '@/rutas';
import { EstadoGuia } from '@/ui/estado';
import { BuscarGuia, Encabezado } from '@/ui/Shell';
import { Aviso, Cargando, clasesBoton, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { bs, diaCorto, entero } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Tabla } from '@comun/ui/Tabla';

type DatosInicio = paths['/cli/inicio']['get']['responses']['200']['content']['application/json']['data'];
type Envio = DatosInicio['activos'][number];

/** CLI-03 · Inicio del cliente: indicadores, lo que llega hoy, los envíos activos y el aviso de saldo vencido. */
export function Inicio() {
  const navigate = useNavigate();
  const q = useQuery({ queryKey: ['inicio'], queryFn: () => datos(api.GET('/cli/inicio')) });
  const abrir = existe('/envios') ? (e: Envio) => navigate(`/envios/${e.id}`) : undefined;

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const d = q.data.data;

  return (
    <div className="space-y-6">
      <Encabezado
        titulo={d.saludo}
        subtitulo="Esto es lo que pasa con tus envíos"
        accion={
          <div className="flex flex-wrap gap-2">
            {existe('/cotizar') && (
              <Link to="/cotizar" className={clasesBoton('secundario')}>
                <Icono nombre="calculate" className="text-lg" /> Cotizar
              </Link>
            )}
            {existe('/enviar') && (
              <Link to="/enviar" className={clasesBoton()}>
                <Icono nombre="add_box" className="text-lg" /> Enviar un paquete
              </Link>
            )}
          </div>
        }
      />

      {d.credito?.bloqueado && (
        <Aviso>
          Tienes un saldo vencido de <b>{bs(d.credito.vencido)}</b>. Paga para seguir enviando a crédito.{' '}
          {existe('/pagos') && (
            <Link to="/pagos" className="font-semibold underline">
              Ir a pagos
            </Link>
          )}
        </Aviso>
      )}

      {existe('/envios') && <BuscarGuia grande />}

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Kpi icono="local_shipping" etiqueta="En curso" valor={entero(d.kpis.activos)} />
        <Kpi icono="task_alt" etiqueta="Entregados este mes" valor={entero(d.kpis.entregados_mes)} tono="verde" />
        <Kpi icono="report" etiqueta="Con incidencia" valor={entero(d.kpis.con_incidencia)} tono={d.kpis.con_incidencia ? 'rojo' : 'azul'} />
        <Kpi icono="account_balance_wallet" etiqueta="Saldo por pagar" valor={bs(d.kpis.saldo_por_pagar)} tono="naranja" />
      </div>

      {d.credito && <Credito credito={d.credito} />}

      <div className="grid gap-6 xl:grid-cols-[1fr_2fr]">
        <Panel titulo="En camino hoy" subtitulo="Lo que se entrega hoy">
          {d.en_camino_hoy.length ? (
            <ul className="divide-y divide-borde">
              {d.en_camino_hoy.map((e) => (
                <li key={e.id}>
                  <button type="button" disabled={!abrir} onClick={() => abrir?.(e)} className="flex w-full items-center gap-3 py-3 text-left enabled:hover:bg-fondo disabled:cursor-default">
                    <span className="grid size-10 shrink-0 place-items-center rounded-marca bg-marca/10 text-marca-texto">
                      <Icono nombre="package_2" />
                    </span>
                    <span className="min-w-0 flex-1">
                      <b className="block truncate text-sm">{e.destinatario ?? e.destino}</b>
                      <small className="text-xs text-tenue">
                        {e.numero} · {e.destino}
                      </small>
                    </span>
                    <EstadoGuia estado={e.estado} incidencia={e.con_incidencia} />
                  </button>
                </li>
              ))}
            </ul>
          ) : (
            <Vacio icono="local_shipping" texto="Hoy no tienes entregas en camino." />
          )}
        </Panel>

        <Panel
          titulo="Envíos activos"
          accion={
            existe('/envios') && (
              <Link to="/envios" className="text-sm font-semibold text-marca-texto hover:underline">
                Ver todos
              </Link>
            )
          }
        >
          <Tabla
            filas={d.activos}
            clave={(e) => e.id}
            onFila={abrir}
            vacio="No tienes envíos en curso."
            columnas={[
              { titulo: 'Guía', celda: (e) => <b>{e.numero}</b> },
              { titulo: 'Destinatario', celda: (e) => e.destinatario ?? '—', className: 'hidden md:table-cell' },
              { titulo: 'Destino', celda: (e) => e.destino },
              { titulo: 'Estado', celda: (e) => <EstadoGuia estado={e.estado} incidencia={e.con_incidencia} /> },
              { titulo: 'Llega', celda: (e) => (e.fecha_estimada ? diaCorto(e.fecha_estimada) : '—'), className: 'hidden sm:table-cell' },
            ]}
          />
        </Panel>
      </div>
    </div>
  );
}

function Credito({ credito }: { credito: NonNullable<DatosInicio['credito']> }) {
  const usado = credito.linea > 0 ? Math.min(100, (credito.saldo / credito.linea) * 100) : 0;
  return (
    <Panel titulo="Tu línea de crédito">
      <div className="grid gap-4 sm:grid-cols-3">
        <Dato etiqueta="Línea" valor={bs(credito.linea)} />
        <Dato etiqueta="Usado" valor={bs(credito.saldo)} />
        <Dato etiqueta="Disponible" valor={credito.disponible == null ? 'Sin límite' : bs(credito.disponible)} />
      </div>
      {credito.linea > 0 && (
        <div className="mt-4 h-2 overflow-hidden rounded-full bg-fondo" role="progressbar" aria-valuenow={Math.round(usado)} aria-valuemin={0} aria-valuemax={100} aria-label="Crédito usado">
          <div className={`h-full ${credito.bloqueado ? 'bg-peligro' : 'bg-marca'}`} style={{ width: `${usado}%` }} />
        </div>
      )}
    </Panel>
  );
}

function Dato({ etiqueta, valor }: { etiqueta: string; valor: string }) {
  return (
    <div>
      <small className="text-sm text-tenue">{etiqueta}</small>
      <b className="block text-lg">{valor}</b>
    </div>
  );
}
