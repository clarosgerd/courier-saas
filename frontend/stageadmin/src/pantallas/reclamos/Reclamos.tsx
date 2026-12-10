import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, descargar, enviarFormulario } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Interruptor, Selector } from '@comun/ui/campos';
import { bs, entero } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Codigo = { codigo: string; nombre: string };
type Reclamo = {
  id: number;
  numero: number;
  guia: { id: string; numero: number } | null;
  tipo: Codigo;
  estado: Codigo;
  monto_reclamado: number;
  monto_aprobado: number | null;
  tope_asegurado: number | null;
  plazo_respuesta: string | null;
  plazo_vencido: boolean;
  creado_en: string | null;
  cliente: { id: number; codigo: string; nombre: string } | null;
};
type Detalle = Reclamo & {
  descripcion: string;
  resolucion: string | null;
  datos_bancarios: Record<string, string> | null;
  pagado_en: string | null;
  timeline: { id: number; tipo: string; autor: 'CLIENTE' | 'EMPRESA' | string; texto: string | null; archivo: { nombre: string; mime: string } | null; fecha: string }[];
};

const TONO_ESTADO: Record<string, 'azul' | 'amarillo' | 'verde' | 'rojo' | 'gris'> = { RECIBIDO: 'azul', EN_REVISION: 'amarillo', APROBADO: 'verde', RECHAZADO: 'rojo', PAGADO: 'gris' };
const ESTADOS = [
  { valor: 'abiertos', texto: 'Abiertos (recibidos y en revisión)' },
  { valor: 'RECIBIDO', texto: 'Recibidos' },
  { valor: 'EN_REVISION', texto: 'En revisión' },
  { valor: 'APROBADO', texto: 'Aprobados (por pagar)' },
  { valor: 'RECHAZADO', texto: 'Rechazados' },
  { valor: 'PAGADO', texto: 'Pagados' },
];
const fecha = (s: string | null) => (s ? `${s.slice(8, 10)}/${s.slice(5, 7)}/${s.slice(0, 4)}` : '—');
const EstadoReclamo = ({ r }: { r: Reclamo }) => <Insignia tono={TONO_ESTADO[r.estado.codigo] ?? 'gris'}>{r.estado.nombre}</Insignia>;

/** Reclamos de clientes: revisar, aprobar con el monto (hasta lo asegurado), rechazar, pagar y responder. */
export function Reclamos() {
  const [estado, setEstado] = useState('abiertos');
  const [abierto, setAbierto] = useState<number | null>(null);
  const lista = useQuery({
    queryKey: ['reclamos', estado],
    queryFn: async () => (await datos(api.GET('/admin/reclamos', { params: { query: { estado } as never } }))).data as unknown as Reclamo[],
  });
  const filas = lista.data ?? [];
  const vencidos = filas.filter((r) => r.plazo_vencido).length;

  return (
    <>
      <Encabezado titulo="Reclamos" subtitulo="Lo que presentan los clientes desde su portal o se abre desde una excepción. Cada cambio le llega al cliente por WhatsApp." />
      <div className="mb-4 grid gap-4 sm:grid-cols-3">
        <Kpi icono="support" etiqueta="En la lista" valor={entero(filas.length)} />
        <Kpi icono="alarm" etiqueta="Plazo de respuesta vencido" valor={entero(vencidos)} tono={vencidos ? 'rojo' : 'verde'} />
        <Kpi icono="payments" etiqueta="Monto reclamado" valor={bs(filas.reduce((t, r) => t + r.monto_reclamado, 0))} tono="naranja" />
      </div>
      <Panel>
        <div className="mb-4 max-w-sm">
          <Selector etiqueta="Estado" opciones={ESTADOS} value={estado} onChange={(e) => setEstado(e.target.value)} />
        </div>
        {lista.isLoading ? (
          <Cargando />
        ) : (
          <Tabla
            filas={filas}
            clave={(r) => r.id}
            onFila={(r) => setAbierto(r.id)}
            vacio="No hay reclamos en este estado."
            columnas={[
              {
                titulo: 'Reclamo',
                celda: (r) => (
                  <div>
                    <b>N° {r.numero}</b>
                    <div className="text-xs text-tenue">{r.tipo.nombre}</div>
                  </div>
                ),
              },
              {
                titulo: 'Cliente',
                celda: (r) => (
                  <div>
                    {r.cliente?.nombre ?? '—'}
                    <div className="text-xs text-tenue">{r.cliente?.codigo}</div>
                  </div>
                ),
              },
              { titulo: 'Guía', celda: (r) => <span className="font-mono">{r.guia?.numero ?? '—'}</span> },
              { titulo: 'Reclamado', className: 'text-right', celda: (r) => bs(r.monto_reclamado) },
              {
                titulo: 'Responder hasta',
                celda: (r) => (
                  <span className={r.plazo_vencido ? 'font-semibold text-peligro' : ''}>
                    {fecha(r.plazo_respuesta)}
                    {r.plazo_vencido && ' · vencido'}
                  </span>
                ),
              },
              { titulo: 'Estado', celda: (r) => <EstadoReclamo r={r} /> },
            ]}
          />
        )}
      </Panel>
      {abierto && <FichaReclamo id={abierto} onCerrar={() => setAbierto(null)} />}
    </>
  );
}

