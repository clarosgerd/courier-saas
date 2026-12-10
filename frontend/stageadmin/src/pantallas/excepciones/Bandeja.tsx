import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useUsuariosActivos } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Panel, Vacio } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Selector } from '@comun/ui/campos';
import { entero } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Paginador } from '@comun/ui/Paginador';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { SEVERIDADES, Severidad } from './Reglas';

export const TIPOS_EXCEPCION: Record<string, string> = {
  SIN_LECTURA: 'Sin lectura',
  FUERA_SECUENCIA: 'Fuera de secuencia',
  FALTANTE_MANIFIESTO: 'Faltante',
  SOBRANTE: 'Sobrante',
  RIESGO_SLA: 'Riesgo de SLA',
  DANO: 'Daño',
  CAMBIO_NO_APLICADO: 'Cambio sin aplicar',
  SIN_SINCRONIZAR: 'Celular sin sincronizar',
};
const ESTADOS = { ABIERTA: ['Abierta', 'rojo'], EN_GESTION: ['En gestión', 'amarillo'], CERRADA: ['Cerrada', 'verde'] } as const;
const RESOLUCIONES: Record<string, string> = { ENCONTRADA: 'Encontrada', REPROGRAMADA: 'Reprogramada', RECLAMO: 'Pasó a reclamo', PERDIDA: 'Perdida', FALSA_ALARMA: 'Falsa alarma' };

type Excepcion = {
  id: number;
  tipo: string;
  severidad: 'BAJA' | 'MEDIA' | 'ALTA';
  estado: keyof typeof ESTADOS;
  resolucion: string | null;
  detalle: string | null;
  guia: { id: string; numero: number; estado: string } | null;
  pieza: { id: number; codigo: string; estado: string } | null;
  ultimo_evento: { estado: string; ocurrido_en: string; hace_horas: number | null } | null;
  sucursal: { id: number; abreviatura: string | null; nombre: string } | null;
  responsable: { id: number; nombre: string } | null;
  regla_codigo: string | null;
  dispositivo: { id: number; modelo: string | null; usuario: string | null } | null;
  detectada_en: string | null;
  antiguedad_horas: number | null;
  cerrada_en: string | null;
};
type Detalle = Excepcion & {
  regla: { id: number; codigo: string; descripcion: string; condicion_texto: string } | null;
  timeline: { tipo: 'EVENTO' | 'LECTURA'; cuando: string | null; estado: string | null; detalle: string | null; usuario: string | null }[];
  notas: { id: number; texto: string; autor: string | null; creada_en: string | null }[];
  reclamos: { id: number; numero: number; tipo: string; estado: string }[];
  resoluciones: { codigo: string; descripcion: string }[];
};
type Lista = { data: Excepcion[]; meta: { pagina: number; paginas: number; total: number; pendientes_por_severidad: Record<string, number> } };

const horas = (h: number | null) => (h == null ? '—' : h < 48 ? `${h} h` : `${Math.floor(h / 24)} d`);
/** Fecha y hora "de reloj" (la API las manda sin convertir de zona). */
const cuando = (iso: string | null) => (iso ? `${iso.slice(8, 10)}/${iso.slice(5, 7)} ${iso.slice(11, 16)}` : '—');
const EstadoExc = ({ e }: { e: Excepcion }) => <Insignia tono={ESTADOS[e.estado][1]}>{e.estado === 'CERRADA' && e.resolucion ? (RESOLUCIONES[e.resolucion] ?? e.resolucion) : ESTADOS[e.estado][0]}</Insignia>;

