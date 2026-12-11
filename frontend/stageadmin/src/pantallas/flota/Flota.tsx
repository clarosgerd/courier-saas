import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { diaCorto, entero } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { Asignacion, Documentos, Inspecciones, Mantenimientos } from './secciones';

type Proximo = { fecha: string | null; km: number | null; faltan_km: number | null; faltan_dias: number | null } | null;
export type Vehiculo = {
  id: number;
  placa: string;
  tipo_transporte: { codigo: string; descripcion: string } | null;
  descripcion: string | null;
  marca: string | null;
  modelo: string | null;
  anio: number | null;
  sucursal: { id: number; abreviatura: string; nombre: string } | null;
  es_propio: boolean;
  capacidad_kg: number;
  caja_largo_cm: number | null;
  caja_ancho_cm: number | null;
  caja_alto_cm: number | null;
  capacidad_m3: number;
  mensajero: { id: number; nombre: string; desde: string } | null;
  km_actual: number | null;
  proximo_mantenimiento: Proximo;
  estado: 'OPERATIVO' | 'NO_APTO' | 'INACTIVO';
  estado_motivo: string | null;
  activo: boolean;
};
export type Alerta = { tipo: 'DOCUMENTO' | 'MANTENIMIENTO' | 'INSPECCION' | string; nivel: 'ALTA' | 'MEDIA' | 'BAJA'; vehiculo: { id: number; placa: string }; detalle: string; fecha?: string | null };
type Tipo = { codigo: string; descripcion: string; ambito: string };

const ESTADO = { OPERATIVO: ['Operativo', 'verde'], NO_APTO: ['No apto', 'rojo'], INACTIVO: ['Inactivo', 'gris'] } as const;
const NIVEL = { ALTA: 'rojo', MEDIA: 'amarillo', BAJA: 'azul' } as const;

export const textoProximo = (p: Proximo) =>
  !p ? '—' : [p.km != null ? `${entero(p.km)} km${p.faltan_km != null ? ` (faltan ${entero(p.faltan_km)})` : ''}` : null, p.fecha ? `${diaCorto(p.fecha)}${p.faltan_dias != null ? ` (${p.faltan_dias < 0 ? `hace ${-p.faltan_dias} d` : `en ${p.faltan_dias} d`})` : ''}` : null].filter(Boolean).join(' / ');

