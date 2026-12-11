import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useMensajeros, useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, fechaHora, hoy } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type Estado = 'DISPONIBLE' | 'ASIGNADO' | 'EN_REPARACION' | 'PERDIDO' | 'BAJA';
type Activo = {
  id: number;
  tipo: string;
  tipo_nombre: string;
  marca: string | null;
  modelo: string | null;
  serie: string;
  estado: Estado;
  asignado_a: { id: number; nombre: string | null } | null;
  sucursal: { id: number; nombre: string | null } | null;
  es_repuesto: boolean;
};
type Ficha = Activo & {
  costo: number | null;
  comprado_en: string | null;
  notas: string | null;
  historial: { tipo: string; fecha: string; mensajero: string | null; registrado_por: string | null; observacion: string | null }[];
};
type Solicitud = { id: number; mensajero: { id: number; nombre: string | null }; motivo: string; motivo_nombre: string; ubicacion: { lat: number; lng: number } | null; estado: string; creada_en: string; activo_id: number | null };
type Indicador = {
  mes: string;
  por_mensajero: { user_id: number; nombre: string | null; etiquetas_a_mano: number; stickers_kit: number; equipos_perdidos: number }[];
  repuestos_por_sucursal: { sucursal_id: number; sucursal: string; impresoras_repuesto: number; alerta: boolean }[];
  solicitudes_pendientes: number;
};

const TIPOS = { IMPRESORA: 'Impresora', LECTOR: 'Lector', CELULAR: 'Celular', BALANZA: 'Balanza', TABLETA: 'Tableta' };
export const ESTADOS: Record<Estado, [string, 'verde' | 'azul' | 'amarillo' | 'rojo' | 'gris']> = {
  DISPONIBLE: ['Disponible', 'verde'],
  ASIGNADO: ['Asignado', 'azul'],
  EN_REPARACION: ['En reparación', 'amarillo'],
  PERDIDO: ['Perdido', 'rojo'],
  BAJA: ['De baja', 'gris'],
};
const MOVIMIENTO: Record<string, string> = { ALTA: 'Alta', ASIGNACION: 'Asignado', DEVOLUCION: 'Devuelto', REPARACION: 'A reparación', PERDIDA: 'Pérdida', BAJA: 'Baja' };

/** ADM-28 Activos: impresoras, lectores, celulares, balanzas y tabletas, con su historial. */
export function Activos() {
  const [pestana, setPestana] = useState<'inventario' | 'pedidos' | 'indicador'>('inventario');
  const pendientes = useQuery({
    queryKey: ['activos', 'solicitudes'],
    queryFn: async () => (await datos(api.GET('/admin/activos/solicitudes'))).data as unknown as Solicitud[],
  });
  const n = pendientes.data?.length ?? 0;
  return (
    <>
      <Encabezado titulo="Activos" subtitulo="Equipos de la empresa: a quién están asignados, reparaciones, pérdidas y repuestos por sucursal." />
      <Pestanas
        actual={pestana}
        onCambiar={setPestana}
        pestanas={[
          { valor: 'inventario', texto: 'Inventario', icono: 'inventory_2' },
          { valor: 'pedidos', texto: n ? `Pedidos de repuesto (${n})` : 'Pedidos de repuesto', icono: 'print' },
          { valor: 'indicador', texto: 'Indicador del mes', icono: 'monitoring' },
        ]}
      />
      <div className="mt-5">
        {pestana === 'inventario' && <Inventario />}
        {pestana === 'pedidos' && <Pedidos lista={pendientes.data} cargando={pendientes.isPending} />}
        {pestana === 'indicador' && <IndicadorMes />}
      </div>
    </>
  );
}

