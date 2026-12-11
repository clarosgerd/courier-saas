import { useState, type ReactNode } from 'react';
import { Link, Navigate, useNavigate, useParams } from 'react-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { useSesion } from '@/auth/sesion';
import { existe } from '@/rutas';
import { borradorDelPerfil, borradorDuplicado, type Duplicado } from '@/pantallas/enviar/borrador';
import { EstadoGuia } from '@/ui/estado';
import { PagoQr, type CobroQr } from '@/ui/PagoQr';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Cargando, clasesBoton, Icono, Panel } from '@comun/ui/basicos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, diaCorto } from '@comun/ui/formato';
import { MapaPunto } from '@comun/ui/Mapa';
import { Tabla } from '@comun/ui/Tabla';
import { cuando } from './Envios';

type Contrato = paths['/cli/envios/{guia}']['get']['responses']['200']['content']['application/json']['data'];
type PiezaDetalle = { codigo: string; estado: { codigo: string; nombre: string }; tipo_embalaje: string | null; peso_kg: number; descripcion: string | null };
/** El contrato no infiere bien estos campos: `piezas` del detalle es la lista (no la cantidad); la línea de tiempo, el remitente y las guías enlazadas son objetos. */
type DetalleEnvio = Omit<Contrato, 'piezas' | 'timeline' | 'remitente' | 'guia_original' | 'devolucion'> & {
  piezas: PiezaDetalle[];
  guia_original: { id: string; numero: string } | null;
  devolucion: { id: string; numero: string; estado: string } | null;
  timeline: { fecha: string; estado: string | null; titulo: string }[];
  remitente: { nombre?: string; telefono?: string; celular?: string } | null;
};

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const MEDIO: Record<string, string> = { QR: 'QR', MENSAJERO: 'Al mensajero', SUCURSAL: 'En la sucursal', POR_COBRAR: 'Por cobrar (paga el destinatario)', CREDITO: 'A crédito' };

/** `FLETE` → `Flete` (los conceptos de los cargos vienen en mayúsculas). */
const capitalizar = (t: string) => (t === t.toUpperCase() ? t.charAt(0) + t.slice(1).toLowerCase() : t);

/** `2026-12-10 14:30` → `10 dic, 14:30`. */
const fechaHora = (f: string | null | undefined) => (f ? `${diaCorto(f)}${f.length > 10 ? `, ${f.slice(11, 16)}` : ''}` : '—');

/**
 * `/envios/:guia`. Desde el buscador llega el número de guía: se busca entre los envíos del cliente
 * y se pasa a su id.
 */
export function Detalle() {
  const { guia = '' } = useParams();
  return UUID.test(guia) ? <Envio id={guia} /> : <PorNumero numero={guia} />;
}

function PorNumero({ numero }: { numero: string }) {
  const q = useQuery({ queryKey: ['envios', { q: numero }, 1], queryFn: () => datos(api.GET('/cli/envios', { params: { query: { q: numero } } })) });
  if (q.isPending) return <Cargando texto="Buscando la guía…" />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const envio = q.data.data.find((e) => String(e.numero) === numero);
  if (envio) return <Navigate to={`/envios/${envio.id}`} replace />;
  return (
    <div className="space-y-4">
      <Volver />
      <Aviso tono="info">
        No encontramos la guía <b>{numero}</b> entre tus envíos. Si te la mandó otra empresa, consúltala en la página de seguimiento.
      </Aviso>
    </div>
  );
}

function Volver() {
  return (
    <Link to="/envios" className="inline-flex items-center gap-1 text-sm font-semibold text-marca-texto hover:underline">
      <Icono nombre="arrow_back" className="text-lg" /> Mis envíos
    </Link>
  );
}