/** ADM-06 Flota, capacidad y asignación: vehículos, a quién están asignados y sus alertas. */
export function Flota() {
  const [filtro, setFiltro] = useState({ q: '', sucursal_id: '', tipo_transporte: '', activo: '1' });
  const [abierto, setAbierto] = useState<number | 'nuevo' | null>(null);
  const sucursales = useSucursales();
  const q = useQuery({
    queryKey: ['vehiculos', filtro],
    queryFn: async () => {
      // Booleanos como 1/0: Laravel no acepta "true" en la query.
      const query = Object.fromEntries(Object.entries(filtro).filter(([, v]) => v));
      return (await datos(api.GET('/admin/vehiculos', { params: { query: query as never } }))) as unknown as { data: Vehiculo[]; meta: { tipos_transporte: Tipo[] } };
    },
  });
  const alertas = useQuery({
    queryKey: ['vehiculos', 'alertas'],
    queryFn: async () => (await datos(api.GET('/admin/flota/alertas'))) as unknown as { data: Alerta[]; meta: { por_nivel: Record<string, number> } },
  });

  return (
    <>
      <Encabezado
        titulo="Flota y asignación"
        subtitulo="Vehículos con su capacidad, el mensajero asignado, mantenimientos y documentos."
        accion={
          <Boton icono="add" onClick={() => setAbierto('nuevo')}>
            Nuevo vehículo
          </Boton>
        }
      />
      {!!alertas.data?.data.length && (
        <Panel titulo={`Alertas de la flota (${alertas.data.data.length})`} className="mb-5">
          <ul className="divide-y divide-borde">
            {alertas.data.data.map((a, i) => (
              <li key={i} className="flex items-center gap-3 py-2 text-sm">
                <Insignia tono={NIVEL[a.nivel] ?? 'gris'}>{a.nivel === 'ALTA' ? 'Urgente' : a.nivel === 'MEDIA' ? 'Pronto' : 'Aviso'}</Insignia>
                <button className="font-semibold text-marca-texto hover:underline" onClick={() => setAbierto(a.vehiculo.id)}>
                  {a.vehiculo.placa}
                </button>
                <span>{a.detalle}</span>
              </li>
            ))}
          </ul>
        </Panel>
      )}
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_12rem_12rem_10rem]">
          <Campo etiqueta="Buscar" placeholder="Placa, marca o modelo" value={filtro.q} onChange={(e) => setFiltro({ ...filtro, q: e.target.value })} />
          <Selector etiqueta="Sucursal" value={filtro.sucursal_id} vacio="Todas" onChange={(e) => setFiltro({ ...filtro, sucursal_id: e.target.value })} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))} />
          <Selector etiqueta="Tipo" value={filtro.tipo_transporte} vacio="Todos" onChange={(e) => setFiltro({ ...filtro, tipo_transporte: e.target.value })} opciones={(q.data?.meta.tipos_transporte ?? []).map((t) => ({ valor: t.codigo, texto: t.descripcion }))} />
          <Selector
            etiqueta="Mostrar"
            value={filtro.activo}
            vacio="Todos"
            onChange={(e) => setFiltro({ ...filtro, activo: e.target.value })}
            opciones={[
              { valor: '1', texto: 'Activos' },
              { valor: '0', texto: 'Inactivos' },
            ]}
          />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={q.data.data}
            clave={(v) => v.id}
            onFila={(v) => setAbierto(v.id)}
            vacio="No hay vehículos con esos filtros."
            columnas={[
              {
                titulo: 'Vehículo',
                celda: (v) => (
                  <div>
                    <b>{v.placa}</b>
                    <small className="block text-tenue">{[v.tipo_transporte?.descripcion, v.marca, v.modelo, v.anio].filter(Boolean).join(' · ')}</small>
                  </div>
                ),
              },
              { titulo: 'Sucursal', celda: (v) => v.sucursal?.abreviatura ?? '—' },
              { titulo: 'Mensajero', celda: (v) => v.mensajero?.nombre ?? <span className="text-tenue">Sin asignar</span> },
              { titulo: 'Capacidad', celda: (v) => `${entero(v.capacidad_kg)} kg · ${v.capacidad_m3.toLocaleString('es-BO')} m³` },
              { titulo: 'Km', className: 'text-right', celda: (v) => entero(v.km_actual) },
              { titulo: 'Próximo mantenimiento', celda: (v) => <span className="text-tenue">{textoProximo(v.proximo_mantenimiento)}</span> },
              {
                titulo: 'Estado',
                celda: (v) => (
                  <span title={v.estado_motivo ?? undefined}>
                    <Insignia tono={ESTADO[v.estado][1]}>{ESTADO[v.estado][0]}</Insignia>
                  </span>
                ),
              },
            ]}
          />
        )}
      </Panel>
      {abierto && <FichaVehiculo id={abierto === 'nuevo' ? null : abierto} tipos={q.data?.meta.tipos_transporte ?? []} onCerrar={() => setAbierto(null)} onCreado={setAbierto} />}
    </>
  );
}

type Seccion = 'datos' | 'asignacion' | 'mantenimientos' | 'documentos' | 'inspecciones';

