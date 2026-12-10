import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router';
import { api, datos } from '@/api/cliente';
import { useSesion } from '@/auth/sesion';
import { Aviso, Cargando, Panel, Vacio } from '@comun/ui/basicos';
import { Barras, LineaComparada } from '@comun/ui/Graficos';
import { bs, bsCorto, diaCorto, entero, hoy, pct, restarDias } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Encabezado } from '@/ui/Shell';

const PERIODOS = [
  { dias: 7, texto: 'Últimos 7 días' },
  { dias: 30, texto: 'Últimos 30 días' },
  { dias: 90, texto: 'Últimos 90 días' },
];

const variacion = (v: number | null) => (v == null ? 'sin datos del período anterior' : `${v >= 0 ? '+' : ''}${pct(v)} vs. período anterior`);

/** ADM-01 · Tablero gerencial: KPIs del período y su comparación con el anterior. */
export function Tablero() {
  const [dias, setDias] = useState(30);
  const hasta = hoy();
  const desde = restarDias(hasta, dias - 1);

  const q = useQuery({
    queryKey: ['tablero', desde, hasta],
    queryFn: () => cargar(desde, hasta),
  });

  return (
    <>
      <Encabezado
        titulo="Tablero gerencial"
        subtitulo="Indicadores de operación, calidad y resultados comerciales."
        accion={
          <select value={dias} onChange={(e) => setDias(Number(e.target.value))} className="rounded-marca border border-borde bg-superficie px-3 py-2" aria-label="Período">
            {PERIODOS.map((p) => (
              <option key={p.dias} value={p.dias}>
                {p.texto}
              </option>
            ))}
          </select>
        }
      />
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && <Contenido d={q.data.data} />}
    </>
  );
}

const cargar = (desde: string, hasta: string) => datos(api.GET('/admin/tablero', { params: { query: { desde, hasta } } }));
type Datos = Awaited<ReturnType<typeof cargar>>['data'];

