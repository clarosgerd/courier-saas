import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router';
import { api, datos, descargar } from '@/api/cliente';
import { useUsuariosActivos } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Selector } from '@comun/ui/campos';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Estado = 'NUEVO' | 'EN_ATENCION' | 'RESPONDIDO' | 'CERRADO' | 'SPAM';
type Mensaje = {
  id: number;
  codigo: string;
  asunto: string;
  asunto_nombre: string;
  nombre: string;
  email: string | null;
  celular: string | null;
  ciudad: string | null;
  estado: Estado;
  primera_linea: string;
  responsable: string | null;
  creado_en: string;
  hace_horas: number;
};
type Detalle = Mensaje & {
  mensaje: string;
  guia_numero: string | null;
  guia: {
    id: string;
    numero: number;
    estado: string;
    nombre_publico: string;
  } | null;
  cliente: {
    id: number;
    nombre: string;
    nit: string | null;
    nro_documento: string | null;
  } | null;
  tiene_adjunto: boolean;
  datos: Record<string, unknown> | null;
  alta_cliente: {
    tipo_persona: string;
    nombre: string;
    razon_social: string | null;
    nit: string | null;
    email: string | null;
    celular: string | null;
  } | null;
  respuestas: {
    canal: 'EMAIL' | 'WHATSAPP' | 'NOTA';
    texto: string;
    usuario: string | null;
    en: string;
  }[];
};
type Meta = {
  promedio_respuesta_horas: number | null;
  sin_responder_24h: number;
  nuevos: number;
};

const ESTADOS: Record<Estado, { texto: string; tono: 'azul' | 'amarillo' | 'verde' | 'gris' | 'rojo' }> = {
  NUEVO: { texto: 'Nuevo', tono: 'azul' },
  EN_ATENCION: { texto: 'En atención', tono: 'amarillo' },
  RESPONDIDO: { texto: 'Respondido', tono: 'verde' },
  CERRADO: { texto: 'Cerrado', tono: 'gris' },
  SPAM: { texto: 'Spam', tono: 'rojo' },
};
const ASUNTOS = [
  { valor: 'CONSULTA', texto: 'Consulta' },
  { valor: 'COTIZACION_EMPRESA', texto: 'Cotización para empresa' },
  { valor: 'CUENTA_CORPORATIVA', texto: 'Cuenta corporativa' },
  { valor: 'RECLAMO', texto: 'Reclamo' },
  { valor: 'SUGERENCIA', texto: 'Sugerencia' },
  { valor: 'TRABAJO', texto: 'Trabajo' },
  { valor: 'OTRO', texto: 'Otro' },
];
const CANALES = {
  EMAIL: { texto: 'Correo', icono: 'mail' },
  WHATSAPP: { texto: 'WhatsApp', icono: 'chat' },
  NOTA: { texto: 'Nota interna', icono: 'sticky_note_2' },
};
const fechaHora = (iso: string) => `${iso.slice(8, 10)}/${iso.slice(5, 7)} ${iso.slice(11, 16)}`;
const hace = (h: number) => (h < 1 ? 'hace minutos' : h < 24 ? `hace ${Math.floor(h)} h` : `hace ${Math.floor(h / 24)} d`);