/** CLI-12 · Detalle del envío: seguimiento, piezas, prueba de entrega, importes, pagos, facturas y acciones. */
function Envio({ id }: { id: string }) {
  const { perfil } = useSesion();
  const navigate = useNavigate();
  const avisar = useAviso();
  const qc = useQueryClient();
  const [anulando, setAnulando] = useState(false);
  const [duplicando, setDuplicando] = useState(false);
  const q = useQuery({ queryKey: ['envio', id], queryFn: async () => (await datos(api.GET('/cli/envios/{guia}', { params: { path: { guia: id } } }))).data as unknown as DetalleEnvio });

  const anular = useGuardar(async (motivo: string) => datos(api.POST('/cli/envios/{guia}/anular', { params: { path: { guia: id } }, body: { motivo } })), {
    invalidar: [['envios'], ['inicio'], ['recojos']],
    exito: 'Anulaste el envío',
    alTerminar: (r) => {
      qc.setQueryData(['envio', id], r.data);
      setAnulando(false);
    },
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const g = q.data;
  const a = g.acciones;
  const bajar = (ruta: string, nombre: string) => descargar(ruta, nombre).catch((e: Error) => avisar(e.message, 'peligro'));
  const seguimiento = `${window.location.origin}/?guia=${encodeURIComponent(g.numero)}`;
  const whatsapp = `https://wa.me/?text=${encodeURIComponent(`Te envié un paquete. Guía ${g.numero}. Síguelo aquí: ${seguimiento}`)}`;

  const duplicar = async () => {
    setDuplicando(true);
    try {
      const d = (await datos(api.POST('/cli/envios/{guia}/duplicar', { params: { path: { guia: id } } }))).data as unknown as Duplicado;
      navigate('/enviar', { state: { borrador: borradorDuplicado(borradorDelPerfil(perfil), d) } });
    } catch (e) {
      avisar((e as Error).message, 'peligro');
      setDuplicando(false);
    }
  };

  return (
    <div className="space-y-5">
      <Volver />
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="flex flex-wrap items-center gap-2 text-2xl font-bold">
            Guía {g.numero} <EstadoGuia estado={g.estado} incidencia={g.con_incidencia} />
          </h1>
          <p className="text-sm text-tenue">
            {g.origen} → {g.destino} · {g.servicio} · {g.piezas.length} {g.piezas.length === 1 ? 'pieza' : 'piezas'} · {cuando(g)}
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          {a.reimprimir && (
            <Boton variante="secundario" icono="print" onClick={() => bajar(`/cli/envios/${g.id}/etiquetas`, `etiquetas-${g.numero}.pdf`)}>
              Reimprimir etiquetas
            </Boton>
          )}
          {existe('/enviar') && (
            <Boton variante="secundario" icono="content_copy" cargando={duplicando} onClick={duplicar}>
              Duplicar
            </Boton>
          )}
        </div>
      </div>

      {g.entregado_parcial && <Aviso tono="alerta">Entregado parcial: no todas las piezas están en el mismo estado. Revisa cada pieza abajo.</Aviso>}
      {g.con_incidencia && g.estado.codigo !== 'ENT' && <Aviso tono="alerta">Este envío tiene una incidencia. Te avisaremos cuando se resuelva.</Aviso>}

      {g.es_retorno && g.guia_original && (
        <Aviso tono="info">
          Es la devolución de la guía{' '}
          <Link to={`/envios/${g.guia_original.id}`} className="font-semibold underline">
            {g.guia_original.numero}
          </Link>
          .
        </Aviso>
      )}
      {g.devolucion && (
        <Aviso tono="info">
          Este envío tiene una devolución:{' '}
          <Link to={`/envios/${g.devolucion.id}`} className="font-semibold underline">
            guía {g.devolucion.numero}
          </Link>
          .
        </Aviso>
      )}
      {g.reclamos.length > 0 && (
        <Aviso tono="alerta">
          {g.reclamos.length === 1 ? 'Tienes un reclamo sobre este envío: ' : 'Tienes reclamos sobre este envío: '}
          {g.reclamos.map((r, i) => (
            <span key={r.id}>
              {i > 0 && ', '}
              <Link to={`/reclamos/${r.id}`} className="font-semibold underline">
                N.º {r.numero}
              </Link>{' '}
              ({r.estado.toLowerCase()})
            </span>
          ))}
          .
        </Aviso>
      )}

      {a.pagar_qr && <PagarQr id={g.id} />}

      <div className="grid gap-5 lg:grid-cols-[2fr_1fr]">
        <div className="space-y-5">
          {g.en_camino && (
            <Panel titulo="En camino" subtitulo={g.en_camino.llega_desde ? `Llega entre las ${g.en_camino.llega_desde} y las ${g.en_camino.llega_hasta}` : undefined}>
              {g.en_camino.mensajero && (
                <p className="mb-3 flex items-center gap-2 text-sm">
                  <Icono nombre="two_wheeler" className="text-marca-texto" /> Lo lleva {g.en_camino.mensajero}
                </p>
              )}
              {g.en_camino.posicion && <MapaPunto lat={g.en_camino.posicion.lat} lng={g.en_camino.posicion.lng} alto="h-56" />}
            </Panel>
          )}

          <Panel titulo="Seguimiento">
            {g.timeline.length ? (
              <ol className="relative space-y-4 border-l-2 border-borde pl-5" aria-label="Seguimiento">
                {[...g.timeline].reverse().map((t, i) => (
                  <li key={`${t.fecha}-${t.titulo}`} className="relative">
                    <span className={`absolute top-1 -left-[27px] size-3 rounded-full ring-4 ring-superficie ${i === 0 ? 'bg-marca' : 'bg-borde'}`} />
                    <b className="block text-sm">{t.titulo}</b>
                    <small className="text-xs text-tenue">{fechaHora(t.fecha)}</small>
                  </li>
                ))}
              </ol>
            ) : (
              <p className="text-sm text-tenue">Todavía no hay movimientos.</p>
            )}
          </Panel>

          {g.prueba_entrega && (
            <Panel
              titulo="Prueba de entrega"
              accion={
                a.constancia && (
                  <Boton variante="secundario" icono="verified" onClick={() => bajar(`/cli/envios/${g.id}/constancia`, `constancia-${g.numero}.pdf`)}>
                    Descargar constancia
                  </Boton>
                )
              }
            >
              <dl className="grid gap-3 text-sm sm:grid-cols-2">
                <Dato etiqueta="Recibió">
                  {g.prueba_entrega.recibio ?? '—'}
                  {g.prueba_entrega.parentesco && ` (${g.prueba_entrega.parentesco})`}
                </Dato>
                <Dato etiqueta="Documento">{g.prueba_entrega.documento ?? '—'}</Dato>
                <Dato etiqueta="Hora">{fechaHora(g.prueba_entrega.hora)}</Dato>
                <Dato etiqueta="Respaldo">{[g.prueba_entrega.tiene_foto && 'Foto', g.prueba_entrega.tiene_firma && 'Firma'].filter(Boolean).join(' y ') || '—'}</Dato>
              </dl>
            </Panel>
          )}

          <Panel titulo="Piezas">
            <Tabla
              filas={g.piezas}
              clave={(p) => p.codigo}
              columnas={[
                { titulo: 'Código', celda: (p) => <b>{p.codigo}</b> },
                { titulo: 'Contenido', celda: (p) => p.descripcion || p.tipo_embalaje || '—', className: 'hidden sm:table-cell' },
                { titulo: 'Peso', celda: (p) => `${p.peso_kg} kg` },
                { titulo: 'Estado', celda: (p) => <EstadoGuia estado={p.estado} /> },
              ]}
            />
          </Panel>
        </div>

        <div className="space-y-5">
          <Panel titulo="Quién y dónde">
            <dl className="space-y-3 text-sm">
              <Dato etiqueta="Envía">
                {g.remitente?.nombre ?? '—'}
                {(g.remitente?.telefono || g.remitente?.celular) && <small className="block text-tenue">{g.remitente.telefono || g.remitente.celular}</small>}
              </Dato>
              <Dato etiqueta="Recibe">
                {g.destinatario_datos.nombre ?? '—'}
                {g.destinatario_datos.telefono && <small className="block text-tenue">{g.destinatario_datos.telefono}</small>}
              </Dato>
              <Dato etiqueta="Entrega">
                {g.retira_en_sucursal ? (
                  <>
                    Retira en {g.retira_en_sucursal.nombre}
                    <small className="block text-tenue">{g.retira_en_sucursal.direccion}</small>
                  </>
                ) : (
                  (g.destinatario_datos.direccion ?? g.destino ?? '—')
                )}
              </Dato>
              {g.recojo && (
                <Dato etiqueta="Recojo">
                  {fechaHora(g.recojo.desde)} a {g.recojo.hasta.slice(11, 16)}
                  {existe('/recojos') && (
                    <Link to="/recojos" className="block text-marca-texto hover:underline">
                      Ver mis recojos
                    </Link>
                  )}
                </Dato>
              )}
            </dl>
          </Panel>

          <Panel titulo="Importes">
            <dl className="space-y-1.5 text-sm">
              {g.importes.detalle.length ? (
                g.importes.detalle.map((c) => <Fila key={c.concepto} etiqueta={capitalizar(c.concepto)} valor={bs(c.importe)} />)
              ) : (
                <>
                  <Fila etiqueta="Flete" valor={bs(g.importes.flete)} />
                  {g.importes.recargos > 0 && <Fila etiqueta="Recargos" valor={bs(g.importes.recargos)} />}
                  {g.importes.seguro > 0 && <Fila etiqueta="Seguro" valor={bs(g.importes.seguro)} />}
                </>
              )}
              <div className="flex justify-between border-t border-borde pt-2 font-bold">
                <dt>Total</dt>
                <dd>{bs(g.importes.total)}</dd>
              </div>
              {g.importes.monto_cod > 0 && <Fila etiqueta="Contra entrega" valor={bs(g.importes.monto_cod)} />}
              {g.medio_pago && <Fila etiqueta="Pago" valor={MEDIO[g.medio_pago] ?? g.medio_pago} />}
            </dl>
            {g.pagos.length > 0 && (
              <div className="mt-4 space-y-1 text-sm">
                <b className="block">Pagos</b>
                {g.pagos.map((p, i) => (
                  <Fila key={i} etiqueta={`${p.medio} · ${fechaHora(p.pagado_en)}`} valor={bs(p.importe)} />
                ))}
              </div>
            )}
            {g.facturas.length > 0 && (
              <div className="mt-4 space-y-1 text-sm">
                <b className="block">Facturas</b>
                {g.facturas.map((f) => (
                  <div key={f.id} className="flex items-center justify-between gap-2">
                    <span>
                      N.º {f.numero ?? '—'} · {bs(f.importe)}
                    </span>
                    {f.pdf && (
                      <a href={f.pdf} target="_blank" rel="noreferrer" className="font-semibold text-marca-texto hover:underline">
                        PDF
                      </a>
                    )}
                  </div>
                ))}
              </div>
            )}
          </Panel>

          <Panel titulo="Más acciones">
            <div className="flex flex-col gap-2">
              <Boton variante="secundario" icono="description" onClick={() => bajar(`/cli/envios/${g.id}/guia-electronica`, `guia-${g.numero}.pdf`)}>
                Guía electrónica
              </Boton>
              <a href={whatsapp} target="_blank" rel="noreferrer" className={clasesBoton('secundario')}>
                <Icono nombre="share" className="text-lg" /> Compartir seguimiento
              </a>
              {a.devolver && existe('/envios') && (
                <Link to={`/envios/${g.id}/devolucion`} className={clasesBoton('secundario')}>
                  <Icono nombre="assignment_return" className="text-lg" /> Crear devolución
                </Link>
              )}
              {a.enviar_enlace && <EnviarEnlace id={g.id} />}
              {a.reclamar && existe('/reclamos') && (
                <Link to={`/reclamos/nuevo?guia=${g.id}`} className={clasesBoton('secundario')}>
                  <Icono nombre="report" className="text-lg" /> Hacer un reclamo
                </Link>
              )}
              {a.anular && !g.pagos.length && (
                <Boton variante="peligro" icono="block" onClick={() => setAnulando(true)}>
                  Anular envío
                </Boton>
              )}
            </div>
          </Panel>
        </div>
      </div>

      {anulando && (
        <DialogoTexto
          titulo={`Anular la guía ${g.numero}`}
          etiqueta="¿Por qué lo anulas?"
          textoBoton="Anular envío"
          obligatorio
          peligro
          cargando={anular.isPending}
          error={anular.errores.motivo ?? anular.errores.guia}
          onAceptar={(motivo) => anular.mutate(motivo)}
          onCerrar={() => setAnulando(false)}
        >
          <p className="mb-3 text-sm text-tenue">Sale de su recojo y, si era a crédito, se devuelve el cargo. No se puede deshacer.</p>
        </DialogoTexto>
      )}
    </div>
  );
}

/** El QR de pago de una guía que todavía no se pagó (el vigente o uno nuevo). */
function PagarQr({ id }: { id: string }) {
  const qc = useQueryClient();
  const consultar = async () => (await datos(api.GET('/cli/envios/{guia}/qr', { params: { path: { guia: id } } }))).data as unknown as CobroQr;
  const regenerar = async () => (await datos(api.POST('/cli/envios/{guia}/qr', { params: { path: { guia: id } } }))).data as unknown as CobroQr;
  const inicial = useQuery({
    queryKey: ['qr-inicial', id],
    queryFn: async () => {
      const c = await consultar().catch(() => null);
      return c && c.estado !== 'ANULADO' ? c : regenerar();
    },
  });
  return (
    <Panel titulo="Paga con QR" subtitulo="Escanéalo desde la app de tu banco">
      {inicial.isPending ? (
        <Cargando texto="Generando el QR…" />
      ) : inicial.isError ? (
        <Aviso>{inicial.error.message}</Aviso>
      ) : (
        <PagoQr clave={['qr-guia', id]} inicial={inicial.data} consultar={consultar} regenerar={regenerar} onPagado={() => qc.invalidateQueries({ queryKey: ['envio', id] })} />
      )}
    </Panel>
  );
}

/** CLI-17: mandarle de nuevo al que devuelve el seguimiento por WhatsApp. */
function EnviarEnlace({ id }: { id: string }) {
  const avisar = useAviso();
  const [enviando, setEnviando] = useState(false);
  const enviar = async () => {
    setEnviando(true);
    try {
      avisar(((await datos(api.POST('/cli/envios/{guia}/enviar-enlace', { params: { path: { guia: id } } }))) as unknown as { message: string }).message);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setEnviando(false);
    }
  };
  return (
    <Boton variante="secundario" icono="chat" cargando={enviando} onClick={enviar}>
      Enviar enlace a quien devuelve
    </Boton>
  );
}

function Dato({ etiqueta, children }: { etiqueta: string; children: ReactNode }) {
  return (
    <div>
      <dt className="text-xs text-tenue">{etiqueta}</dt>
      <dd>{children}</dd>
    </div>
  );
}

function Fila({ etiqueta, valor }: { etiqueta: string; valor: string }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="text-tenue">{etiqueta}</dt>
      <dd>{valor}</dd>
    </div>
  );
}