function Contenido({ d }: { d: Datos }) {
  const { kpis, graficos } = d;
  const serie = graficos.envios_por_dia;
  const paso = Math.max(1, Math.ceil(serie.length / 6));
  const totalFallidos = graficos.motivos_fallidos.reduce((s, m) => s + m.intentos, 0);

  return (
    <div className="space-y-6">
      <AvisosEmpresa e={d.empresa} />
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Kpi icono="package_2" etiqueta="Envíos" valor={entero(kpis.envios.valor)} detalle={variacion(kpis.envios.variacion_pct)} tendencia={kpis.envios.variacion_pct} />
        <Kpi icono="payments" etiqueta="Ventas" tono="verde" valor={bsCorto(kpis.ventas.valor)} detalle={variacion(kpis.ventas.variacion_pct)} tendencia={kpis.ventas.variacion_pct} />
        <Kpi icono="schedule" etiqueta="Entrega a tiempo" tono="verde" valor={pct(kpis.entrega_a_tiempo_pct.valor)} detalle={`${entero(kpis.entrega_a_tiempo_pct.medidas)} entregas medidas`} />
        <Kpi
          icono="star"
          etiqueta="Calificación"
          tono="naranja"
          valor={kpis.calificacion_promedio.valor == null ? '—' : kpis.calificacion_promedio.valor.toLocaleString('es-BO', { maximumFractionDigits: 1 })}
          detalle="promedio de los destinatarios"
        />
      </div>
      <div className="grid gap-4 sm:grid-cols-3">
        <Kpi icono="looks_one" etiqueta="Entrega al primer intento" valor={pct(kpis.entrega_primer_intento_pct.valor)} detalle={`${entero(kpis.entrega_primer_intento_pct.entregadas)} entregadas`} />
        <Kpi icono="report" etiqueta="Daño o pérdida" tono="rojo" valor={pct(kpis.dano_perdida_pct.valor, 2)} detalle={`${entero(kpis.dano_perdida_pct.reclamos)} reclamos`} />
        <Kpi icono="support" etiqueta="Reclamos abiertos" tono="naranja" valor={entero(kpis.reclamos_abiertos.valor)} />
      </div>

      <div className="grid gap-4 xl:grid-cols-[2fr_1fr]">
        <Panel titulo="Envíos por día" subtitulo={`${diaCorto(d.periodo.desde)} – ${diaCorto(d.periodo.hasta)}, comparado con el período anterior (punteado)`}>
          {serie.length ? (
            <LineaComparada puntos={serie.map((p) => ({ actual: p.envios, anterior: p.envios_periodo_anterior }))} etiquetas={serie.filter((_, i) => i % paso === 0).map((p) => diaCorto(p.fecha))} />
          ) : (
            <Vacio texto="Sin envíos en el período." />
          )}
        </Panel>
        <Panel titulo="Entrega a tiempo" subtitulo="Por sucursal">
          {graficos.a_tiempo_por_sucursal.length ? (
            <Barras numerado filas={graficos.a_tiempo_por_sucursal.map((s) => ({ etiqueta: s.sucursal, valor: s.a_tiempo_pct ?? 0, texto: pct(s.a_tiempo_pct) }))} />
          ) : (
            <Vacio texto="Todavía no hay entregas medidas." />
          )}
        </Panel>
      </div>

      <div className="grid gap-4 xl:grid-cols-3">
        <Panel titulo="Motivos de entrega fallida" subtitulo={`${entero(totalFallidos)} intentos`}>
          {totalFallidos ? (
            <Barras filas={graficos.motivos_fallidos.map((m) => ({ etiqueta: m.motivo, valor: m.intentos, texto: pct((m.intentos / totalFallidos) * 100, 0) }))} />
          ) : (
            <Vacio icono="check_circle" texto="Sin intentos fallidos." />
          )}
        </Panel>
        <Panel titulo="Clientes con mayor volumen" subtitulo="Envíos del período">
          {graficos.top_clientes.length ? (
            <ul className="divide-y divide-borde">
              {graficos.top_clientes.map((c, i) => (
                <li key={c.cliente_id} className="flex items-center gap-3 py-2 text-sm">
                  <span className="w-4 text-tenue">{i + 1}</span>
                  <b className="flex-1 truncate font-medium">{c.nombre}</b>
                  <small className="text-tenue">{entero(c.envios)} envíos</small>
                  <strong>{bs(c.ventas, 0)}</strong>
                </li>
              ))}
            </ul>
          ) : (
            <Vacio texto="Sin clientes con envíos." />
          )}
        </Panel>
        <Panel titulo="Cambios del destinatario" subtitulo="Pedidos en el período">
          {graficos.cambios_destinatario.length ? (
            <Barras filas={graficos.cambios_destinatario.map((c) => ({ etiqueta: c.tipo, valor: c.cambios, texto: entero(c.cambios) }))} />
          ) : (
            <Vacio texto="Sin cambios pedidos." />
          )}
        </Panel>
      </div>
      <p className="text-xs text-tenue">Costo por parada: {kpis.costo_por_parada.nota}</p>
    </div>
  );
}

/** Período de prueba y lo que falta para que el cotizador del sitio y de StageCLI dé precios. */
function AvisosEmpresa({ e }: { e: Datos['empresa'] }) {
  const { puede } = useSesion();
  const { cotizador: c } = e;
  const falta = [c.servicios_visibles === 0 && 'un servicio activo y visible para clientes', c.tarifarios_vigentes === 0 && 'un tarifario vigente con precios por ruta'].filter(Boolean);
  if (e.estado !== 'trial' && c.listo) return null;
  return (
    <div className="space-y-3">
      {e.estado === 'trial' && (
        <Aviso tono="info">
          Tu empresa está en <b>período de prueba</b>
          {e.plan && (
            <>
              {' '}
              con el plan <b>{e.plan}</b>
            </>
          )}
          . El uso se mide pero no se cobra.
        </Aviso>
      )}
      {!c.listo && (
        <Aviso tono="alerta">
          <b>Tu cotizador en línea todavía no muestra precios.</b> Falta {falta.join(' y ')}.
          {puede('tarifa.editar') && (
            <span className="ml-1">
              Cargalos en{' '}
              <Link to="/servicios" className="font-semibold underline">
                Servicios
              </Link>{' '}
              y{' '}
              <Link to="/tarifarios" className="font-semibold underline">
                Tarifarios
              </Link>
              .
            </span>
          )}
        </Aviso>
      )}
    </div>
  );
}