function Inventario() {
  const [filtro, setFiltro] = useState({ tipo: '', estado: '', sucursal_id: '' });
  const [abierto, setAbierto] = useState<number | 'nuevo' | null>(null);
  const sucursales = useSucursales();
  const q = useQuery({
    queryKey: ['activos', filtro],
    queryFn: async () => (await datos(api.GET('/admin/activos', { params: { query: Object.fromEntries(Object.entries(filtro).filter(([, v]) => v)) as never } }))).data as unknown as Activo[],
  });
  return (
    <Panel
      accion={
        <Boton icono="add" onClick={() => setAbierto('nuevo')}>
          Nuevo activo
        </Boton>
      }
    >
      <div className="mb-4 grid gap-3 sm:grid-cols-3">
        <Selector etiqueta="Tipo" value={filtro.tipo} vacio="Todos" onChange={(e) => setFiltro({ ...filtro, tipo: e.target.value })} opciones={Object.entries(TIPOS).map(([valor, texto]) => ({ valor, texto }))} />
        <Selector etiqueta="Estado" value={filtro.estado} vacio="Todos" onChange={(e) => setFiltro({ ...filtro, estado: e.target.value })} opciones={Object.entries(ESTADOS).map(([valor, [texto]]) => ({ valor, texto }))} />
        <Selector etiqueta="Sucursal" value={filtro.sucursal_id} vacio="Todas" onChange={(e) => setFiltro({ ...filtro, sucursal_id: e.target.value })} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))} />
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <Tabla
          filas={q.data}
          clave={(a) => a.id}
          onFila={(a) => setAbierto(a.id)}
          vacio="No hay activos con esos filtros."
          columnas={[
            {
              titulo: 'Equipo',
              celda: (a) => (
                <div>
                  <b className="font-medium">{a.tipo_nombre}</b> {[a.marca, a.modelo].filter(Boolean).join(' ')}
                  {a.es_repuesto && (
                    <span className="ml-1">
                      <Insignia tono="marca">Repuesto</Insignia>
                    </span>
                  )}
                </div>
              ),
            },
            { titulo: 'Serie', celda: (a) => <code className="text-xs">{a.serie}</code> },
            { titulo: 'Sucursal', celda: (a) => a.sucursal?.nombre ?? '—' },
            { titulo: 'Asignado a', celda: (a) => a.asignado_a?.nombre ?? <span className="text-tenue">—</span> },
            { titulo: 'Estado', celda: (a) => <Insignia tono={ESTADOS[a.estado][1]}>{ESTADOS[a.estado][0]}</Insignia> },
          ]}
        />
      )}
      {abierto && <FichaActivo id={abierto === 'nuevo' ? null : abierto} onCerrar={() => setAbierto(null)} onCreado={setAbierto} />}
    </Panel>
  );
}

type Accion = 'devolver' | 'reparacion' | 'perdida' | 'baja';
const ACCIONES: Record<Accion, { texto: string; icono: string; permitido: Estado[]; boton: string; peligro?: boolean; etiqueta: string }> = {
  devolver: { texto: 'Recibir devolución', icono: 'assignment_return', permitido: ['ASIGNADO', 'EN_REPARACION', 'PERDIDO'], boton: 'Recibir', etiqueta: 'Observación (estado en que vuelve)' },
  reparacion: { texto: 'Enviar a reparación', icono: 'build', permitido: ['DISPONIBLE', 'ASIGNADO'], boton: 'Enviar', etiqueta: 'Qué falla / dónde se repara' },
  perdida: { texto: 'Registrar pérdida', icono: 'report', permitido: ['DISPONIBLE', 'ASIGNADO'], boton: 'Registrar pérdida', peligro: true, etiqueta: 'Qué pasó' },
  baja: { texto: 'Dar de baja', icono: 'delete_forever', permitido: ['DISPONIBLE', 'ASIGNADO', 'EN_REPARACION', 'PERDIDO'], boton: 'Dar de baja', peligro: true, etiqueta: 'Motivo' },
};