function FichaVehiculo({ id, tipos, onCerrar, onCreado }: { id: number | null; tipos: Tipo[]; onCerrar: () => void; onCreado: (id: number) => void }) {
  const [seccion, setSeccion] = useState<Seccion>('datos');
  const q = useQuery({
    queryKey: ['vehiculos', 'ficha', id],
    enabled: id != null,
    queryFn: async () => (await datos(api.GET('/admin/vehiculos/{vehiculo}', { params: { path: { vehiculo: id! } as never } }))).data as unknown as Vehiculo & { alertas: Alerta[] },
  });
  const v = q.data;

  return (
    <Modal abierto lateral titulo={id == null ? 'Nuevo vehículo' : (v?.placa ?? 'Vehículo')} onCerrar={onCerrar}>
      {id == null ? (
        <FormVehiculo tipos={tipos} onGuardado={onCreado} />
      ) : q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : (
        v && (
          <>
            <div className="flex flex-wrap items-center gap-2 text-sm">
              <Insignia tono={ESTADO[v.estado][1]}>{ESTADO[v.estado][0]}</Insignia>
              {v.estado_motivo && <span className="text-peligro">{v.estado_motivo}</span>}
              <span className="ml-auto text-tenue">
                <Icono nombre="speed" /> {entero(v.km_actual)} km
              </span>
            </div>
            {v.alertas.map((a, i) => (
              <Aviso key={i} tono={a.nivel === 'ALTA' ? 'peligro' : 'alerta'}>
                {a.detalle}
              </Aviso>
            ))}
            <Pestanas
              actual={seccion}
              onCambiar={setSeccion}
              pestanas={[
                { valor: 'datos', texto: 'Datos' },
                { valor: 'asignacion', texto: 'Asignación' },
                { valor: 'mantenimientos', texto: 'Mantenimiento' },
                { valor: 'documentos', texto: 'Documentos' },
                { valor: 'inspecciones', texto: 'Inspecciones' },
              ]}
            />
            {seccion === 'datos' && <FormVehiculo key={JSON.stringify(v)} v={v} tipos={tipos} />}
            {seccion === 'asignacion' && <Asignacion v={v} />}
            {seccion === 'mantenimientos' && <Mantenimientos v={v} />}
            {seccion === 'documentos' && <Documentos v={v} />}
            {seccion === 'inspecciones' && <Inspecciones v={v} />}
          </>
        )
      )}
    </Modal>
  );
}

const num = (s: string) => (s === '' ? null : Number(s.replace(',', '.')));
const txt = (n: number | null | undefined) => (n == null ? '' : String(n));