/** Bandeja de excepciones (LOG-02): lo que detectan las reglas de ADM-16 y lo registrado a mano. */
export function Bandeja() {
  const { perfil } = useSesion();
  const [filtros, setFiltros] = useState({ estado: 'pendientes', tipo: '', severidad: '', responsable_id: '', q: '' });
  const [pagina, setPagina] = useState(1);
  const [abierta, setAbierta] = useState<number | null>(null);
  const [nueva, setNueva] = useState(false);
  const query = { ...Object.fromEntries(Object.entries(filtros).filter(([, v]) => v !== '')), page: pagina };
  const lista = useQuery({
    queryKey: ['excepciones', query],
    queryFn: async () => (await datos(api.GET('/excepciones', { params: { query: query as never } }))) as unknown as Lista,
  });
  const filtrar = (cambios: Partial<typeof filtros>) => {
    setFiltros({ ...filtros, ...cambios });
    setPagina(1);
  };
  const sev = lista.data?.meta.pendientes_por_severidad ?? {};

  return (
    <>
      <Encabezado
        titulo="Bandeja de excepciones"
        subtitulo="Piezas sin lectura, faltantes, daños o envíos en riesgo de vencer: asignalos, dejá notas y resolvelos."
        accion={
          <Boton icono="add" onClick={() => setNueva(true)}>
            Registrar excepción
          </Boton>
        }
      />
      <div className="mb-4 grid gap-4 sm:grid-cols-3">
        <Kpi icono="priority_high" etiqueta="Severidad alta" valor={entero(sev.ALTA ?? 0)} tono="rojo" />
        <Kpi icono="warning" etiqueta="Severidad media" valor={entero(sev.MEDIA ?? 0)} tono="naranja" />
        <Kpi icono="info" etiqueta="Severidad baja" valor={entero(sev.BAJA ?? 0)} />
      </div>
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-5">
          <Campo etiqueta="Guía o pieza" value={filtros.q} onChange={(e) => filtrar({ q: e.target.value })} placeholder="Número o código" />
          <Selector
            etiqueta="Estado"
            opciones={[
              { valor: 'pendientes', texto: 'Pendientes' },
              { valor: 'ABIERTA', texto: 'Abiertas' },
              { valor: 'EN_GESTION', texto: 'En gestión' },
              { valor: 'CERRADA', texto: 'Cerradas' },
            ]}
            value={filtros.estado}
            onChange={(e) => filtrar({ estado: e.target.value })}
          />
          <Selector etiqueta="Tipo" vacio="Todos" opciones={Object.entries(TIPOS_EXCEPCION).map(([valor, texto]) => ({ valor, texto }))} value={filtros.tipo} onChange={(e) => filtrar({ tipo: e.target.value })} />
          <Selector etiqueta="Severidad" vacio="Todas" opciones={SEVERIDADES} value={filtros.severidad} onChange={(e) => filtrar({ severidad: e.target.value })} />
          <Selector
            etiqueta="Responsable"
            vacio="Cualquiera"
            opciones={[
              { valor: String(perfil?.id ?? ''), texto: 'Asignadas a mí' },
              { valor: '0', texto: 'Sin asignar' },
            ]}
            value={filtros.responsable_id}
            onChange={(e) => filtrar({ responsable_id: e.target.value })}
          />
        </div>
        {lista.isLoading ? (
          <Cargando />
        ) : (
          <>
            <Tabla
              filas={lista.data?.data ?? []}
              clave={(e) => e.id}
              onFila={(e) => setAbierta(e.id)}
              vacio="No hay excepciones con estos filtros."
              columnas={[
                { titulo: 'Severidad', celda: (e) => <Severidad s={e.severidad} /> },
                {
                  titulo: 'Excepción',
                  celda: (e) => (
                    <div>
                      <b>{TIPOS_EXCEPCION[e.tipo] ?? e.tipo}</b>
                      <div className="max-w-xs truncate text-xs text-tenue">{e.detalle ?? e.regla_codigo ?? ''}</div>
                    </div>
                  ),
                },
                {
                  titulo: 'Guía / pieza',
                  celda: (e) => (
                    <div className="font-mono text-xs">
                      {e.guia ? <b>{e.guia.numero}</b> : e.dispositivo ? `${e.dispositivo.usuario ?? ''} · ${e.dispositivo.modelo ?? ''}` : '—'}
                      {e.pieza && <div className="text-tenue">{e.pieza.codigo}</div>}
                    </div>
                  ),
                },
                { titulo: 'Último evento', celda: (e) => (e.ultimo_evento ? `${e.ultimo_evento.estado} · hace ${horas(e.ultimo_evento.hace_horas)}` : '—') },
                { titulo: 'Sucursal', celda: (e) => e.sucursal?.abreviatura ?? e.sucursal?.nombre ?? '—' },
                { titulo: 'Responsable', celda: (e) => e.responsable?.nombre ?? <span className="text-tenue">Sin asignar</span> },
                { titulo: 'Antigüedad', className: 'text-right', celda: (e) => horas(e.antiguedad_horas) },
                { titulo: 'Estado', celda: (e) => <EstadoExc e={e} /> },
              ]}
            />
            {lista.data && lista.data.meta.paginas > 1 && (
              <Paginador meta={{ current_page: lista.data.meta.pagina, last_page: lista.data.meta.paginas, total: lista.data.meta.total }} pagina={pagina} onPagina={setPagina} nombre="excepciones" />
            )}
          </>
        )}
      </Panel>
      {abierta && <FichaExcepcion id={abierta} onCerrar={() => setAbierta(null)} />}
      {nueva && (
        <NuevaExcepcion
          onCerrar={() => setNueva(false)}
          onCreada={(id) => {
            setNueva(false);
            setAbierta(id);
          }}
        />
      )}
    </>
  );
}

