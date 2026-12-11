import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useRoles, useZonasReparto } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type Persona = {
  id: number;
  nombre: string;
  email: string;
  celular: string | null;
  role: string;
  roles: string[];
  tipo_documento: string | null;
  nro_documento: string | null;
  codigo_interno: string | null;
  estado_personal: Estado;
  acceso_activo: boolean;
  sucursales: { id: number; abreviatura: string; nombre: string }[];
  zonas: { id: number; codigo: string; nombre: string }[];
  vehiculo_actual: { id: number; placa: string } | null;
  puntaje: number | null;
  calificaciones_count: number;
};
type Ficha = Persona & {
  vehiculos: { placa: string; tipo: string; desde: string; hasta: string | null }[];
  jornadas: { fecha: string; estado: string; vehiculo: string | null; entregas: number; entregas_fallidas: number; km: number | null; diferencia_caja: number | null }[];
  calificaciones: { estrellas: number; comentario: string | null; origen: string | null; fecha: string | null }[];
};
type Meta = { estados: Estado[]; tipos_documento: { codigo: string; descripcion: string }[] };
type Estado = 'ACTIVO' | 'VACACION' | 'BAJA' | 'SUSPENDIDO';

const ESTADO: Record<Estado, { texto: string; tono: 'verde' | 'azul' | 'gris' | 'rojo' }> = {
  ACTIVO: { texto: 'Activo', tono: 'verde' },
  VACACION: { texto: 'Vacaciones', tono: 'azul' },
  SUSPENDIDO: { texto: 'Suspendido', tono: 'rojo' },
  BAJA: { texto: 'Baja', tono: 'gris' },
};

export const Estrellas = ({ valor }: { valor: number | null }) =>
  valor == null ? (
    <span className="text-tenue">Sin calificar</span>
  ) : (
    <span className="inline-flex items-center gap-1" title={`${valor} de 5`}>
      <Icono nombre="star" className="text-alerta" />
      {valor.toLocaleString('es-BO', { maximumFractionDigits: 1 })}
    </span>
  );

/** ADM-05 Personal y mensajeros: datos laborales, zonas habituales y la ficha con su historial. */
export function Personal() {
  const [filtro, setFiltro] = useState({ q: '', role: '', estado_personal: '' });
  const [abierta, setAbierta] = useState<number | null>(null);
  const roles = useRoles();
  const q = useQuery({
    queryKey: ['personal', filtro],
    queryFn: async () => {
      const query = Object.fromEntries(Object.entries(filtro).filter(([, v]) => v));
      return (await datos(api.GET('/admin/personal', { params: { query: query as never } }))) as unknown as { data: Persona[]; meta: Meta & { total: number } };
    },
  });
  const nombreRol = (c: string) => roles.data?.find((r) => r.codigo === c)?.nombre ?? c;

  return (
    <>
      <Encabezado titulo="Personal y mensajeros" subtitulo="Datos laborales, zonas habituales, vehículo y desempeño. El alta y el acceso se manejan en Usuarios y roles." />
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_14rem_12rem]">
          <Campo etiqueta="Buscar" placeholder="Nombre, código interno o documento" value={filtro.q} onChange={(e) => setFiltro({ ...filtro, q: e.target.value })} />
          <Selector etiqueta="Rol" value={filtro.role} vacio="Todos" onChange={(e) => setFiltro({ ...filtro, role: e.target.value })} opciones={(roles.data ?? []).map((r) => ({ valor: r.codigo, texto: r.nombre }))} />
          <Selector
            etiqueta="Estado"
            value={filtro.estado_personal}
            vacio="Todos"
            onChange={(e) => setFiltro({ ...filtro, estado_personal: e.target.value })}
            opciones={(Object.keys(ESTADO) as Estado[]).map((k) => ({ valor: k, texto: ESTADO[k].texto }))}
          />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={q.data.data}
            clave={(p) => p.id}
            onFila={(p) => setAbierta(p.id)}
            vacio="No hay personal con esos filtros."
            columnas={[
              {
                titulo: 'Persona',
                celda: (p) => (
                  <div>
                    <b className="font-medium">{p.nombre}</b>
                    <small className="block text-tenue">{[p.codigo_interno, p.celular].filter(Boolean).join(' · ') || p.email}</small>
                  </div>
                ),
              },
              { titulo: 'Rol', celda: (p) => nombreRol(p.role) },
              { titulo: 'Sucursales', celda: (p) => (p.sucursales.length ? p.sucursales.map((s) => s.abreviatura).join(', ') : <span className="text-tenue">Todas</span>) },
              { titulo: 'Zonas', celda: (p) => (p.zonas.length ? p.zonas.map((z) => z.codigo).join(', ') : <span className="text-tenue">—</span>) },
              { titulo: 'Vehículo', celda: (p) => p.vehiculo_actual?.placa ?? <span className="text-tenue">—</span> },
              { titulo: 'Puntaje', celda: (p) => <Estrellas valor={p.puntaje} /> },
              {
                titulo: 'Estado',
                celda: (p) => (
                  <div className="flex flex-wrap gap-1">
                    <Insignia tono={ESTADO[p.estado_personal].tono}>{ESTADO[p.estado_personal].texto}</Insignia>
                    {!p.acceso_activo && <Insignia tono="rojo">Sin acceso</Insignia>}
                  </div>
                ),
              },
            ]}
          />
        )}
      </Panel>
      {abierta && q.data && <FichaPersona id={abierta} meta={q.data.meta} onCerrar={() => setAbierta(null)} />}
    </>
  );
}

