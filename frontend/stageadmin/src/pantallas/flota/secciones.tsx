import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, descargar, enviarFormulario } from '@/api/cliente';
import { useMensajeros } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Selector } from '@comun/ui/campos';
import { bs, diaCorto, entero, hoy } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { textoProximo, type Vehiculo } from './Flota';

type ConDetalle = Vehiculo & {
  asignaciones?: { mensajero: { id: number; nombre: string }; desde: string; hasta: string | null; asignado_por: string | null }[];
  documentos?: Documento[];
  inspecciones?: Inspeccion[];
};
type Mantenimiento = { id: number; tipo: 'PREVENTIVO' | 'CORRECTIVO'; descripcion: string; fecha: string; km: number | null; costo: number | null; taller: string | null; proximo_km: number | null; proxima_fecha: string | null; registrado_por: string | null };
type Documento = { id: number; tipo: string; numero: string | null; emitido_en: string | null; vence_en: string; dias_para_vencer: number; estado: 'VENCIDO' | 'POR_VENCER' | 'VIGENTE'; observaciones: string | null; con_archivo: boolean };
type Inspeccion = { id: number; realizada_en: string | null; mensajero: string | null; apto: boolean; checklist: { codigo: string; texto: string; ok: boolean | null }[]; fallas: string[]; observaciones: string | null; con_foto: boolean };

const TIPOS_DOC: Record<string, string> = { SOAT: 'SOAT', INSPECCION_TECNICA: 'Inspección técnica', SEGURO: 'Seguro', RUAT: 'RUAT', PERMISO_CIRCULACION: 'Permiso de circulación', OTRO: 'Otro' };
const invalidar = [['vehiculos']];

// ---- Asignación ------------------------------------------------------------------------------

export function Asignacion({ v }: { v: ConDetalle }) {
  const { puede } = useSesion();
  const mensajeros = useMensajeros(puede('usuario.gestionar'));
  const [f, setF] = useState({ user_id: '', desde: hoy(), hasta: '', cerrar_anterior: false });
  const asignar = useGuardar(
    () => datos(api.POST('/admin/vehiculos/{vehiculo}/asignaciones', { params: { path: { vehiculo: v.id } as never }, body: { user_id: Number(f.user_id), desde: f.desde, hasta: f.hasta || null, cerrar_anterior: f.cerrar_anterior } as never })),
    { invalidar, exito: 'Mensajero asignado', alTerminar: () => setF({ ...f, user_id: '', cerrar_anterior: false }) },
  );
  const liberar = useGuardar(() => datos(api.POST('/admin/vehiculos/{vehiculo}/liberar', { params: { path: { vehiculo: v.id } as never }, body: {} as never })), { invalidar, exito: 'Vehículo liberado' });
  const yaTieneOtro = asignar.errores.user_id?.includes('ya tiene asignado');

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between rounded-marca border border-borde px-4 py-3">
        {v.mensajero ? (
          <>
            <div>
              <small className="block text-xs text-tenue">Asignado a</small>
              <b>{v.mensajero.nombre}</b> <small className="text-tenue">desde {diaCorto(v.mensajero.desde)}</small>
            </div>
            <Boton variante="secundario" icono="link_off" cargando={liberar.isPending} onClick={() => confirm(`¿Dejar ${v.placa} sin mensajero desde hoy?`) && liberar.mutate(undefined)}>
              Liberar
            </Boton>
          </>
        ) : (
          <span className="text-tenue">Sin mensajero asignado.</span>
        )}
      </div>
      {liberar.errores.vehiculo && <Aviso>{liberar.errores.vehiculo}</Aviso>}

      <fieldset className="space-y-3">
        <legend className="text-sm font-semibold">{v.mensajero ? 'Cambiar de mensajero' : 'Asignar mensajero'}</legend>
        {!puede('usuario.gestionar') && <Aviso tono="info">Para elegir el mensajero hace falta el permiso de usuarios.</Aviso>}
        {asignar.errores.vehiculo && <Aviso>{asignar.errores.vehiculo}</Aviso>}
        <Selector etiqueta="Mensajero *" value={f.user_id} vacio="Elegí" onChange={(e) => setF({ ...f, user_id: e.target.value })} opciones={(mensajeros.data ?? []).map((m) => ({ valor: m.id, texto: m.nombre }))} error={asignar.errores.user_id} />
        <Grilla>
          <Campo etiqueta="Desde *" type="date" value={f.desde} onChange={(e) => setF({ ...f, desde: e.target.value })} error={asignar.errores.desde} />
          <Campo etiqueta="Hasta" type="date" ayuda="Vacío = sin fecha de fin." value={f.hasta} onChange={(e) => setF({ ...f, hasta: e.target.value })} error={asignar.errores.hasta} />
        </Grilla>
        {(yaTieneOtro || f.cerrar_anterior) && (
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" className="size-4" checked={f.cerrar_anterior} onChange={(e) => setF({ ...f, cerrar_anterior: e.target.checked })} />
            Cerrar la asignación anterior del mensajero
          </label>
        )}
        <div className="flex justify-end">
          <Boton icono="person_pin" disabled={!f.user_id} cargando={asignar.isPending} onClick={() => asignar.mutate(undefined)}>
            Asignar
          </Boton>
        </div>
      </fieldset>

      <section>
        <h3 className="mb-2 text-sm font-semibold">Historial</h3>
        <Tabla
          filas={v.asignaciones ?? []}
          clave={(a) => a.mensajero.id + a.desde}
          vacio="Nunca tuvo mensajero asignado."
          columnas={[
            { titulo: 'Mensajero', celda: (a) => a.mensajero.nombre },
            { titulo: 'Desde', celda: (a) => diaCorto(a.desde) },
            { titulo: 'Hasta', celda: (a) => (a.hasta ? diaCorto(a.hasta) : <Insignia tono="verde">Actual</Insignia>) },
            { titulo: 'Asignó', celda: (a) => <span className="text-tenue">{a.asignado_por ?? '—'}</span> },
          ]}
        />
      </section>
    </div>
  );
}