function FormVehiculo({ v, tipos, onGuardado }: { v?: Vehiculo; tipos: Tipo[]; onGuardado?: (id: number) => void }) {
  const sucursales = useSucursales();
  const [f, setF] = useState({
    placa: v?.placa ?? '',
    tipo_transporte: v?.tipo_transporte?.codigo ?? '',
    sucursal_id: txt(v?.sucursal?.id),
    descripcion: v?.descripcion ?? '',
    marca: v?.marca ?? '',
    modelo: v?.modelo ?? '',
    anio: txt(v?.anio),
    es_propio: v?.es_propio ?? true,
    activo: v?.activo ?? true,
    capacidad_kg: txt(v?.capacidad_kg),
    caja_largo_cm: txt(v?.caja_largo_cm),
    caja_ancho_cm: txt(v?.caja_ancho_cm),
    caja_alto_cm: txt(v?.caja_alto_cm),
    capacidad_m3: txt(v?.capacidad_m3),
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const medidas = [f.caja_largo_cm, f.caja_ancho_cm, f.caja_alto_cm].map(num);
  const calculado = medidas.every((m) => m != null && m > 0) ? Math.round(medidas.reduce((a, b) => a! * b!, 1)! / 1000) / 1000 : null;
  const g = useGuardar(
    async () => {
      const body = {
        ...f,
        sucursal_id: num(f.sucursal_id),
        descripcion: f.descripcion || null,
        marca: f.marca || null,
        modelo: f.modelo || null,
        anio: num(f.anio),
        capacidad_kg: num(f.capacidad_kg),
        caja_largo_cm: medidas[0],
        caja_ancho_cm: medidas[1],
        caja_alto_cm: medidas[2],
        capacidad_m3: calculado ?? num(f.capacidad_m3),
      };
      const r = v ? api.PATCH('/admin/vehiculos/{vehiculo}', { params: { path: { vehiculo: v.id } as never }, body: body as never }) : api.POST('/admin/vehiculos', { body: body as never });
      return (await datos(r)) as unknown as { data: Vehiculo };
    },
    { invalidar: [['vehiculos']], exito: v ? 'Vehículo guardado' : 'Vehículo creado', alTerminar: (r) => onGuardado?.(r.data.id) },
  );
  const e = g.errores;

  return (
    <div className="space-y-4">
      <Grilla>
        <Campo etiqueta="Placa *" value={f.placa} onChange={set('placa')} error={e.placa} />
        <Selector etiqueta="Tipo *" value={f.tipo_transporte} vacio="Elegí" onChange={set('tipo_transporte')} opciones={tipos.map((t) => ({ valor: t.codigo, texto: t.descripcion }))} error={e.tipo_transporte} />
        <Selector etiqueta="Sucursal *" value={f.sucursal_id} vacio="Elegí" onChange={set('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))} error={e.sucursal_id} />
        <Campo etiqueta="Descripción" placeholder="Ej. Moto de reparto centro" value={f.descripcion} onChange={set('descripcion')} error={e.descripcion} />
      </Grilla>
      <Grilla columnas={3}>
        <Campo etiqueta="Marca" value={f.marca} onChange={set('marca')} error={e.marca} />
        <Campo etiqueta="Modelo" value={f.modelo} onChange={set('modelo')} error={e.modelo} />
        <Campo etiqueta="Año" inputMode="numeric" value={f.anio} onChange={set('anio')} error={e.anio} />
      </Grilla>
      <fieldset className="space-y-3 rounded-marca border border-borde p-4">
        <legend className="px-1 text-sm font-semibold">Capacidad</legend>
        <Campo etiqueta="Peso máximo (kg) *" inputMode="decimal" value={f.capacidad_kg} onChange={set('capacidad_kg')} error={e.capacidad_kg} />
        <Grilla columnas={3}>
          <Campo etiqueta="Largo útil (cm)" inputMode="decimal" value={f.caja_largo_cm} onChange={set('caja_largo_cm')} error={e.caja_largo_cm} />
          <Campo etiqueta="Ancho útil (cm)" inputMode="decimal" value={f.caja_ancho_cm} onChange={set('caja_ancho_cm')} error={e.caja_ancho_cm} />
          <Campo etiqueta="Alto útil (cm)" inputMode="decimal" value={f.caja_alto_cm} onChange={set('caja_alto_cm')} error={e.caja_alto_cm} />
        </Grilla>
        {calculado != null ? (
          <p className="text-sm">
            Volumen: <b>{calculado.toLocaleString('es-BO')} m³</b> <small className="text-tenue">(calculado de las medidas)</small>
          </p>
        ) : (
          <Campo etiqueta="Volumen (m³) *" inputMode="decimal" ayuda="O cargá las tres medidas de la caja y se calcula." value={f.capacidad_m3} onChange={set('capacidad_m3')} error={e.capacidad_m3} />
        )}
      </fieldset>
      <Interruptor etiqueta="Vehículo propio de la empresa" ayuda="Apagado = del mensajero o alquilado." checked={f.es_propio} onChange={(es_propio) => setF({ ...f, es_propio })} />
      {v && <Interruptor etiqueta="Activo" ayuda="Un vehículo inactivo no se asigna ni entra en rutas (no se borra: tiene historial)." checked={f.activo} onChange={(activo) => setF({ ...f, activo })} />}
      <div className="flex justify-end">
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {v ? 'Guardar' : 'Crear vehículo'}
        </Boton>
      </div>
    </div>
  );
}