type Accion = 'aprobar' | 'rechazar' | 'pagar' | null;

function FichaReclamo({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const avisar = useAviso();
  const [accion, setAccion] = useState<Accion>(null);
  const [texto, setTexto] = useState('');
  const [archivos, setArchivos] = useState<File[]>([]);
  const ficha = useQuery({
    queryKey: ['reclamos', 'ficha', id],
    queryFn: async () => (await datos(api.GET('/admin/reclamos/{reclamo}', { params: { path: { reclamo: id } as never } }))).data as unknown as Detalle,
  });
  const revisar = useGuardar(async () => datos(api.POST('/admin/reclamos/{reclamo}/revisar', { params: { path: { reclamo: id } as never } })), {
    invalidar: [['reclamos']],
    exito: 'Reclamo en revisión.',
  });
  const responder = useGuardar(
    async () => {
      const campos: Record<string, string | File | null> = { texto: texto.trim() || null };
      archivos.forEach((a, i) => (campos[`adjuntos[${i}]`] = a));
      return enviarFormulario(`/admin/reclamos/${id}/mensajes`, campos);
    },
    {
      invalidar: [['reclamos', 'ficha', id]],
      exito: 'Mensaje enviado al cliente.',
      alTerminar: () => {
        setTexto('');
        setArchivos([]);
      },
    },
  );
  const bajar = async (doc: number, nombre: string) => {
    try {
      await descargar(`/admin/reclamos/${id}/adjuntos/${doc}`, nombre);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    }
  };

  const r = ficha.data;
  const abierto = r && ['RECIBIDO', 'EN_REVISION'].includes(r.estado.codigo);
  return (
    <Modal abierto lateral ancho="max-w-2xl" titulo={r ? `Reclamo N° ${r.numero}` : 'Reclamo'} onCerrar={onCerrar}>
      {!r ? (
        <Cargando />
      ) : (
        <div className="space-y-5">
          <div className="flex flex-wrap items-center gap-2">
            <EstadoReclamo r={r} />
            <span className="text-sm text-tenue">
              {r.tipo.nombre} · presentado {fecha(r.creado_en)}
            </span>
          </div>
          {r.plazo_vencido && <Aviso>Venció el plazo de respuesta ({fecha(r.plazo_respuesta)}).</Aviso>}
          <div className="grid grid-cols-2 gap-3 text-sm">
            <div>
              <span className="text-tenue">Cliente</span>
              <p className="font-medium">{r.cliente ? `${r.cliente.nombre} (${r.cliente.codigo})` : '—'}</p>
            </div>
            <div>
              <span className="text-tenue">Guía</span>
              <p className="font-mono font-medium">{r.guia?.numero ?? '—'}</p>
            </div>
            <div>
              <span className="text-tenue">Reclamado</span>
              <p className="font-medium">{bs(r.monto_reclamado)}</p>
            </div>
            <div>
              <span className="text-tenue">{r.monto_aprobado != null ? 'Aprobado' : 'Tope asegurado'}</span>
              <p className="font-medium">{r.monto_aprobado != null ? bs(r.monto_aprobado) : r.tope_asegurado != null ? bs(r.tope_asegurado) : 'No iba asegurado'}</p>
            </div>
          </div>
          <p className="rounded-marca bg-fondo p-3 text-sm whitespace-pre-wrap">{r.descripcion}</p>
          {r.resolucion && (
            <p className="text-sm">
              <b>Resolución:</b> {r.resolucion}
            </p>
          )}
          {r.datos_bancarios && Object.keys(r.datos_bancarios).length > 0 && (
            <div className="text-sm">
              <b>Datos para el pago</b>
              <ul className="text-tenue">
                {Object.entries(r.datos_bancarios).map(([k, v]) => (
                  <li key={k}>
                    {k.replace(/_/g, ' ')}: {String(v)}
                  </li>
                ))}
              </ul>
            </div>
          )}

          <div className="flex flex-wrap gap-2">
            {r.estado.codigo === 'RECIBIDO' && (
              <Boton variante="secundario" icono="manage_search" cargando={revisar.isPending} onClick={() => revisar.mutate(undefined)}>
                Poner en revisión
              </Boton>
            )}
            {abierto && (
              <>
                <Boton icono="check" onClick={() => setAccion('aprobar')}>
                  Aprobar
                </Boton>
                <Boton variante="peligro" icono="close" onClick={() => setAccion('rechazar')}>
                  Rechazar
                </Boton>
              </>
            )}
            {r.estado.codigo === 'APROBADO' && (
              <Boton icono="payments" onClick={() => setAccion('pagar')}>
                Marcar pagado
              </Boton>
            )}
          </div>

          <Panel titulo="Conversación e historial">
            <ol className="space-y-2">
              {r.timeline.map((t) => (
                <li key={t.id} className={`rounded-marca p-2 text-sm ${t.autor === 'EMPRESA' ? 'ml-8 bg-marca/10' : t.autor === 'CLIENTE' ? 'mr-8 bg-fondo' : 'text-center text-xs text-tenue'}`}>
                  {t.texto && <p className="whitespace-pre-wrap">{t.texto}</p>}
                  {t.archivo && (
                    <button type="button" className="inline-flex items-center gap-1 text-marca-texto underline" onClick={() => bajar(t.id, t.archivo!.nombre)}>
                      <Icono nombre="attach_file" className="text-base" />
                      {t.archivo.nombre}
                    </button>
                  )}
                  <p className="text-xs text-tenue">
                    {t.autor === 'EMPRESA' ? 'Empresa' : t.autor === 'CLIENTE' ? 'Cliente' : t.autor} · {fecha(t.fecha)} {t.fecha.slice(11, 16)}
                  </p>
                </li>
              ))}
            </ol>
            <div className="mt-3 space-y-2">
              <AreaTexto etiqueta="Escribirle al cliente" value={texto} onChange={(e) => setTexto(e.target.value)} error={responder.errores.texto} rows={2} />
              <div className="flex flex-wrap items-center justify-between gap-2">
                <input
                  type="file"
                  multiple
                  accept=".pdf,image/*"
                  aria-label="Adjuntos"
                  className="text-sm"
                  onChange={(e) => setArchivos(Array.from(e.target.files ?? []).slice(0, 5))}
                />
                <Boton icono="send" cargando={responder.isPending} disabled={!texto.trim() && !archivos.length} onClick={() => responder.mutate(undefined)}>
                  Enviar
                </Boton>
              </div>
              {Object.entries(responder.errores)
                .filter(([k]) => k.startsWith('adjuntos'))
                .map(([k, v]) => (
                  <span key={k} className="block text-xs text-peligro">
                    {v}
                  </span>
                ))}
            </div>
          </Panel>
          {accion && <AccionReclamo reclamo={r} accion={accion} onCerrar={() => setAccion(null)} />}
        </div>
      )}
    </Modal>
  );
}

function AccionReclamo({ reclamo, accion, onCerrar }: { reclamo: Detalle; accion: Exclude<Accion, null>; onCerrar: () => void }) {
  const tope = reclamo.tope_asegurado;
  const [monto, setMonto] = useState(String(tope != null ? Math.min(reclamo.monto_reclamado, tope) : reclamo.monto_reclamado));
  const [resolucion, setResolucion] = useState('');
  const [referencia, setReferencia] = useState('');
  const [aCuenta, setACuenta] = useState(false);
  const g = useGuardar(
    async () => {
      const path = { params: { path: { reclamo: reclamo.id } as never } };
      if (accion === 'aprobar') return datos(api.POST('/admin/reclamos/{reclamo}/aprobar', { ...path, body: { monto_aprobado: Number(monto || 0), resolucion: resolucion || null } as never }));
      if (accion === 'rechazar') return datos(api.POST('/admin/reclamos/{reclamo}/rechazar', { ...path, body: { resolucion } as never }));
      return datos(api.POST('/admin/reclamos/{reclamo}/pagar', { ...path, body: { referencia: referencia || null, a_cuenta_corriente: aCuenta } as never }));
    },
    { invalidar: [['reclamos']], exito: accion === 'aprobar' ? 'Reclamo aprobado.' : accion === 'rechazar' ? 'Reclamo rechazado.' : 'Reclamo pagado.', alTerminar: onCerrar },
  );
  const titulo = accion === 'aprobar' ? 'Aprobar reclamo' : accion === 'rechazar' ? 'Rechazar reclamo' : 'Marcar como pagado';
  const pasaTope = accion === 'aprobar' && tope != null && Number(monto) > tope;
  return (
    <Modal
      abierto
      titulo={titulo}
      onCerrar={onCerrar}
      pie={
        <Boton
          variante={accion === 'rechazar' ? 'peligro' : 'primario'}
          cargando={g.isPending}
          disabled={(accion === 'rechazar' && !resolucion.trim()) || pasaTope || (accion === 'aprobar' && monto === '')}
          onClick={() => g.mutate(undefined)}
        >
          {titulo}
        </Boton>
      }
    >
      <div className="space-y-4">
        {g.errores.estado && <Aviso>{g.errores.estado}</Aviso>}
        {accion === 'aprobar' && (
          <>
            <Campo
              etiqueta="Monto aprobado (Bs) *"
              type="number"
              min={0}
              step="0.01"
              value={monto}
              onChange={(e) => setMonto(e.target.value)}
              error={g.errores.monto_aprobado ?? (pasaTope ? `No puede pasar lo asegurado (${bs(tope)}).` : undefined)}
              ayuda={tope != null ? `Hasta ${bs(tope)} (asegurado).` : `Reclamó ${bs(reclamo.monto_reclamado)}.`}
            />
            <AreaTexto etiqueta="Resolución" value={resolucion} onChange={(e) => setResolucion(e.target.value)} rows={3} />
          </>
        )}
        {accion === 'rechazar' && <AreaTexto etiqueta="Por qué se rechaza *" value={resolucion} onChange={(e) => setResolucion(e.target.value)} error={g.errores.resolucion} rows={3} />}
        {accion === 'pagar' && (
          <>
            <p className="text-sm">
              Monto aprobado: <b>{bs(reclamo.monto_aprobado)}</b>
            </p>
            <Interruptor etiqueta="Abonar a su cuenta corriente" ayuda="Para clientes con crédito, en vez de transferir." checked={aCuenta} onChange={setACuenta} />
            {!aCuenta && <Campo etiqueta="Comprobante de la transferencia" value={referencia} onChange={(e) => setReferencia(e.target.value)} error={g.errores.referencia} />}
            {g.errores.a_cuenta_corriente && <Aviso>{g.errores.a_cuenta_corriente}</Aviso>}
          </>
        )}
      </div>
    </Modal>
  );
}