function NuevaExcepcion({ onCerrar, onCreada }: { onCerrar: () => void; onCreada: (id: number) => void }) {
  const [f, setF] = useState({ tipo: 'DANO', severidad: 'MEDIA', referencia: '', detalle: '' });
  const g = useGuardar(
    async () => {
      const ref = f.referencia.trim();
      const esGuia = /^\d+$/.test(ref);
      return (
        await datos(
          api.POST('/excepciones', {
            body: { tipo: f.tipo, severidad: f.severidad, detalle: f.detalle, codigo_pieza: esGuia ? null : ref, numero_guia: esGuia ? Number(ref) : null } as never,
          }),
        )
      ).data as unknown as Detalle;
    },
    { invalidar: [['excepciones']], exito: 'Excepción registrada.', alTerminar: (d) => onCreada(d.id) },
  );
  return (
    <Modal
      abierto
      titulo="Registrar excepción"
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} disabled={!f.referencia.trim() || !f.detalle.trim()} onClick={() => g.mutate(undefined)}>
          Registrar
        </Boton>
      }
    >
      <div className="space-y-4">
        <Grilla>
          <Selector etiqueta="Tipo *" opciones={Object.entries(TIPOS_EXCEPCION).map(([valor, texto]) => ({ valor, texto }))} value={f.tipo} onChange={(e) => setF({ ...f, tipo: e.target.value })} error={g.errores.tipo} />
          <Selector etiqueta="Severidad *" opciones={SEVERIDADES} value={f.severidad} onChange={(e) => setF({ ...f, severidad: e.target.value })} />
        </Grilla>
        <Campo
          etiqueta="Guía o pieza *"
          value={f.referencia}
          onChange={(e) => setF({ ...f, referencia: e.target.value })}
          error={g.errores.codigo_pieza ?? g.errores.numero_guia}
          placeholder="90104 o EMP-00090104-1/1"
        />
        <AreaTexto etiqueta="Qué pasó *" value={f.detalle} onChange={(e) => setF({ ...f, detalle: e.target.value })} error={g.errores.detalle} rows={3} />
      </div>
    </Modal>
  );
}