// ---- Mantenimientos --------------------------------------------------------------------------

export function Mantenimientos({ v }: { v: ConDetalle }) {
  const [editando, setEditando] = useState<Partial<Mantenimiento> | null>(null);
  const q = useQuery({
    queryKey: ['vehiculos', 'mantenimientos', v.id],
    queryFn: async () => (await datos(api.GET('/admin/vehiculos/{vehiculo}/mantenimientos', { params: { path: { vehiculo: v.id } as never } }))) as unknown as { data: Mantenimiento[]; meta: { costo_12_meses: number } },
  });
  const borrar = useGuardar((id: number) => datos(api.DELETE('/admin/vehiculos/{vehiculo}/mantenimientos/{mantenimiento}', { params: { path: { vehiculo: v.id, mantenimiento: id } as never } })), { invalidar, exito: 'Mantenimiento borrado' });

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-4 text-sm">
        <span>
          Próximo: <b>{textoProximo(v.proximo_mantenimiento)}</b>
        </span>
        {q.data && (
          <span className="text-tenue">
            Gasto últimos 12 meses: <b className="text-tinta">{bs(q.data.meta.costo_12_meses)}</b>
          </span>
        )}
        <Boton className="ml-auto" variante="secundario" icono="add" onClick={() => setEditando({ tipo: 'PREVENTIVO', fecha: hoy(), km: v.km_actual })}>
          Registrar
        </Boton>
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <Tabla
          filas={q.data.data}
          clave={(m) => m.id}
          onFila={setEditando}
          vacio="Sin mantenimientos registrados."
          columnas={[
            { titulo: 'Fecha', celda: (m) => diaCorto(m.fecha) },
            {
              titulo: 'Trabajo',
              celda: (m) => (
                <div>
                  <Insignia tono={m.tipo === 'PREVENTIVO' ? 'azul' : 'amarillo'}>{m.tipo === 'PREVENTIVO' ? 'Preventivo' : 'Correctivo'}</Insignia> {m.descripcion}
                  {m.taller && <small className="block text-tenue">{m.taller}</small>}
                </div>
              ),
            },
            { titulo: 'Km', className: 'text-right', celda: (m) => entero(m.km) },
            { titulo: 'Costo', className: 'text-right', celda: (m) => bs(m.costo) },
            {
              titulo: '',
              className: 'text-right',
              celda: (m) => (
                <button
                  aria-label="Borrar mantenimiento"
                  onClick={(e) => {
                    e.stopPropagation();
                    if (confirm('¿Borrar este mantenimiento?')) borrar.mutate(m.id);
                  }}
                  className="rounded-marca p-1 text-tenue hover:text-peligro"
                >
                  <Icono nombre="delete" />
                </button>
              ),
            },
          ]}
        />
      )}
      {editando && <FormMantenimiento vehiculo={v.id} m={editando} onCerrar={() => setEditando(null)} />}
    </div>
  );
}