function FichaActivo({ id, onCerrar, onCreado }: { id: number | null; onCerrar: () => void; onCreado: (id: number) => void }) {
  const [accion, setAccion] = useState<Accion | 'asignar' | null>(null);
  const q = useQuery({
    queryKey: ['activos', 'ficha', id],
    enabled: id != null,
    queryFn: async () => (await datos(api.GET('/admin/activos/{activo}', { params: { path: { activo: id! } as never } }))).data as unknown as Ficha,
  });
  const ejecutar = useGuardar(
    ({ que, observacion }: { que: Accion; observacion: string }) =>
      datos(api.POST(`/admin/activos/{activo}/${que}` as '/admin/activos/{activo}/devolver', { params: { path: { activo: id! } as never }, body: { observacion: observacion || null } as never })),
    { invalidar: [['activos']], exito: 'Listo', alTerminar: () => setAccion(null) },
  );
  const a = q.data;

  return (
    <Modal abierto lateral titulo={id == null ? 'Nuevo activo' : a ? `${a.tipo_nombre} ${a.serie}` : 'Activo'} onCerrar={onCerrar}>
      {id == null ? (
        <FormActivo onGuardado={onCreado} />
      ) : q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : (
        a && (
          <>
            <div className="flex items-center gap-2">
              <Insignia tono={ESTADOS[a.estado][1]}>{ESTADOS[a.estado][0]}</Insignia>
              {a.asignado_a && <span className="text-sm">a {a.asignado_a.nombre}</span>}
            </div>
            <div className="flex flex-wrap gap-2">
              {a.estado === 'DISPONIBLE' && (
                <Boton icono="person_add" onClick={() => setAccion('asignar')}>
                  Asignar a un mensajero
                </Boton>
              )}
              {(Object.keys(ACCIONES) as Accion[])
                .filter((k) => ACCIONES[k].permitido.includes(a.estado))
                .map((k) => (
                  <Boton key={k} variante={ACCIONES[k].peligro ? 'fantasma' : 'secundario'} icono={ACCIONES[k].icono} onClick={() => setAccion(k)}>
                    {ACCIONES[k].texto}
                  </Boton>
                ))}
            </div>
            <FormActivo key={JSON.stringify(a)} a={a} />
            <section>
              <h3 className="mb-2 text-sm font-semibold">Historial</h3>
              <ol className="space-y-2 border-l-2 border-borde pl-4">
                {a.historial.map((m, i) => (
                  <li key={i} className="text-sm">
                    <b>{MOVIMIENTO[m.tipo] ?? m.tipo}</b>
                    {m.mensajero && ` · ${m.mensajero}`} <small className="text-tenue">{fechaHora(m.fecha, { anio: true })}</small>
                    {m.observacion && <span className="block text-tenue">{m.observacion}</span>}
                    {m.registrado_por && <small className="block text-xs text-tenue">por {m.registrado_por}</small>}
                  </li>
                ))}
              </ol>
            </section>
            {accion === 'asignar' && <Asignar activo={a} onCerrar={() => setAccion(null)} />}
            {accion && accion !== 'asignar' && (
              <DialogoTexto
                titulo={ACCIONES[accion].texto}
                etiqueta={ACCIONES[accion].etiqueta}
                textoBoton={ACCIONES[accion].boton}
                obligatorio={accion === 'perdida'}
                peligro={ACCIONES[accion].peligro}
                cargando={ejecutar.isPending}
                error={ejecutar.errores.activo ?? ejecutar.errores.observacion}
                onCerrar={() => setAccion(null)}
                onAceptar={(observacion) => ejecutar.mutate({ que: accion, observacion })}
              />
            )}
          </>
        )
      )}
    </Modal>
  );
}