/** ADM-23 Mensajes de contacto: lo que llega por el formulario del sitio, con responsable, respuestas y estado. */
export function Mensajes() {
  const { perfil, puede } = useSesion();
  const [filtros, setFiltros] = useState({
    asunto: '',
    estado: '',
    responsable_id: '',
    desde: '',
    hasta: '',
  });
  const [abierto, setAbierto] = useState<number | null>(null);
  // La lista del personal pide usuario.gestionar; sin ese permiso igual se puede tomar el mensaje (Asignarme).
  const usuarios = useUsuariosActivos(puede('usuario.gestionar'));
  const lista = useQuery({
    queryKey: ['mensajes', filtros],
    queryFn: async () =>
      (await datos(
        api.GET('/admin/mensajes', {
          params: {
            query: Object.fromEntries(Object.entries(filtros).filter(([, v]) => v)) as never,
          },
        }),
      )) as unknown as { data: Mensaje[]; meta: Meta },
  });
  const meta = lista.data?.meta;

  return (
    <>
      <Encabezado titulo="Mensajes de contacto" subtitulo="Lo que escriben los visitantes desde el sitio web." />
      <div className="mb-4 grid gap-4 sm:grid-cols-3">
        <Kpi etiqueta="Nuevos" valor={meta ? String(meta.nuevos) : '—'} icono="mark_email_unread" tono="azul" />
        <Kpi etiqueta="Sin responder hace +24 h" valor={meta ? String(meta.sin_responder_24h) : '—'} icono="schedule" tono={meta?.sin_responder_24h ? 'rojo' : 'verde'} />
        <Kpi etiqueta="Tiempo promedio de respuesta" valor={meta?.promedio_respuesta_horas != null ? `${meta.promedio_respuesta_horas.toFixed(1)} h` : '—'} icono="timer" tono="naranja" />
      </div>
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
          <Selector etiqueta="Asunto" vacio="Todos" opciones={ASUNTOS} value={filtros.asunto} onChange={(e) => setFiltros({ ...filtros, asunto: e.target.value })} />
          <Selector
            etiqueta="Estado"
            vacio="Activos (sin spam)"
            opciones={Object.entries(ESTADOS).map(([valor, e]) => ({
              valor,
              texto: e.texto,
            }))}
            value={filtros.estado}
            onChange={(e) => setFiltros({ ...filtros, estado: e.target.value })}
          />
          <Selector
            etiqueta="Responsable"
            disabled={!usuarios.data}
            vacio="Todos"
            opciones={(usuarios.data ?? []).map((u) => ({
              valor: String(u.id),
              texto: u.name,
            }))}
            value={filtros.responsable_id}
            onChange={(e) =>
              setFiltros({
                ...filtros,
                responsable_id: e.target.value,
              })
            }
          />
          <Campo etiqueta="Desde" type="date" value={filtros.desde} onChange={(e) => setFiltros({ ...filtros, desde: e.target.value })} />
          <Campo etiqueta="Hasta" type="date" value={filtros.hasta} onChange={(e) => setFiltros({ ...filtros, hasta: e.target.value })} />
        </div>
        {lista.isLoading ? (
          <Cargando />
        ) : (
          <Tabla
            filas={lista.data?.data ?? []}
            clave={(m) => m.id}
            onFila={(m) => setAbierto(m.id)}
            vacio="No hay mensajes con esos filtros."
            columnas={[
              {
                titulo: 'Mensaje',
                celda: (m) => (
                  <div className={m.estado === 'NUEVO' ? 'font-semibold' : ''}>
                    {m.nombre} <span className="text-xs text-tenue">· {m.codigo}</span>
                    <div className="line-clamp-1 text-xs text-tenue">{m.primera_linea}</div>
                  </div>
                ),
              },
              { titulo: 'Asunto', celda: (m) => m.asunto_nombre },
              {
                titulo: 'Responsable',
                celda: (m) => m.responsable ?? <span className="text-tenue">Sin asignar</span>,
              },
              {
                titulo: 'Recibido',
                celda: (m) => <span title={fechaHora(m.creado_en)}>{hace(m.hace_horas)}</span>,
              },
              {
                titulo: 'Estado',
                celda: (m) => <Insignia tono={ESTADOS[m.estado].tono}>{ESTADOS[m.estado].texto}</Insignia>,
              },
            ]}
          />
        )}
      </Panel>
      {abierto && <FichaMensaje id={abierto} yo={{ id: perfil?.id ?? 0, nombre: perfil?.name ?? '' }} usuarios={usuarios.data ?? []} onCerrar={() => setAbierto(null)} />}
    </>
  );
}