function FichaPersona({ id, meta, onCerrar }: { id: number; meta: Meta; onCerrar: () => void }) {
  const [pestana, setPestana] = useState<'datos' | 'jornadas' | 'calificaciones'>('datos');
  const q = useQuery({
    queryKey: ['personal', 'ficha', id],
    queryFn: async () => (await datos(api.GET('/admin/personal/{persona}', { params: { path: { persona: id } as never } }))).data as unknown as Ficha,
  });

  return (
    <Modal abierto lateral titulo={q.data?.nombre ?? 'Ficha'} onCerrar={onCerrar}>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <>
          <div className="grid grid-cols-3 gap-3 text-center">
            <Dato titulo="Puntaje" valor={<Estrellas valor={q.data.puntaje} />} detalle={`${q.data.calificaciones_count} calificación(es)`} />
            <Dato titulo="Vehículo" valor={q.data.vehiculo_actual?.placa ?? '—'} />
            <Dato titulo="Jornadas" valor={String(q.data.jornadas.length)} detalle="últimas 30" />
          </div>
          <Pestanas
            actual={pestana}
            onCambiar={setPestana}
            pestanas={[
              { valor: 'datos', texto: 'Datos laborales' },
              { valor: 'jornadas', texto: 'Jornadas y vehículos' },
              { valor: 'calificaciones', texto: 'Calificaciones' },
            ]}
          />
          {pestana === 'datos' && <DatosLaborales key={JSON.stringify(q.data)} p={q.data} meta={meta} />}
          {pestana === 'jornadas' && <Jornadas f={q.data} />}
          {pestana === 'calificaciones' && <Calificaciones f={q.data} />}
        </>
      )}
    </Modal>
  );
}

function Dato({ titulo, valor, detalle }: { titulo: string; valor: React.ReactNode; detalle?: string }) {
  return (
    <div className="rounded-marca border border-borde px-3 py-2">
      <small className="block text-xs text-tenue">{titulo}</small>
      <b className="block text-lg">{valor}</b>
      {detalle && <small className="text-xs text-tenue">{detalle}</small>}
    </div>
  );
}