function Asignar({ activo, onCerrar }: { activo: Activo; onCerrar: () => void }) {
  const { puede } = useSesion();
  const mensajeros = useMensajeros(puede('usuario.gestionar'));
  const [f, setF] = useState({ user_id: '', observacion: '' });
  const g = useGuardar(
    () => datos(api.POST('/admin/activos/{activo}/asignar', { params: { path: { activo: activo.id } as never }, body: { user_id: Number(f.user_id), observacion: f.observacion || null } as never })),
    { invalidar: [['activos']], exito: 'Activo asignado', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo={`Asignar ${activo.tipo_nombre.toLowerCase()} ${activo.serie}`}
      onCerrar={onCerrar}
      pie={
        <Boton icono="check" disabled={!f.user_id} cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          Asignar
        </Boton>
      }
    >
      {!puede('usuario.gestionar') && <Aviso tono="info">Para elegir el mensajero hace falta el permiso de usuarios.</Aviso>}
      {g.errores.activo && <Aviso>{g.errores.activo}</Aviso>}
      <Selector etiqueta="Mensajero *" value={f.user_id} vacio="Elegí" onChange={(e) => setF({ ...f, user_id: e.target.value })} opciones={(mensajeros.data ?? []).map((m) => ({ valor: m.id, texto: m.nombre }))} error={g.errores.user_id} />
      <AreaTexto etiqueta="Observación" value={f.observacion} onChange={(e) => setF({ ...f, observacion: e.target.value })} />
      {activo.tipo === 'IMPRESORA' && <small className="block text-xs text-tenue">Si el mensajero había pedido impresora de repuesto, su pedido queda atendido.</small>}
    </Modal>
  );
}

function FormActivo({ a, onGuardado }: { a?: Ficha; onGuardado?: (id: number) => void }) {
  const sucursales = useSucursales();
  const [f, setF] = useState({
    tipo: a?.tipo ?? 'IMPRESORA',
    serie: a?.serie ?? '',
    marca: a?.marca ?? '',
    modelo: a?.modelo ?? '',
    sucursal_id: a?.sucursal ? String(a.sucursal.id) : '',
    es_repuesto: a?.es_repuesto ?? false,
    costo: a?.costo != null ? String(a.costo) : '',
    comprado_en: a?.comprado_en ?? '',
    notas: a?.notas ?? '',
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => setF({ ...f, [k]: e.target.value });
  const g = useGuardar(
    async () => {
      const body = { ...f, marca: f.marca || null, modelo: f.modelo || null, sucursal_id: f.sucursal_id ? Number(f.sucursal_id) : null, costo: f.costo ? Number(f.costo.replace(',', '.')) : null, comprado_en: f.comprado_en || null, notas: f.notas || null };
      const r = a ? api.PATCH('/admin/activos/{activo}', { params: { path: { activo: a.id } as never }, body: body as never }) : api.POST('/admin/activos', { body: body as never });
      return (await datos(r)) as unknown as { data: Activo };
    },
    { invalidar: [['activos']], exito: a ? 'Activo guardado' : 'Activo dado de alta', alTerminar: (r) => onGuardado?.(r.data.id) },
  );
  return (
    <div className="space-y-4">
      <Grilla>
        <Selector etiqueta="Tipo *" value={f.tipo} disabled={!!a} onChange={set('tipo')} opciones={Object.entries(TIPOS).map(([valor, texto]) => ({ valor, texto }))} error={g.errores.tipo} />
        <Campo etiqueta="N° de serie *" value={f.serie} disabled={!!a} onChange={set('serie')} error={g.errores.serie} />
        <Campo etiqueta="Marca" value={f.marca} onChange={set('marca')} error={g.errores.marca} />
        <Campo etiqueta="Modelo" value={f.modelo} onChange={set('modelo')} error={g.errores.modelo} />
        <Selector etiqueta="Sucursal" value={f.sucursal_id} vacio="—" onChange={set('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))} error={g.errores.sucursal_id} />
        <Campo etiqueta="Costo (Bs)" inputMode="decimal" value={f.costo} onChange={set('costo')} error={g.errores.costo} ayuda={a?.costo != null ? bs(a.costo) : undefined} />
        <Campo etiqueta="Comprado el" type="date" max={hoy()} value={f.comprado_en} onChange={set('comprado_en')} error={g.errores.comprado_en} />
      </Grilla>
      <Interruptor etiqueta="De repuesto" ayuda="Queda en la sucursal para reemplazar uno que falla en la calle." checked={f.es_repuesto} onChange={(es_repuesto) => setF({ ...f, es_repuesto })} />
      <AreaTexto etiqueta="Notas" value={f.notas} onChange={set('notas')} error={g.errores.notas} />
      <div className="flex justify-end">
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {a ? 'Guardar' : 'Dar de alta'}
        </Boton>
      </div>
    </div>
  );
}

function Pedidos({ lista, cargando }: { lista?: Solicitud[]; cargando: boolean }) {
  if (cargando) return <Cargando />;
  return (
    <Panel titulo="Pedidos pendientes" subtitulo="Mensajeros que reportaron su impresora con falla y pidieron una de repuesto. Se atienden asignándoles una impresora disponible desde el inventario.">
      <Tabla
        filas={lista ?? []}
        clave={(s) => s.id}
        vacio="No hay pedidos pendientes."
        columnas={[
          { titulo: 'Mensajero', celda: (s) => <b className="font-medium">{s.mensajero.nombre}</b> },
          { titulo: 'Motivo', celda: (s) => s.motivo_nombre },
          { titulo: 'Pedido', celda: (s) => <span className="text-tenue">{fechaHora(s.creada_en, { anio: true })}</span> },
          {
            titulo: 'Dónde está',
            celda: (s) =>
              s.ubicacion ? (
                <a className="text-marca-texto hover:underline" target="_blank" rel="noreferrer" href={`https://www.openstreetmap.org/?mlat=${s.ubicacion.lat}&mlon=${s.ubicacion.lng}#map=17/${s.ubicacion.lat}/${s.ubicacion.lng}`}>
                  Ver en el mapa
                </a>
              ) : (
                '—'
              ),
          },
        ]}
      />
    </Panel>
  );
}

function IndicadorMes() {
  const [mes, setMes] = useState(hoy().slice(0, 7));
  const q = useQuery({
    queryKey: ['activos', 'indicador', mes],
    queryFn: async () => (await datos(api.GET('/admin/activos/indicador', { params: { query: { mes } as never } }))).data as unknown as Indicador,
  });
  return (
    <div className="space-y-5">
      <div className="w-48">
        <Campo etiqueta="Mes" type="month" value={mes} max={hoy().slice(0, 7)} onChange={(e) => e.target.value && setMes(e.target.value)} />
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <div className="grid gap-5 lg:grid-cols-[2fr_1fr]">
          <Panel titulo="Por mensajero" subtitulo="Muchas etiquetas hechas a mano suelen indicar una impresora con problemas.">
            <Tabla
              filas={q.data.por_mensajero}
              clave={(m) => m.user_id}
              vacio="Sin movimientos en el mes."
              columnas={[
                { titulo: 'Mensajero', celda: (m) => m.nombre ?? '—' },
                { titulo: 'Etiquetas a mano', className: 'text-right', celda: (m) => m.etiquetas_a_mano },
                { titulo: 'Stickers del kit', className: 'text-right', celda: (m) => m.stickers_kit },
                { titulo: 'Equipos perdidos', className: 'text-right', celda: (m) => (m.equipos_perdidos ? <span className="font-semibold text-peligro">{m.equipos_perdidos}</span> : 0) },
              ]}
            />
          </Panel>
          <Panel titulo="Impresoras de repuesto" subtitulo={q.data.solicitudes_pendientes ? `${q.data.solicitudes_pendientes} pedido(s) sin atender` : undefined}>
            <ul className="divide-y divide-borde text-sm">
              {q.data.repuestos_por_sucursal.map((r) => (
                <li key={r.sucursal_id} className="flex items-center justify-between py-2">
                  <span>{r.sucursal}</span>
                  {r.alerta ? <Insignia tono="rojo">Sin repuesto</Insignia> : <b>{r.impresoras_repuesto}</b>}
                </li>
              ))}
            </ul>
          </Panel>
        </div>
      )}
    </div>
  );
}