function FormMantenimiento({ vehiculo, m, onCerrar }: { vehiculo: number; m: Partial<Mantenimiento>; onCerrar: () => void }) {
  const t = (x: number | string | null | undefined) => (x == null ? '' : String(x));
  const [f, setF] = useState({ tipo: m.tipo ?? 'PREVENTIVO', descripcion: t(m.descripcion), fecha: t(m.fecha), km: t(m.km), costo: t(m.costo), taller: t(m.taller), proximo_km: t(m.proximo_km), proxima_fecha: t(m.proxima_fecha) });
  const n = (s: string) => (s === '' ? null : Number(s.replace(',', '.')));
  const g = useGuardar(
    () => {
      const body = { ...f, km: n(f.km), costo: n(f.costo), proximo_km: n(f.proximo_km), taller: f.taller || null, proxima_fecha: f.proxima_fecha || null };
      return m.id
        ? datos(api.PATCH('/admin/vehiculos/{vehiculo}/mantenimientos/{mantenimiento}', { params: { path: { vehiculo, mantenimiento: m.id } as never }, body: body as never }))
        : datos(api.POST('/admin/vehiculos/{vehiculo}/mantenimientos', { params: { path: { vehiculo } as never }, body: body as never }));
    },
    { invalidar, exito: 'Mantenimiento guardado', alTerminar: onCerrar },
  );
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => setF({ ...f, [k]: e.target.value });
  return (
    <Modal
      abierto
      titulo={m.id ? 'Editar mantenimiento' : 'Registrar mantenimiento'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          Guardar
        </Boton>
      }
    >
      <Grilla>
        <Selector
          etiqueta="Tipo *"
          value={f.tipo}
          onChange={set('tipo')}
          opciones={[
            { valor: 'PREVENTIVO', texto: 'Preventivo' },
            { valor: 'CORRECTIVO', texto: 'Correctivo' },
          ]}
        />
        <Campo etiqueta="Fecha *" type="date" max={hoy()} value={f.fecha} onChange={set('fecha')} error={g.errores.fecha} />
      </Grilla>
      <AreaTexto etiqueta="Qué se hizo *" value={f.descripcion} onChange={set('descripcion')} error={g.errores.descripcion} />
      <Grilla columnas={3}>
        <Campo etiqueta="Km" inputMode="numeric" value={f.km} onChange={set('km')} error={g.errores.km} />
        <Campo etiqueta="Costo (Bs)" inputMode="decimal" value={f.costo} onChange={set('costo')} error={g.errores.costo} />
        <Campo etiqueta="Taller" value={f.taller} onChange={set('taller')} error={g.errores.taller} />
      </Grilla>
      <fieldset className="space-y-2">
        <legend className="text-sm font-semibold">Próximo mantenimiento</legend>
        <Grilla>
          <Campo etiqueta="A los km" inputMode="numeric" value={f.proximo_km} onChange={set('proximo_km')} error={g.errores.proximo_km} />
          <Campo etiqueta="O en la fecha" type="date" value={f.proxima_fecha} onChange={set('proxima_fecha')} error={g.errores.proxima_fecha} />
        </Grilla>
      </fieldset>
    </Modal>
  );
}