function FichaMensaje({ id, yo, usuarios, onCerrar }: { id: number; yo: { id: number; nombre: string }; usuarios: { id: number; name: string }[]; onCerrar: () => void }) {
  const navigate = useNavigate();
  const [canal, setCanal] = useState<'EMAIL' | 'WHATSAPP' | 'NOTA'>('EMAIL');
  const [texto, setTexto] = useState('');
  const detalle = useQuery({
    queryKey: ['mensajes', 'detalle', id],
    queryFn: async () =>
      (
        await datos(
          api.GET('/admin/mensajes/{mensaje}', {
            params: { path: { mensaje: id } as never },
          }),
        )
      ).data as unknown as Detalle,
  });
  const ruta = { params: { path: { mensaje: id } as never } };
  const invalidar = [['mensajes']];
  const asignar = useGuardar(
    async (user_id: number | null) =>
      datos(
        api.POST('/admin/mensajes/{mensaje}/asignar', {
          ...ruta,
          body: { user_id } as never,
        }),
      ),
    {
      invalidar,
      exito: 'Responsable actualizado.',
    },
  );
  const responder = useGuardar(
    async () =>
      datos(
        api.POST('/admin/mensajes/{mensaje}/responder', {
          ...ruta,
          body: { canal, texto } as never,
        }),
      ),
    {
      invalidar,
      exito: canal === 'NOTA' ? 'Nota agregada.' : 'Respuesta enviada.',
      alTerminar: () => setTexto(''),
    },
  );
  const cambiarEstado = useGuardar(
    async (estado: 'EN_ATENCION' | 'CERRADO' | 'SPAM') =>
      datos(
        api.POST('/admin/mensajes/{mensaje}/estado', {
          ...ruta,
          body: { estado } as never,
        }),
      ),
    {
      invalidar,
      exito: 'Estado actualizado.',
    },
  );

  const m = detalle.data;
  const sinCanal = m && ((canal === 'EMAIL' && !m.email) || (canal === 'WHATSAPP' && !m.celular));
  const cerrado = m && (m.estado === 'CERRADO' || m.estado === 'SPAM');

  return (
    <Modal abierto lateral ancho="max-w-2xl" titulo={m ? `Mensaje ${m.codigo}` : 'Mensaje'} onCerrar={onCerrar}>
      {!m ? (
        <Cargando />
      ) : (
        <div className="space-y-5">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <b className="text-lg">{m.nombre}</b>
              <div className="text-sm text-tenue">{[m.email, m.celular, m.ciudad].filter(Boolean).join(' · ')}</div>
              <div className="mt-1 text-xs text-tenue">
                {m.asunto_nombre} · {fechaHora(m.creado_en)}
              </div>
            </div>
            <Insignia tono={ESTADOS[m.estado].tono}>{ESTADOS[m.estado].texto}</Insignia>
          </div>

          <p className="whitespace-pre-wrap rounded-marca bg-fondo p-3 text-sm">{m.mensaje}</p>

          {(m.guia || m.guia_numero || m.cliente || m.tiene_adjunto) && (
            <div className="space-y-1 text-sm">
              {m.guia ? (
                <div>
                  <Icono nombre="local_shipping" className="align-middle text-tenue" /> Guía <b>{m.guia.numero}</b> · {m.guia.nombre_publico}
                </div>
              ) : (
                m.guia_numero && (
                  <div>
                    <Icono nombre="local_shipping" className="align-middle text-tenue" /> Guía {m.guia_numero} <span className="text-tenue">(no encontrada)</span>
                  </div>
                )
              )}
              {m.cliente && (
                <div>
                  <Icono nombre="person" className="align-middle text-tenue" /> Cliente <b>{m.cliente.nombre}</b> {m.cliente.nit && <span className="text-tenue">· NIT {m.cliente.nit}</span>}
                </div>
              )}
              {m.tiene_adjunto && (
                <button
                  type="button"
                  className="inline-flex items-center gap-1 font-semibold text-marca-texto hover:underline"
                  onClick={() => descargar(`/admin/mensajes/${m.id}/adjunto`, `adjunto-${m.codigo}`)}
                >
                  <Icono nombre="attach_file" /> Descargar adjunto
                </button>
              )}
            </div>
          )}

          {m.alta_cliente && (
            <div className="flex flex-wrap items-center justify-between gap-3 rounded-marca border border-borde p-3">
              <div className="text-sm">
                Pide una cuenta corporativa para <b>{m.alta_cliente.razon_social ?? m.alta_cliente.nombre}</b>
                {m.alta_cliente.nit && <span className="text-tenue"> · NIT {m.alta_cliente.nit}</span>}
              </div>
              <Boton
                variante="secundario"
                icono="person_add"
                onClick={() =>
                  navigate('/clientes', {
                    state: { alta: m.alta_cliente },
                  })
                }
              >
                Dar de alta
              </Boton>
            </div>
          )}

          <div className="flex flex-wrap items-end gap-2">
            <div className="min-w-48 flex-1">
              {usuarios.length === 0 ? (
                <div className="text-sm">
                  <span className="text-tenue">Responsable:</span> {m.responsable ?? 'Sin asignar'}
                </div>
              ) : (
                <Selector
                  etiqueta="Responsable"
                  vacio="Sin asignar"
                  opciones={usuarios.map((u) => ({
                    valor: String(u.id),
                    texto: u.name,
                  }))}
                  value={String(usuarios.find((u) => u.name === m.responsable)?.id ?? '')}
                  onChange={(e) => asignar.mutate(e.target.value ? Number(e.target.value) : null)}
                  disabled={asignar.isPending}
                />
              )}
            </div>
            {m.responsable !== yo.nombre && (
              <Boton variante="secundario" icono="front_hand" cargando={asignar.isPending && asignar.variables === yo.id} onClick={() => asignar.mutate(yo.id)}>
                Asignarme
              </Boton>
            )}
          </div>

          <div>
            <h3 className="mb-2 text-sm font-bold">Seguimiento</h3>
            {m.respuestas.length === 0 ? (
              <p className="text-sm text-tenue">Todavía no se respondió.</p>
            ) : (
              <ol className="space-y-2">
                {m.respuestas.map((r, i) => (
                  <li key={i} className={`rounded-marca p-3 text-sm ${r.canal === 'NOTA' ? 'border border-dashed border-borde' : 'bg-fondo'}`}>
                    <div className="mb-1 flex items-center gap-1 text-xs text-tenue">
                      <Icono nombre={CANALES[r.canal].icono} /> {CANALES[r.canal].texto} · {r.usuario ?? '—'} · {fechaHora(r.en)}
                    </div>
                    <p className="whitespace-pre-wrap">{r.texto}</p>
                  </li>
                ))}
              </ol>
            )}
          </div>

          <form
            className="space-y-3"
            onSubmit={(e) => {
              e.preventDefault();
              responder.mutate(undefined);
            }}
          >
            <div role="radiogroup" aria-label="Canal" className="flex gap-2">
              {(Object.keys(CANALES) as (keyof typeof CANALES)[]).map((c) => (
                <button
                  key={c}
                  type="button"
                  role="radio"
                  aria-checked={canal === c}
                  onClick={() => setCanal(c)}
                  className={`inline-flex items-center gap-1 rounded-marca border px-3 py-1.5 text-sm ${canal === c ? 'border-marca bg-marca/10 font-semibold text-marca-texto' : 'border-borde text-tenue'}`}
                >
                  <Icono nombre={CANALES[c].icono} /> {CANALES[c].texto}
                </button>
              ))}
            </div>
            <AreaTexto
              etiqueta={canal === 'NOTA' ? 'Nota interna' : 'Respuesta'}
              rows={4}
              value={texto}
              onChange={(e) => setTexto(e.target.value)}
              error={responder.errores.texto ?? responder.errores.canal}
            />
            {sinCanal && <p className="text-xs text-peligro">El mensaje no tiene {canal === 'EMAIL' ? 'correo' : 'celular'} para responder por ese canal.</p>}
            <div className="flex flex-wrap justify-between gap-2">
              <div className="flex gap-2">
                {cerrado ? (
                  <Boton variante="secundario" icono="undo" cargando={cambiarEstado.isPending} onClick={() => cambiarEstado.mutate('EN_ATENCION')}>
                    Reabrir
                  </Boton>
                ) : (
                  <>
                    <Boton variante="secundario" icono="check_circle" cargando={cambiarEstado.isPending && cambiarEstado.variables === 'CERRADO'} onClick={() => cambiarEstado.mutate('CERRADO')}>
                      Cerrar
                    </Boton>
                    <Boton variante="fantasma" icono="report" cargando={cambiarEstado.isPending && cambiarEstado.variables === 'SPAM'} onClick={() => cambiarEstado.mutate('SPAM')}>
                      Es spam
                    </Boton>
                  </>
                )}
              </div>
              <Boton type="submit" icono={canal === 'NOTA' ? 'note_add' : 'send'} cargando={responder.isPending} disabled={!texto.trim() || !!sinCanal}>
                {canal === 'NOTA' ? 'Agregar nota' : 'Responder'}
              </Boton>
            </div>
          </form>
        </div>
      )}
    </Modal>
  );
}
