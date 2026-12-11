import { useState } from 'react';
import { Link } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { existe } from '@/rutas';
import { Opcion } from '@/pantallas/enviar/comun';
import { Encabezado } from '@/ui/Shell';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { AreaTexto } from '@comun/ui/campos';
import { diaCorto, hoy } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type DatosRecojos = paths['/cli/recojos']['get']['responses']['200']['content']['application/json']['data'];
export type Recojo = DatosRecojos['proximos'][number];
type Horario = { codigo?: string; desde: string; hasta: string };
type Pestana = 'proximos' | 'programados' | 'historial';

const DIAS = ['', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
const FRANJA: Record<string, string> = { MANANA: 'Mañana', TARDE: 'Tarde' };

const TONO: Record<string, 'verde' | 'gris' | 'rojo' | 'marca' | 'amarillo'> = {
  EN_CURSO: 'marca',
  RECOGIDA: 'verde',
  FALLIDA: 'rojo',
  CANCELADA: 'gris',
};

/** `2026-12-10 09:00` + `2026-12-10 12:00` → `10 dic · 09:00–12:00`. */
const ventana = (r: { desde: string; hasta: string }) => `${diaCorto(r.desde)} · ${r.desde.slice(11, 16)}–${r.hasta.slice(11, 16)}`;

/**
 * CLI-10 · Mis recojos: los que se crearon al confirmar las pre-guías. Cambiar horario o cancelar
 * mientras nadie lo recogió, pedir un horario especial fuera de las ventanas y reprogramar uno fallido.
 */
export function Recojos() {
  const [pestana, setPestana] = useState<Pestana>('proximos');
  const [horario, setHorario] = useState<{ recojo: Recojo; modo: 'cambiar' | 'reprogramar' } | null>(null);
  const [especial, setEspecial] = useState<Recojo | null>(null);
  const [cancelando, setCancelando] = useState<Recojo | null>(null);
  const q = useQuery({ queryKey: ['recojos'], queryFn: async () => (await datos(api.GET('/cli/recojos'))).data });

  const cancelar = useGuardar(async (r: Recojo) => datos(api.POST('/cli/recojos/{recojo}/cancelar', { params: { path: { recojo: Number(r.id) } } })), {
    invalidar: [['recojos'], ['envios']],
    exito: 'Cancelaste el recojo. Sus envíos quedaron como borrador.',
    alTerminar: () => setCancelando(null),
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const d = q.data;
  const acciones = { onHorario: (r: Recojo, modo: 'cambiar' | 'reprogramar') => setHorario({ recojo: r, modo }), onEspecial: setEspecial, onCancelar: setCancelando };

  return (
    <div className="space-y-5">
      <Encabezado titulo="Mis recojos" subtitulo="Se crean solos cuando confirmas un envío con recojo" />
      <Pestanas<Pestana>
        actual={pestana}
        onCambiar={setPestana}
        pestanas={[
          { valor: 'proximos', texto: `Próximos (${d.proximos.length})` },
          { valor: 'programados', texto: 'Programados' },
          { valor: 'historial', texto: 'Historial' },
        ]}
      />

      {pestana === 'proximos' && <Lista recojos={d.proximos} vacio="No tienes recojos pendientes." {...acciones} />}

      {pestana === 'programados' && (
        <div className="space-y-5">
          <Panel titulo="Tus recojos fijos" subtitulo="Los días y horarios que te asignó la empresa">
            {d.programados.ventanas.length ? (
              <ul className="divide-y divide-borde">
                {d.programados.ventanas.map((v) => (
                  <li key={v.id} className="flex items-center gap-3 py-3">
                    <Icono nombre="event_repeat" className="text-marca-texto" />
                    <span className="text-sm">
                      <b className="block">
                        {(v.dias_semana as unknown as number[]).map((n) => DIAS[n]).join(', ')} · {v.hora_desde}–{v.hora_hasta}
                      </b>
                      <small className="text-tenue">{v.direccion ? `${v.direccion.alias || v.direccion.texto}` : 'Cualquiera de tus direcciones'}</small>
                    </span>
                  </li>
                ))}
              </ul>
            ) : (
              <Vacio icono="event_repeat" texto="No tienes recojos fijos. Si envías seguido, pídele a la empresa un horario fijo." />
            )}
          </Panel>
          <Lista recojos={d.programados.proximos} vacio="No hay recojos programados próximos." {...acciones} />
        </div>
      )}

      {pestana === 'historial' && <Lista recojos={d.historial} vacio="Todavía no tienes recojos anteriores." {...acciones} />}

      {horario && <ElegirHorario recojo={horario.recojo} modo={horario.modo} onCerrar={() => setHorario(null)} />}
      {especial && <HorarioEspecial recojo={especial} onCerrar={() => setEspecial(null)} />}
      {cancelando && (
        <Modal
          abierto
          titulo="Cancelar el recojo"
          onCerrar={() => setCancelando(null)}
          pie={
            <>
              <Boton variante="fantasma" onClick={() => setCancelando(null)}>
                Volver
              </Boton>
              <Boton variante="peligro" cargando={cancelar.isPending} onClick={() => cancelar.mutate(cancelando)}>
                Cancelar recojo
              </Boton>
            </>
          }
        >
          <p className="text-sm">
            No pasaremos el {ventana(cancelando)}. {cancelando.guias.length === 1 ? 'Su envío vuelve' : `Sus ${cancelando.guias.length} envíos vuelven`} a borrador: podrás llevarlos a una sucursal o
            pedir otro recojo.
          </p>
          {cancelar.errores.recojo && <Aviso>{cancelar.errores.recojo}</Aviso>}
        </Modal>
      )}
    </div>
  );
}

type Acciones = { onHorario: (r: Recojo, modo: 'cambiar' | 'reprogramar') => void; onEspecial: (r: Recojo) => void; onCancelar: (r: Recojo) => void };

function Lista({ recojos, vacio, ...acciones }: { recojos: Recojo[]; vacio: string } & Acciones) {
  if (!recojos.length) return <Vacio icono="local_shipping" texto={vacio} />;
  return (
    <div className="grid gap-4 md:grid-cols-2">
      {recojos.map((r) => (
        <Tarjeta key={r.id} r={r} {...acciones} />
      ))}
    </div>
  );
}

function Tarjeta({ r, onHorario, onEspecial, onCancelar }: { r: Recojo } & Acciones) {
  const he = r.horario_especial;
  return (
    <article className="space-y-3 rounded-marca border border-borde bg-superficie p-4" aria-label={`Recojo del ${ventana(r)}`}>
      <div className="flex items-start justify-between gap-3">
        <div>
          <b className="block">{ventana(r)}</b>
          <small className="text-sm text-tenue">{r.direccion ? `${r.direccion.alias ? `${r.direccion.alias} · ` : ''}${r.direccion.texto}` : 'Sin dirección'}</small>
        </div>
        <span className="flex shrink-0 flex-col items-end gap-1">
          <Insignia tono={TONO[r.estado.codigo] ?? 'amarillo'}>{r.estado.nombre}</Insignia>
          {r.programado && <Insignia tono="marca">Programado</Insignia>}
        </span>
      </div>

      <p className="text-sm">
        {r.piezas} {r.piezas === 1 ? 'pieza' : 'piezas'}
        {r.guias.length > 0 && ' · '}
        {r.guias.map((g, i) => (
          <span key={g.id}>
            {i > 0 && ', '}
            {existe('/envios') ? (
              <Link to={`/envios/${g.id}`} className="font-medium text-marca-texto hover:underline">
                {g.numero}
              </Link>
            ) : (
              g.numero
            )}
          </span>
        ))}
      </p>
      {r.mensajero && (
        <p className="flex items-center gap-2 text-sm">
          <Icono nombre="two_wheeler" className="text-marca-texto" /> {r.mensajero}
        </p>
      )}
      {r.motivo_fallo && <Aviso tono="alerta">No se pudo recoger: {r.motivo_fallo}</Aviso>}
      {he && (
        <Aviso tono={he.estado === 'RECHAZADO' ? 'peligro' : he.estado === 'APROBADO' ? 'exito' : 'info'}>
          Horario especial {ventana(he)}: {he.estado === 'PENDIENTE' ? 'esperando aprobación.' : he.estado === 'APROBADO' ? 'aprobado.' : `rechazado${he.respuesta ? ` (${he.respuesta})` : ''}.`}
        </Aviso>
      )}

      {(r.acciones.cambiar_horario || r.acciones.cancelar || r.acciones.reprogramar) && (
        <div className="flex flex-wrap gap-2 border-t border-borde pt-3">
          {r.acciones.cambiar_horario && r.direccion && (
            <Boton variante="secundario" icono="schedule" onClick={() => onHorario(r, 'cambiar')}>
              Cambiar horario
            </Boton>
          )}
          {r.acciones.cambiar_horario && he?.estado !== 'PENDIENTE' && (
            <Boton variante="fantasma" icono="more_time" onClick={() => onEspecial(r)}>
              Horario especial
            </Boton>
          )}
          {r.acciones.reprogramar && r.direccion && (
            <Boton icono="event_repeat" onClick={() => onHorario(r, 'reprogramar')}>
              Reprogramar
            </Boton>
          )}
          {r.acciones.cancelar && (
            <Boton variante="fantasma" icono="cancel" onClick={() => onCancelar(r)}>
              Cancelar
            </Boton>
          )}
        </div>
      )}
    </article>
  );
}

/** Cambiar el horario o reprogramar un recojo fallido: los mismos horarios que el paso 1 del asistente. */
function ElegirHorario({ recojo, modo, onCerrar }: { recojo: Recojo; modo: 'cambiar' | 'reprogramar'; onCerrar: () => void }) {
  const [fecha, setFecha] = useState('');
  const [elegido, setElegido] = useState<Horario | null>(null);
  const direccion = Number(recojo.direccion!.id);
  const opciones = useQuery({
    queryKey: ['recojo-opciones', direccion, fecha],
    queryFn: async () => (await datos(api.GET('/cli/recojo/opciones', { params: { query: { direccion_id: direccion, ...(fecha ? { fecha } : {}) } } }))).data,
  });
  const dia = fecha || (opciones.data?.fecha as string | undefined) || '';
  const horarios = (opciones.data?.horarios ?? []) as Horario[];

  const guardar = useGuardar(
    async (h: Horario) => {
      const body = { fecha: dia, desde: h.desde, hasta: h.hasta };
      const path = { recojo: Number(recojo.id) };
      return modo === 'cambiar' ? datos(api.PATCH('/cli/recojos/{recojo}', { params: { path }, body })) : datos(api.POST('/cli/recojos/{recojo}/reprogramar', { params: { path }, body }));
    },
    { invalidar: [['recojos'], ['envios']], exito: modo === 'cambiar' ? 'Cambiaste el horario del recojo' : 'Reprogramaste el recojo', alTerminar: onCerrar },
  );
  const error = guardar.errores.desde ?? guardar.errores.fecha ?? guardar.errores.recojo;

  return (
    <Modal
      abierto
      titulo={modo === 'cambiar' ? 'Cambiar horario' : 'Reprogramar recojo'}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Volver
          </Boton>
          <Boton disabled={!elegido} cargando={guardar.isPending} onClick={() => elegido && guardar.mutate(elegido)}>
            {modo === 'cambiar' ? 'Guardar horario' : 'Reprogramar'}
          </Boton>
        </>
      }
    >
      <div className="space-y-4">
        <p className="text-sm text-tenue">
          {recojo.direccion!.alias || recojo.direccion!.texto} · ahora {ventana(recojo)}
        </p>
        <div className="max-w-xs">
          <Campo
            etiqueta="Día"
            name="fecha"
            type="date"
            min={opciones.data?.primera_fecha as string | undefined}
            value={dia}
            onChange={(e) => {
              setFecha(e.target.value);
              setElegido(null);
            }}
          />
        </div>
        {opciones.data?.aviso_corte && <Aviso tono="alerta">{opciones.data.aviso_corte}</Aviso>}
        {opciones.isPending ? (
          <Cargando texto="Buscando horarios…" />
        ) : horarios.length ? (
          <fieldset className="grid gap-2 sm:grid-cols-2">
            <legend className="mb-1 text-sm font-medium">Horario</legend>
            {horarios.map((h) => (
              <Opcion
                key={h.codigo ?? h.desde}
                nombre="horario"
                elegida={elegido?.desde === h.desde && elegido?.hasta === h.hasta}
                onElegir={() => setElegido(h)}
                icono="schedule"
                titulo={`${FRANJA[h.codigo ?? ''] ?? 'Ventana'} ${h.desde}–${h.hasta}`}
              />
            ))}
          </fieldset>
        ) : (
          <Aviso tono="alerta">No quedan horarios para ese día. Elige otro o pide un horario especial.</Aviso>
        )}
        {error && <Aviso>{error}</Aviso>}
      </div>
    </Modal>
  );
}

/** "Pedir horario especial": fuera de las ventanas; queda esperando la aprobación de la empresa. */
function HorarioEspecial({ recojo, onCerrar }: { recojo: Recojo; onCerrar: () => void }) {
  const [f, setF] = useState({ fecha: recojo.desde.slice(0, 10) < hoy() ? hoy() : recojo.desde.slice(0, 10), desde: '', hasta: '', motivo: '' });
  const guardar = useGuardar(
    async () => datos(api.POST('/cli/recojos/{recojo}/horario-especial', { params: { path: { recojo: Number(recojo.id) } }, body: { ...f, motivo: f.motivo.trim() || null } as never })),
    { invalidar: [['recojos']], exito: 'Pediste el horario especial. Te avisamos cuando la empresa lo apruebe.', alTerminar: onCerrar },
  );
  const e = guardar.errores;
  const cambiar = (k: keyof typeof f) => (ev: { target: { value: string } }) => setF({ ...f, [k]: ev.target.value });

  return (
    <Modal
      abierto
      titulo="Pedir horario especial"
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Volver
          </Boton>
          <Boton disabled={!f.fecha || !f.desde || !f.hasta} cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
            Pedir horario
          </Boton>
        </>
      }
    >
      <div className="space-y-4">
        <p className="text-sm text-tenue">Si ninguno de los horarios te sirve, pide otro. La empresa lo revisa y te avisa.</p>
        <div className="grid gap-3 sm:grid-cols-3">
          <Campo etiqueta="Día" name="fecha" type="date" min={hoy()} value={f.fecha} onChange={cambiar('fecha')} error={e.fecha} />
          <Campo etiqueta="Desde" name="desde" type="time" value={f.desde} onChange={cambiar('desde')} error={e.desde} />
          <Campo etiqueta="Hasta" name="hasta" type="time" value={f.hasta} onChange={cambiar('hasta')} error={e.hasta} />
        </div>
        <AreaTexto etiqueta="Motivo (opcional)" name="motivo" rows={2} value={f.motivo} onChange={cambiar('motivo')} error={e.motivo} />
        {e.recojo && <Aviso>{e.recojo}</Aviso>}
      </div>
    </Modal>
  );
}