// ---- Documentos ------------------------------------------------------------------------------

export function Documentos({ v }: { v: ConDetalle }) {
  const [editando, setEditando] = useState<Partial<Documento> | null>(null);
  const avisar = useAviso();
  const borrar = useGuardar((id: number) => datos(api.DELETE('/admin/vehiculos/{vehiculo}/documentos/{documento}', { params: { path: { vehiculo: v.id, documento: id } as never } })), { invalidar, exito: 'Documento borrado' });
  const tono = { VENCIDO: 'rojo', POR_VENCER: 'amarillo', VIGENTE: 'verde' } as const;

  return (
    <div className="space-y-4">
      <div className="flex justify-end">
        <Boton variante="secundario" icono="add" onClick={() => setEditando({ tipo: 'SOAT' })}>
          Documento
        </Boton>
      </div>
      <Tabla
        filas={v.documentos ?? []}
        clave={(d) => d.id}
        onFila={setEditando}
        vacio="Sin documentos cargados (SOAT, inspección técnica, seguro…)."
        columnas={[
          {
            titulo: 'Documento',
            celda: (d) => (
              <div>
                <b className="font-medium">{TIPOS_DOC[d.tipo] ?? d.tipo}</b>
                {d.numero && <small className="block text-tenue">N° {d.numero}</small>}
              </div>
            ),
          },
          { titulo: 'Vence', celda: (d) => diaCorto(d.vence_en) },
          {
            titulo: 'Estado',
            celda: (d) => <Insignia tono={tono[d.estado]}>{d.estado === 'VENCIDO' ? `Vencido hace ${-d.dias_para_vencer} d` : d.estado === 'POR_VENCER' ? `Vence en ${d.dias_para_vencer} d` : 'Vigente'}</Insignia>,
          },
          {
            titulo: '',
            className: 'text-right whitespace-nowrap',
            celda: (d) => (
              <span onClick={(e) => e.stopPropagation()}>
                {d.con_archivo && (
                  <button
                    aria-label={`Ver archivo de ${TIPOS_DOC[d.tipo] ?? d.tipo}`}
                    className="rounded-marca p-1 text-tenue hover:text-marca-texto"
                    onClick={() => descargar(`/admin/vehiculos/${v.id}/documentos/${d.id}/archivo`, `${v.placa}-${d.tipo}`).catch((e: Error) => avisar(e.message, 'peligro'))}
                  >
                    <Icono nombre="attach_file" />
                  </button>
                )}
                <button aria-label="Borrar documento" onClick={() => confirm('¿Borrar este documento?') && borrar.mutate(d.id)} className="rounded-marca p-1 text-tenue hover:text-peligro">
                  <Icono nombre="delete" />
                </button>
              </span>
            ),
          },
        ]}
      />
      {editando && <FormDocumento vehiculo={v.id} d={editando} onCerrar={() => setEditando(null)} />}
    </div>
  );
}