function DatosLaborales({ p, meta }: { p: Persona; meta: Meta }) {
  const zonas = useZonasReparto();
  const [v, setV] = useState({
    tipo_documento: p.tipo_documento ?? '',
    nro_documento: p.nro_documento ?? '',
    codigo_interno: p.codigo_interno ?? '',
    estado_personal: p.estado_personal,
    zona_ids: p.zonas.map((z) => z.id),
  });
  const g = useGuardar(
    () =>
      datos(
        api.PATCH('/admin/personal/{persona}', {
          params: { path: { persona: p.id } as never },
          body: { ...v, tipo_documento: v.tipo_documento || null, nro_documento: v.nro_documento || null, codigo_interno: v.codigo_interno || null } as never,
        }),
      ),
    { invalidar: [['personal']], exito: 'Datos guardados' },
  );

  return (
    <div className="space-y-4">
      <p className="text-sm text-tenue">
        {p.email}
        {p.celular ? ` · ${p.celular}` : ''} — el nombre, el rol, el celular y las sucursales se cambian en Usuarios y roles.
      </p>
      <Grilla>
        <Selector etiqueta="Tipo de documento" value={v.tipo_documento} vacio="—" onChange={(e) => setV({ ...v, tipo_documento: e.target.value })} opciones={meta.tipos_documento.map((t) => ({ valor: t.codigo, texto: t.descripcion }))} error={g.errores.tipo_documento} />
        <Campo etiqueta="Número de documento" value={v.nro_documento} onChange={(e) => setV({ ...v, nro_documento: e.target.value })} error={g.errores.nro_documento} />
        <Campo etiqueta="Código interno" value={v.codigo_interno} onChange={(e) => setV({ ...v, codigo_interno: e.target.value })} error={g.errores.codigo_interno} />
        <Selector etiqueta="Estado" value={v.estado_personal} onChange={(e) => setV({ ...v, estado_personal: e.target.value as Estado })} opciones={meta.estados.map((k) => ({ valor: k, texto: ESTADO[k]?.texto ?? k }))} error={g.errores.estado_personal} />
      </Grilla>
      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">Zonas habituales de reparto</legend>
        <small className="block text-xs text-tenue">La planificación de rutas le da prioridad en estas zonas.</small>
        <div className="flex flex-wrap gap-2">
          {(zonas.data ?? []).map((z) => {
            const marcada = v.zona_ids.includes(z.id);
            return (
              <label key={z.id} className={`cursor-pointer rounded-full border px-3 py-1 text-sm ${marcada ? 'border-marca bg-marca/10 text-marca-texto' : 'border-borde'}`}>
                <input type="checkbox" className="sr-only" checked={marcada} onChange={() => setV({ ...v, zona_ids: marcada ? v.zona_ids.filter((x) => x !== z.id) : [...v.zona_ids, z.id] })} />
                {z.codigo} · {z.nombre} <small className="text-tenue">({z.sucursal.abreviatura})</small>
              </label>
            );
          })}
          {zonas.data?.length === 0 && <span className="text-sm text-tenue">No hay zonas de reparto cargadas.</span>}
        </div>
      </fieldset>
      <div className="flex justify-end">
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          Guardar
        </Boton>
      </div>
    </div>
  );
}

function Jornadas({ f }: { f: Ficha }) {
  return (
    <div className="space-y-5">
      <section>
        <h3 className="mb-2 text-sm font-semibold">Últimas jornadas</h3>
        <Tabla
          filas={f.jornadas}
          clave={(j) => j.fecha + j.estado}
          vacio="Todavía no tiene jornadas."
          columnas={[
            { titulo: 'Fecha', celda: (j) => diaCorto(j.fecha) },
            { titulo: 'Vehículo', celda: (j) => j.vehiculo ?? '—' },
            {
              titulo: 'Entregas',
              celda: (j) => (
                <span>
                  {j.entregas}
                  {j.entregas_fallidas > 0 && <small className="ml-1 text-peligro">+{j.entregas_fallidas} fallidas</small>}
                </span>
              ),
            },
            { titulo: 'Km', celda: (j) => j.km ?? '—' },
            { titulo: 'Caja', celda: (j) => (j.diferencia_caja == null ? '—' : <span className={j.diferencia_caja < 0 ? 'text-peligro' : j.diferencia_caja > 0 ? 'text-exito' : ''}>{j.diferencia_caja === 0 ? 'Cuadró' : bs(j.diferencia_caja)}</span>) },
          ]}
        />
      </section>
      <section>
        <h3 className="mb-2 text-sm font-semibold">Vehículos asignados</h3>
        <Tabla
          filas={f.vehiculos}
          clave={(a) => a.placa + a.desde}
          vacio="Nunca tuvo vehículo asignado."
          columnas={[
            { titulo: 'Placa', celda: (a) => <b>{a.placa}</b> },
            { titulo: 'Tipo', celda: (a) => a.tipo },
            { titulo: 'Desde', celda: (a) => diaCorto(a.desde) },
            { titulo: 'Hasta', celda: (a) => (a.hasta ? diaCorto(a.hasta) : <Insignia tono="verde">Actual</Insignia>) },
          ]}
        />
      </section>
    </div>
  );
}

function Calificaciones({ f }: { f: Ficha }) {
  if (!f.calificaciones.length) return <p className="text-sm text-tenue">Todavía no tiene calificaciones.</p>;
  return (
    <ul className="divide-y divide-borde">
      {f.calificaciones.map((c, i) => (
        <li key={i} className="py-3">
          <div className="flex items-center justify-between">
            <span className="text-alerta" aria-label={`${c.estrellas} estrellas`}>
              {'★'.repeat(c.estrellas)}
              <span className="text-borde">{'★'.repeat(5 - c.estrellas)}</span>
            </span>
            <small className="text-tenue">
              {c.origen ? `${c.origen.toLowerCase()} · ` : ''}
              {c.fecha ? diaCorto(c.fecha) : ''}
            </small>
          </div>
          {c.comentario && <p className="mt-1 text-sm">{c.comentario}</p>}
        </li>
      ))}
    </ul>
  );
}