function FichaExcepcion({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { perfil, puede } = useSesion();
  const usuarios = useUsuariosActivos(puede('usuario.gestionar'));
  const [nota, setNota] = useState('');
  const [resolviendo, setResolviendo] = useState(false);
  const ficha = useQuery({
    queryKey: ['excepciones', 'ficha', id],
    queryFn: async () => (await datos(api.GET('/excepciones/{excepcion}', { params: { path: { excepcion: id } as never } }))).data as unknown as Detalle,
  });
  const actualizar = useGuardar(async (cambios: { responsable_id?: number | null; severidad?: string }) => datos(api.PATCH('/excepciones/{excepcion}', { params: { path: { excepcion: id } as never }, body: cambios as never })), {
    invalidar: [['excepciones']],
  });
  const anotar = useGuardar(async () => datos(api.POST('/excepciones/{excepcion}/notas', { params: { path: { excepcion: id } as never }, body: { texto: nota } as never })), {
    invalidar: [['excepciones', 'ficha', id]],
    alTerminar: () => setNota(''),
  });

  const e = ficha.data;
  const abierta = e && e.estado !== 'CERRADA';
  return (
    <Modal abierto lateral ancho="max-w-2xl" titulo={e ? `${TIPOS_EXCEPCION[e.tipo] ?? e.tipo} · #${e.id}` : 'Excepción'} onCerrar={onCerrar}>
      {!e ? (
        <Cargando />
      ) : (
        <div className="space-y-5">
          <div className="flex flex-wrap items-center gap-2">
            <Severidad s={e.severidad} />
            <EstadoExc e={e} />
            <span className="text-sm text-tenue">Detectada {cuando(e.detectada_en)}</span>
          </div>
          {e.detalle && <p className="text-sm">{e.detalle}</p>}
          {e.regla && (
            <p className="text-sm text-tenue">
              Regla <b className="font-mono">{e.regla.codigo}</b>: {e.regla.condicion_texto}
            </p>
          )}
          <div className="grid grid-cols-2 gap-3 text-sm">
            <div>
              <span className="text-tenue">Guía</span>
              <p className="font-mono font-medium">{e.guia ? `${e.guia.numero} (${e.guia.estado})` : '—'}</p>
            </div>
            <div>
              <span className="text-tenue">Pieza</span>
              <p className="font-mono font-medium">{e.pieza?.codigo ?? '—'}</p>
            </div>
            <div>
              <span className="text-tenue">Sucursal</span>
              <p className="font-medium">{e.sucursal?.nombre ?? '—'}</p>
            </div>
            <div>
              <span className="text-tenue">Responsable</span>
              <p className="font-medium">{e.responsable?.nombre ?? 'Sin asignar'}</p>
            </div>
          </div>

          {abierta && (
            <div className="flex flex-wrap items-end gap-2">
              {e.responsable?.id !== perfil?.id && (
                <Boton variante="secundario" icono="person_check" cargando={actualizar.isPending} onClick={() => actualizar.mutate({ responsable_id: perfil?.id ?? null })}>
                  Asignarme
                </Boton>
              )}
              {usuarios.data && (
                <div className="w-56">
                  <Selector
                    etiqueta="Asignar a"
                    vacio="Sin asignar"
                    opciones={usuarios.data.map((u) => ({ valor: u.id, texto: u.name }))}
                    value={e.responsable?.id ?? ''}
                    onChange={(ev) => actualizar.mutate({ responsable_id: ev.target.value ? Number(ev.target.value) : null })}
                  />
                </div>
              )}
              <div className="w-36">
                <Selector etiqueta="Severidad" opciones={SEVERIDADES} value={e.severidad} onChange={(ev) => actualizar.mutate({ severidad: ev.target.value })} />
              </div>
              <Boton icono="task_alt" onClick={() => setResolviendo(true)}>
                Resolver
              </Boton>
            </div>
          )}

          {e.reclamos.length > 0 && (
            <Aviso tono="info">
              Reclamo{e.reclamos.length > 1 ? 's' : ''} ligado{e.reclamos.length > 1 ? 's' : ''}: {e.reclamos.map((r) => `N° ${r.numero} (${r.estado.toLowerCase()})`).join(', ')}.
            </Aviso>
          )}

          <Panel titulo="Historial de la pieza">
            {e.timeline.length === 0 ? (
              <Vacio icono="timeline" texto="Sin eventos ni lecturas." />
            ) : (
              <ol className="space-y-2 text-sm">
                {e.timeline.map((t, i) => (
                  <li key={i} className="flex gap-3">
                    <span className="w-24 shrink-0 text-xs text-tenue">{cuando(t.cuando)}</span>
                    <span>
                      {t.tipo === 'EVENTO' ? <Insignia tono="azul">{t.estado}</Insignia> : <Insignia>Lectura</Insignia>} {t.detalle}
                      {t.usuario && <span className="text-xs text-tenue"> · {t.usuario}</span>}
                    </span>
                  </li>
                ))}
              </ol>
            )}
          </Panel>

          <Panel titulo="Notas">
            <div className="space-y-3">
              {e.notas.map((n) => (
                <div key={n.id} className="rounded-marca bg-fondo p-2 text-sm">
                  <p>{n.texto}</p>
                  <p className="text-xs text-tenue">
                    {n.autor ?? 'Sistema'} · {cuando(n.creada_en)}
                  </p>
                </div>
              ))}
              <div className="flex items-end gap-2">
                <div className="flex-1">
                  <Campo etiqueta="Nueva nota" value={nota} onChange={(ev) => setNota(ev.target.value)} error={anotar.errores.texto} />
                </div>
                <Boton variante="secundario" icono="add_comment" cargando={anotar.isPending} disabled={!nota.trim()} onClick={() => anotar.mutate(undefined)}>
                  Anotar
                </Boton>
              </div>
            </div>
          </Panel>
          {resolviendo && <Resolver detalle={e} onCerrar={() => setResolviendo(false)} />}
        </div>
      )}
    </Modal>
  );
}

function Resolver({ detalle, onCerrar }: { detalle: Detalle; onCerrar: () => void }) {
  const [resolucion, setResolucion] = useState('ENCONTRADA');
  const [comentario, setComentario] = useState('');
  const [monto, setMonto] = useState('');
  const exigeComentario = resolucion === 'PERDIDA' || resolucion === 'FALSA_ALARMA';
  const g = useGuardar(
    async () =>
      datos(
        api.POST('/excepciones/{excepcion}/resolver', {
          params: { path: { excepcion: detalle.id } as never },
          body: { resolucion, comentario: comentario || null, monto_reclamado: resolucion === 'RECLAMO' && monto ? Number(monto) : null } as never,
        }),
      ),
    { invalidar: [['excepciones']], exito: resolucion === 'RECLAMO' ? 'Excepción cerrada: se abrió un reclamo.' : 'Excepción resuelta.', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo="Resolver excepción"
      onCerrar={onCerrar}
      pie={
        <Boton icono="task_alt" cargando={g.isPending} disabled={exigeComentario && !comentario.trim()} onClick={() => g.mutate(undefined)}>
          Cerrar excepción
        </Boton>
      }
    >
      <div className="space-y-4">
        {g.errores.resolucion && <Aviso>{g.errores.resolucion}</Aviso>}
        <fieldset className="space-y-2">
          <legend className="text-sm font-medium">Resolución</legend>
          {detalle.resoluciones.map((r) => (
            <label key={r.codigo} className="flex items-start gap-2 text-sm">
              <input type="radio" name="resolucion" value={r.codigo} checked={resolucion === r.codigo} onChange={() => setResolucion(r.codigo)} className="mt-1" />
              <span>
                <b>{RESOLUCIONES[r.codigo] ?? r.codigo}</b> <span className="text-tenue">{r.descripcion}</span>
              </span>
            </label>
          ))}
        </fieldset>
        {resolucion === 'RECLAMO' && <Campo etiqueta="Monto reclamado (Bs)" type="number" min={0} step="0.01" value={monto} onChange={(e) => setMonto(e.target.value)} error={g.errores.monto_reclamado} />}
        <AreaTexto etiqueta={exigeComentario ? 'Comentario *' : 'Comentario'} value={comentario} onChange={(e) => setComentario(e.target.value)} error={g.errores.comentario} rows={3} />
      </div>
    </Modal>
  );
}