function FormDocumento({ vehiculo, d, onCerrar }: { vehiculo: number; d: Partial<Documento>; onCerrar: () => void }) {
  const [f, setF] = useState({ tipo: d.tipo ?? 'SOAT', numero: d.numero ?? '', emitido_en: d.emitido_en ?? '', vence_en: d.vence_en ?? '', observaciones: d.observaciones ?? '' });
  const [archivo, setArchivo] = useState<File | null>(null);
  const g = useGuardar(
    () =>
      enviarFormulario(`/admin/vehiculos/${vehiculo}/documentos${d.id ? `/${d.id}` : ''}`, {
        ...f,
        numero: f.numero || (d.id ? '' : null),
        emitido_en: f.emitido_en || (d.id ? '' : null),
        observaciones: f.observaciones || (d.id ? '' : null),
        archivo,
      }),
    { invalidar, exito: 'Documento guardado', alTerminar: onCerrar },
  );
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => setF({ ...f, [k]: e.target.value });
  return (
    <Modal
      abierto
      titulo={d.id ? 'Editar documento' : 'Nuevo documento'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          Guardar
        </Boton>
      }
    >
      <Grilla>
        <Selector etiqueta="Tipo *" value={f.tipo} onChange={set('tipo')} opciones={Object.entries(TIPOS_DOC).map(([valor, texto]) => ({ valor, texto }))} error={g.errores.tipo} />
        <Campo etiqueta="Número" value={f.numero} onChange={set('numero')} error={g.errores.numero} />
        <Campo etiqueta="Emitido" type="date" value={f.emitido_en} onChange={set('emitido_en')} error={g.errores.emitido_en} />
        <Campo etiqueta="Vence *" type="date" value={f.vence_en} onChange={set('vence_en')} error={g.errores.vence_en} />
      </Grilla>
      <AreaTexto etiqueta="Observaciones" value={f.observaciones} onChange={set('observaciones')} error={g.errores.observaciones} />
      <label className="block space-y-1">
        <span className="text-sm font-medium">Archivo (PDF, JPG o PNG, hasta 5 MB){d.con_archivo ? ' — reemplaza el actual' : ''}</span>
        <input type="file" accept=".pdf,.jpg,.jpeg,.png" onChange={(e) => setArchivo(e.target.files?.[0] ?? null)} className="block w-full text-sm" />
        {g.errores.archivo && <span className="text-xs text-peligro">{g.errores.archivo}</span>}
      </label>
    </Modal>
  );
}

// ---- Inspecciones ----------------------------------------------------------------------------

export function Inspecciones({ v }: { v: ConDetalle }) {
  const lista = v.inspecciones ?? [];
  if (!lista.length) return <p className="text-sm text-tenue">El mensajero carga la inspección al iniciar cada jornada; todavía no hay ninguna.</p>;
  return (
    <ul className="space-y-3">
      {lista.map((i) => (
        <li key={i.id} className={`rounded-marca border px-4 py-3 ${i.apto ? 'border-borde' : 'border-peligro/40 bg-peligro/5'}`}>
          <div className="flex items-center justify-between text-sm">
            <span>
              <b>{i.realizada_en ? new Date(i.realizada_en).toLocaleString('es-BO', { dateStyle: 'short', timeStyle: 'short' }) : '—'}</b>
              {i.mensajero && <span className="text-tenue"> · {i.mensajero}</span>}
            </span>
            <Insignia tono={i.apto ? 'verde' : 'rojo'}>{i.apto ? 'Apto' : 'Con fallas'}</Insignia>
          </div>
          <div className="mt-2 flex flex-wrap gap-2 text-xs">
            {i.checklist.map((c) => (
              <span key={c.codigo} className={`inline-flex items-center gap-1 ${c.ok === false ? 'font-semibold text-peligro' : 'text-tenue'}`}>
                <Icono nombre={c.ok === false ? 'close' : c.ok ? 'check' : 'remove'} />
                {c.texto}
              </span>
            ))}
          </div>
          {i.observaciones && <p className="mt-2 text-sm">{i.observaciones}</p>}
          {i.con_foto && <FotoInspeccion vehiculo={v.id} id={i.id} />}
        </li>
      ))}
    </ul>
  );
}

function FotoInspeccion({ vehiculo, id }: { vehiculo: number; id: number }) {
  const avisar = useAviso();
  return (
    <button className="mt-2 inline-flex items-center gap-1 text-sm text-marca-texto hover:underline" onClick={() => descargar(`/admin/vehiculos/${vehiculo}/inspecciones/${id}/foto`, `inspeccion-${id}`).catch((e: Error) => avisar(e.message, 'peligro'))}>
      <Icono nombre="photo_camera" /> Ver foto
    </button>
  );
}
