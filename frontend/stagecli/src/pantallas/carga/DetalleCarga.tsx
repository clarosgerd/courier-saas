import { useRef, useState, type KeyboardEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from 'react-router';
import { api, datos, descargar } from '@/api/cliente';
import { useSesion } from '@/auth/sesion';
import { Opcion } from '@/pantallas/enviar/comun';
import { Encabezado } from '@/ui/Shell';
import { PagoQr, type CobroQr } from '@/ui/PagoQr';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Interruptor } from '@comun/ui/campos';
import { bs, diaCorto, entero } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';
import { OrigenYServicio, origenCuerpo, origenValor } from './Origen';
import { claveDetalle, ESTADO_CARGA, traerDetalle, type Columna, type DetalleCarga as Detalle, type Fila, type Resumen } from './tipos';

const ICONO_FILA: Record<Fila['estado'], { icono: string; clase: string; texto: string }> = {
  VALIDA: { icono: 'check_circle', clase: 'text-exito', texto: 'Válida' },
  ADVERTENCIA: { icono: 'warning', clase: 'text-alerta', texto: 'Con advertencia' },
  ERROR: { icono: 'cancel', clase: 'text-peligro', texto: 'Con error' },
};

/** Una carga: revisión fila por fila (BORRADOR), avance (PROCESANDO) y resultado con etiquetas (COMPLETADA). */
export function DetalleCarga() {
  const { carga: id = '' } = useParams();
  const [soloErrores, setSoloErrores] = useState(false);
  const q = useQuery({
    queryKey: claveDetalle(id, soloErrores),
    queryFn: () => traerDetalle(id, soloErrores),
    refetchInterval: (c) => (c.state.data?.estado === 'PROCESANDO' ? 1500 : false),
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const c = q.data;
  const estado = ESTADO_CARGA[c.estado];

  return (
    <div className="space-y-5">
      <Link to="/carga-masiva" className="inline-flex items-center gap-1 text-sm text-tenue hover:text-tinta">
        <Icono nombre="arrow_back" className="text-base" /> Mis cargas
      </Link>
      <Encabezado titulo={c.archivo} subtitulo={`${entero(c.resumen.filas)} filas`} accion={<Insignia tono={estado?.tono ?? 'gris'}>{estado?.texto ?? c.estado}</Insignia>} />
      {c.estado === 'BORRADOR' && <Revision carga={c} soloErrores={soloErrores} onSoloErrores={setSoloErrores} />}
      {c.estado === 'PROCESANDO' && <Progreso carga={c} />}
      {c.estado === 'COMPLETADA' && <Resultado carga={c} />}
      {c.estado === 'CANCELADA' && <Aviso tono="info">Descartaste esta carga: no se creó ninguna guía.</Aviso>}
    </div>
  );
}

function KpisResumen({ r }: { r: Resumen }) {
  return (
    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <Kpi etiqueta="Válidas" valor={entero(r.validas)} icono="check_circle" tono="verde" />
      <Kpi etiqueta="Con advertencia" valor={entero(r.advertencias)} icono="warning" tono="naranja" />
      <Kpi etiqueta="Con error" valor={entero(r.errores)} icono="cancel" tono="rojo" />
      <Kpi etiqueta="Total a pagar" valor={bs(r.total)} icono="payments" />
    </div>
  );
}

/** Paso 2 y 3: la grilla con edición en línea y, al lado, confirmar. */
function Revision({ carga: c, soloErrores, onSoloErrores }: { carga: Detalle; soloErrores: boolean; onSoloErrores: (v: boolean) => void }) {
  const qc = useQueryClient();
  const navigate = useNavigate();
  const clave = claveDetalle(c.id, soloErrores);
  const recargar = () => qc.invalidateQueries({ queryKey: ['carga-masiva', String(c.id)] });

  const cambiarCarga = useGuardar(async (cuerpo: Record<string, unknown>) => datos(api.PATCH('/cli/cargas-masivas/{carga}', { params: { path: { carga: c.id } }, body: cuerpo as never })), {
    exito: 'Volvimos a revisar todas las filas',
    alTerminar: recargar,
  });
  const corregir = useGuardar(
    async ({ fila, campo, valor }: { fila: Fila; campo: string; valor: string }) =>
      (await datos(
        api.PATCH('/cli/cargas-masivas/{carga}/filas/{fila}', { params: { path: { carga: c.id, fila: fila.id } }, body: { datos: { [campo]: valor === '' ? null : valor } } as never }),
      )) as unknown as { data: { fila: Fila; resumen: Resumen } },
    {
      alTerminar: (r) => qc.setQueryData<Detalle>(clave, (d) => d && { ...d, resumen: r.data.resumen, filas: d.filas.map((f) => (f.id === r.data.fila.id ? r.data.fila : f)) }),
    },
  );
  const quitar = useGuardar(
    async (fila: Fila) => {
      const r = (await datos(api.DELETE('/cli/cargas-masivas/{carga}/filas/{fila}', { params: { path: { carga: c.id, fila: fila.id } } }))) as unknown as { data: { resumen: Resumen } };
      return { id: fila.id, resumen: r.data.resumen };
    },
    {
      exito: 'Quitamos la fila',
      alTerminar: (r) => qc.setQueryData<Detalle>(clave, (d) => d && { ...d, resumen: r.resumen, filas: d.filas.filter((f) => f.id !== r.id) }),
    },
  );
  const descartar = useGuardar(async () => datos(api.DELETE('/cli/cargas-masivas/{carga}', { params: { path: { carga: c.id } } })), {
    invalidar: [['cargas-masivas']],
    exito: 'Descartamos la carga',
    alTerminar: () => navigate('/carga-masiva'),
  });

  return (
    <div className="space-y-5">
      <KpisResumen r={c.resumen} />
      <Panel titulo="Origen y servicio" subtitulo="Si los cambias, revisamos de nuevo todas las filas">
        <OrigenYServicio
          origen={origenValor(c.origen)}
          servicio={c.servicio_id ? String(c.servicio_id) : ''}
          onOrigen={(v) => cambiarCarga.mutate(origenCuerpo(v))}
          onServicio={(v) => cambiarCarga.mutate({ servicio_id: v ? Number(v) : null })}
          errores={cambiarCarga.errores}
          deshabilitado={cambiarCarga.isPending}
        />
      </Panel>

      <div className="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_340px]">
        <Panel titulo="Filas" subtitulo="Toca una celda para corregirla" accion={<Interruptor etiqueta="Solo errores" checked={soloErrores} onChange={onSoloErrores} />}>
          <Grilla columnas={c.columnas} filas={c.filas} soloErrores={soloErrores} onCorregir={(fila, campo, valor) => corregir.mutate({ fila, campo, valor })} onQuitar={(f) => quitar.mutate(f)} />
        </Panel>
        <aside className="min-w-0 space-y-5">
          <Confirmar carga={c} />
          <Boton variante="fantasma" icono="delete" cargando={descartar.isPending} onClick={() => descartar.mutate(undefined)} className="w-full">
            Descartar la carga
          </Boton>
        </aside>
      </div>
    </div>
  );
}

/** La tabla de filas: estado con sus mensajes, celdas editables (Enter guarda, Esc cancela) y "Quitar". */
function Grilla({
  columnas,
  filas,
  soloErrores,
  onCorregir,
  onQuitar,
}: {
  columnas: Columna[];
  filas: Fila[];
  soloErrores: boolean;
  onCorregir: (f: Fila, campo: string, valor: string) => void;
  onQuitar: (f: Fila) => void;
}) {
  const [editando, setEditando] = useState<{ fila: number; campo: string; valor: string } | null>(null);
  // Enter/Esc cierran la celda; el blur que llega después no debe guardar otra vez.
  const cerrada = useRef(false);
  if (filas.length === 0) return <p className="py-6 text-center text-sm text-tenue">{soloErrores ? 'No quedan filas con error.' : 'La carga no tiene filas.'}</p>;

  const terminar = (f: Fila, guardar: boolean) => {
    if (cerrada.current) return;
    cerrada.current = true;
    if (guardar && editando && editando.valor !== (f.datos[editando.campo] ?? '')) onCorregir(f, editando.campo, editando.valor.trim());
    setEditando(null);
  };
  const tecla = (f: Fila) => (e: KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'Enter') terminar(f, true);
    if (e.key === 'Escape') terminar(f, false);
  };

  return (
    <div className="relative -mx-5 overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead>
          <tr className="border-b border-borde text-xs font-semibold tracking-wide text-tenue uppercase">
            <th className="sticky left-0 z-10 bg-superficie px-3 py-2">Fila</th>
            <th className="min-w-56 px-3 py-2">Estado</th>
            {columnas.map((col) => (
              <th key={col.clave} className="px-3 py-2 whitespace-nowrap">
                {col.titulo}
                {col.obligatoria && <span className="text-peligro"> *</span>}
              </th>
            ))}
            <th className="px-3 py-2 text-right">Total</th>
            <th className="px-3 py-2">
              <span className="sr-only">Acciones</span>
            </th>
          </tr>
        </thead>
        <tbody className="divide-y divide-borde">
          {filas.map((f) => {
            const e = ICONO_FILA[f.estado];
            const porCampo = (campo: string) => f.mensajes.find((m) => m.campo === campo && m.tipo === 'ERROR') ?? f.mensajes.find((m) => m.campo === campo);
            return (
              <tr key={f.id} className="align-top">
                <td className="sticky left-0 z-10 bg-superficie px-3 py-2 font-mono text-xs text-tenue">{f.fila}</td>
                <td className="px-3 py-2">
                  <span className={`flex items-center gap-1 font-medium ${e.clase}`}>
                    <Icono nombre={e.icono} className="text-base" /> {e.texto}
                  </span>
                  {f.mensajes.map((m, i) => (
                    <small key={i} className={`block ${m.tipo === 'ERROR' ? 'text-peligro' : 'text-tenue'}`}>
                      {m.mensaje}
                    </small>
                  ))}
                </td>
                {columnas.map((col) => {
                  const m = porCampo(col.clave);
                  const valor = f.datos[col.clave] ?? '';
                  const activa = editando?.fila === f.id && editando.campo === col.clave;
                  return (
                    <td key={col.clave} className={`px-1 py-1 ${m?.tipo === 'ERROR' ? 'bg-peligro/5' : m ? 'bg-alerta/10' : ''}`} title={m?.mensaje}>
                      {activa ? (
                        <input
                          autoFocus
                          aria-label={`${col.titulo} de la fila ${f.fila}`}
                          className="w-36 rounded border border-marca bg-superficie px-2 py-1 outline-none"
                          value={editando.valor}
                          onChange={(ev) => setEditando({ ...editando, valor: ev.target.value })}
                          onKeyDown={tecla(f)}
                          onBlur={() => terminar(f, true)}
                        />
                      ) : (
                        <button
                          type="button"
                          aria-label={`Corregir ${col.titulo} de la fila ${f.fila}`}
                          className={`block min-h-7 w-full max-w-56 truncate rounded px-2 py-1 text-left hover:bg-fondo ${m?.tipo === 'ERROR' ? 'ring-1 ring-peligro/50' : ''}`}
                          onClick={() => {
                            cerrada.current = false;
                            setEditando({ fila: f.id, campo: col.clave, valor });
                          }}
                        >
                          {valor || <span className="text-tenue">—</span>}
                        </button>
                      )}
                    </td>
                  );
                })}
                <td className="px-3 py-2 text-right whitespace-nowrap">{f.total != null ? bs(f.total) : '—'}</td>
                <td className="px-3 py-1">
                  <button type="button" className="rounded p-1 text-tenue hover:text-peligro" aria-label={`Quitar la fila ${f.fila}`} onClick={() => onQuitar(f)}>
                    <Icono nombre="delete" />
                  </button>
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

type Horario = { codigo?: string; desde?: string; hasta?: string };
const FRANJA: Record<string, string> = { MANANA: 'Mañana', TARDE: 'Tarde' };

/** Paso 3: resumen, horario de recojo (si se recoge), cómo se paga y "Crear N guías". */
function Confirmar({ carga: c }: { carga: Detalle }) {
  const { perfil } = useSesion();
  const recojo = c.origen.direccion_recojo_id;
  const [pago, setPago] = useState('');
  const [fecha, setFecha] = useState('');
  const [horario, setHorario] = useState<{ clave: string; desde?: string; hasta?: string; programado?: boolean } | null>(null);
  const [nota, setNota] = useState('');
  const [declaro, setDeclaro] = useState(false);
  const [imprimeMensajero, setImprimeMensajero] = useState(false);

  const opciones = useQuery({
    queryKey: ['recojo-opciones', String(recojo), fecha],
    queryFn: async () => (await datos(api.GET('/cli/recojo/opciones', { params: { query: { direccion_id: Number(recojo), ...(fecha ? { fecha } : {}) } } }))).data,
    enabled: !!recojo,
  });
  const dia = fecha || (opciones.data?.fecha as string | undefined) || '';
  const horarios = (opciones.data?.horarios ?? []) as Horario[];
  const programado = opciones.data?.recojo_programado;

  const confirmar = useGuardar(
    async () =>
      datos(
        api.POST('/cli/cargas-masivas/{carga}/confirmar', {
          params: { path: { carga: c.id } },
          body: {
            pago,
            ...(recojo && horario
              ? { recojo: horario.programado ? { fecha: dia, programado: true, nota: nota || null } : { fecha: dia, desde: horario.desde, hasta: horario.hasta, nota: nota || null } }
              : {}),
            ...(c.resumen.aseguradas > 0 ? { declaracion_seguro: declaro } : {}),
            ...(recojo ? { imprime_mensajero: imprimeMensajero } : {}),
          } as never,
        }),
      ),
    {
      invalidar: [['cargas-masivas'], ['carga-masiva', String(c.id)]],
      exito: 'Estamos creando las guías',
    },
  );
  const e = confirmar.errores;
  const n = c.resumen.a_crear;

  return (
    <Panel titulo="Crear las guías">
      <div className="space-y-4">
        <p className="rounded-marca bg-fondo p-3 text-center">
          <b className="block text-lg">
            {entero(n)} {n === 1 ? 'guía válida' : 'guías válidas'} · {bs(c.resumen.total)}
          </b>
          {c.resumen.errores > 0 && (
            <small className="text-peligro">
              {c.resumen.errores === 1 ? 'La fila con error no se crea: corrígela o quítala.' : `Las ${entero(c.resumen.errores)} filas con error no se crean: corrígelas o quítalas.`}
            </small>
          )}
        </p>

        {recojo && (
          <section className="space-y-2">
            <Campo
              etiqueta="Día del recojo"
              name="carga_recojo_fecha"
              type="date"
              min={opciones.data?.primera_fecha}
              value={dia}
              onChange={(ev) => {
                setFecha(ev.target.value);
                setHorario(null);
              }}
              error={e['recojo.fecha']}
            />
            {opciones.isPending ? (
              <Cargando texto="Buscando horarios…" />
            ) : (
              <fieldset className="space-y-2">
                <legend className="mb-1 text-sm font-medium">Horario{dia && ` (${diaCorto(dia)})`}</legend>
                {programado && (
                  <Opcion
                    nombre="carga_horario"
                    elegida={!!horario?.programado}
                    onElegir={() => setHorario({ clave: 'PROGRAMADO', programado: true })}
                    icono="event_repeat"
                    titulo={`Mi recojo programado (${programado.desde}–${programado.hasta})`}
                  />
                )}
                {horarios.map((h) => (
                  <Opcion
                    key={h.codigo ?? h.desde}
                    nombre="carga_horario"
                    elegida={horario?.clave === (h.codigo ?? h.desde)}
                    onElegir={() => setHorario({ clave: h.codigo ?? h.desde ?? '', desde: h.desde, hasta: h.hasta })}
                    icono="schedule"
                    titulo={`${FRANJA[h.codigo ?? ''] ?? 'Ventana'} ${h.desde}–${h.hasta}`}
                  />
                ))}
                {horarios.length === 0 && !programado && <Aviso tono="alerta">No quedan horarios para ese día. Elige otro.</Aviso>}
                {e.recojo && <p className="text-xs text-peligro">{e.recojo}</p>}
              </fieldset>
            )}
            <AreaTexto etiqueta="Indicaciones para el mensajero (opcional)" name="carga_recojo_nota" rows={2} value={nota} onChange={(ev) => setNota(ev.target.value)} />
            <Interruptor etiqueta="No tengo impresora" ayuda="El mensajero lleva las etiquetas impresas" checked={imprimeMensajero} onChange={setImprimeMensajero} />
          </section>
        )}

        <fieldset className="space-y-2" role="radiogroup" aria-label="Cómo se paga la carga">
          <legend className="mb-1 text-sm font-medium">¿Cómo pagas?</legend>
          <Opcion nombre="carga_pago" elegida={pago === 'QR'} onElegir={() => setPago('QR')} icono="qr_code_2" titulo="Con un QR por toda la carga" detalle="Cuando terminen de crearse las guías" />
          <Opcion
            nombre="carga_pago"
            elegida={pago === 'MENSAJERO'}
            onElegir={() => setPago('MENSAJERO')}
            icono="payments"
            titulo={recojo ? 'Al mensajero' : 'En la sucursal'}
            detalle={recojo ? 'Cuando pase a recoger' : 'Cuando los dejes'}
          />
          <Opcion
            nombre="carga_pago"
            elegida={pago === 'POR_COBRAR'}
            onElegir={() => setPago('POR_COBRAR')}
            icono="person_pin"
            titulo="Que pague cada destinatario"
            detalle="Por cobrar, al entregar"
          />
          {perfil?.usuario.puede_credito && (
            <Opcion nombre="carga_pago" elegida={pago === 'CREDITO'} onElegir={() => setPago('CREDITO')} icono="account_balance" titulo="A la cuenta de la empresa" detalle="Crédito" />
          )}
          {e.pago && <p className="text-xs text-peligro">{e.pago}</p>}
        </fieldset>

        {c.resumen.aseguradas > 0 && (
          <label className="flex items-start gap-2 text-sm">
            <input type="checkbox" className="mt-1" checked={declaro} onChange={(ev) => setDeclaro(ev.target.checked)} />
            <span>
              Declaro que el contenido es veraz ({entero(c.resumen.aseguradas)} {c.resumen.aseguradas === 1 ? 'envío asegurado' : 'envíos asegurados'}).
              {e.declaracion_seguro && <small className="block text-peligro">{e.declaracion_seguro}</small>}
            </span>
          </label>
        )}
        {e.carga && <Aviso>{e.carga}</Aviso>}

        <Boton icono="rocket_launch" className="w-full" cargando={confirmar.isPending} disabled={n === 0 || !pago || (!!recojo && !horario)} onClick={() => confirmar.mutate(undefined)}>
          Crear {entero(n)} {n === 1 ? 'guía' : 'guías'}
        </Boton>
      </div>
    </Panel>
  );
}

function Progreso({ carga: c }: { carga: Detalle }) {
  const hechas = c.progreso.creadas + c.progreso.fallidas;
  const pct = c.progreso.total ? Math.round((hechas / c.progreso.total) * 100) : 0;
  return (
    <Panel>
      <div className="space-y-3 py-6 text-center">
        <Icono nombre="hourglass_top" className="text-4xl text-marca-texto" />
        <b className="block text-lg">Creando las guías…</b>
        <div className="mx-auto h-3 max-w-md overflow-hidden rounded-full bg-fondo" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label="Avance">
          <div className="h-full rounded-full bg-marca transition-all" style={{ width: `${pct}%` }} />
        </div>
        <p className="text-sm text-tenue">
          {entero(c.progreso.creadas)} de {entero(c.progreso.total)} creadas
          {c.progreso.fallidas > 0 && ` · ${entero(c.progreso.fallidas)} con problemas`}. Puedes salir de esta pantalla: seguimos trabajando.
        </p>
      </div>
    </Panel>
  );
}

/** La carga terminó: etiquetas en un solo PDF, el QR de toda la carga (si se paga así) y cada fila con su guía. */
function Resultado({ carga: c }: { carga: Detalle }) {
  const qc = useQueryClient();
  const avisar = useAviso();
  const [cobro, setCobro] = useState<CobroQr | null>(null);
  const emitir = async () => (await datos(api.POST('/cli/cargas-masivas/{carga}/qr', { params: { path: { carga: c.id } } }))).data as unknown as CobroQr;
  const pagar = useGuardar(emitir, { alTerminar: setCobro });
  const conProblema = c.filas.filter((f) => f.error_creacion);

  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
        <Kpi etiqueta="Guías creadas" valor={entero(c.progreso.creadas)} icono="check_circle" tono="verde" />
        <Kpi etiqueta="Con problemas" valor={entero(c.progreso.fallidas)} icono="error" tono="rojo" />
        <Kpi etiqueta="Total" valor={bs(c.resumen.total)} icono="payments" />
      </div>
      <Panel titulo="Listo" subtitulo="Imprime las etiquetas y pégalas en cada paquete">
        <div className="flex flex-wrap gap-2">
          {c.tiene_etiquetas && (
            <Boton icono="print" onClick={() => descargar(`/cli/cargas-masivas/${c.id}/etiquetas`, `etiquetas-carga-${c.id}.pdf`).catch((e: Error) => avisar(e.message, 'peligro'))}>
              Descargar etiquetas
            </Boton>
          )}
          {c.resumen.qr_pendiente > 0 && (
            <Boton icono="qr_code_2" cargando={pagar.isPending} onClick={() => pagar.mutate(undefined)}>
              Pagar {bs(c.resumen.qr_pendiente)} con QR
            </Boton>
          )}
          <Link to="/envios" className="inline-flex items-center gap-2 rounded-marca border border-borde px-4 py-2 text-sm font-semibold hover:bg-fondo">
            <Icono nombre="inventory_2" className="text-lg" /> Ver mis envíos
          </Link>
        </div>
        {pagar.errores.carga && <Aviso>{pagar.errores.carga}</Aviso>}
      </Panel>

      {conProblema.length > 0 && (
        <Aviso tono="alerta">{conProblema.length === 1 ? 'Una fila no se pudo crear' : `${conProblema.length} filas no se pudieron crear`}: revisa el motivo abajo y envíalas por separado.</Aviso>
      )}
      <Panel titulo="Guías de la carga">
        <ul className="divide-y divide-borde text-sm" aria-label="Guías de la carga">
          {c.filas.map((f) => (
            <li key={f.id} className="flex items-center gap-3 py-2">
              <span className="w-10 font-mono text-xs text-tenue">{f.fila}</span>
              <span className="min-w-0 flex-1">
                <b className="block truncate">{f.datos.destinatario || '—'}</b>
                <small className="text-tenue">{[f.datos.ciudad, f.datos.celular].filter(Boolean).join(' · ')}</small>
                {f.error_creacion && <small className="block text-peligro">{f.error_creacion}</small>}
              </span>
              {f.guia ? (
                <Link to={`/envios/${f.guia.id}`} className="font-mono font-semibold text-marca-texto hover:underline">
                  {f.guia.numero}
                </Link>
              ) : (
                <Insignia tono={f.error_creacion ? 'rojo' : 'gris'}>{f.error_creacion ? 'No creada' : 'Sin guía'}</Insignia>
              )}
            </li>
          ))}
        </ul>
      </Panel>

      <Modal abierto={!!cobro} titulo="Pagar la carga con QR" onCerrar={() => setCobro(null)}>
        {cobro && (
          <PagoQr
            clave={['qr-carga', c.id, cobro.codigo]}
            inicial={cobro}
            consultar={async () => (await datos(api.GET('/cli/cargas-masivas/{carga}/qr', { params: { path: { carga: c.id } } }))).data as unknown as CobroQr}
            regenerar={emitir}
            onPagado={() => {
              qc.invalidateQueries({ queryKey: ['carga-masiva', String(c.id)] });
              qc.invalidateQueries({ queryKey: ['pagos'] });
            }}
          />
        )}
      </Modal>
    </div>
  );
}
