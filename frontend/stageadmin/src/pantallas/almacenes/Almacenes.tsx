import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Zona = { id: number; almacen_id: number; codigo: string; nombre: string; tipo: string; sucursal_destino_id: number | null; activa: boolean; piezas: number; ubicaciones: number };
type Almacen = { id: number; nombre: string; tipo: string; sucursal_id: number; activo: boolean; piezas: number; ubicaciones: number; zonas: Zona[] };
type Nodo = { sucursal: { id: number; abreviatura: string; nombre: string }; piezas: number; almacenes: Almacen[] };
type Ubicacion = { id: number; codigo: string; tipo: string; descripcion: string | null; capacidad_piezas: number | null; piezas: number; ocupacion_pct: number | null; llena: boolean; activa: boolean };

const TIPOS_ALMACEN = ['GENERAL', 'VALORES', 'REFRIGERADO', 'DEVOLUCIONES', 'RETENIDOS'].map((t) => ({ valor: t, texto: t[0] + t.slice(1).toLowerCase() }));
const TIPOS_ZONA = ['GENERAL', 'EXPRESS', 'VALORES', 'REFRIGERADO', 'DESPACHO', 'REPARTO', 'DEVOLUCIONES', 'CUSTODIA'].map((t) => ({ valor: t, texto: t[0] + t.slice(1).toLowerCase() }));
const TIPOS_UBICACION = ['ESTANTE', 'RACK', 'PISO', 'JAULA', 'CAJA'].map((t) => ({ valor: t, texto: t[0] + t.slice(1).toLowerCase() }));

/** ADM-19 · Almacenes, zonas y ubicaciones. */
export function Almacenes() {
  const q = useQuery({ queryKey: ['almacenes'], queryFn: async () => (await datos(api.GET('/admin/almacenes'))).data as unknown as Nodo[] });
  const [almacen, setAlmacen] = useState<Partial<Almacen> | null>(null);
  const [zona, setZona] = useState<{ almacen: Almacen; zona: Partial<Zona> } | null>(null);
  const [abierta, setAbierta] = useState<Zona | null>(null);

  return (
    <>
      <Encabezado
        titulo="Almacenes y ubicaciones"
        subtitulo="Cada sucursal con sus almacenes, zonas y ubicaciones (estantes, racks, jaulas)."
        accion={
          <Boton icono="add" onClick={() => setAlmacen({ tipo: 'GENERAL', activo: true })}>
            Nuevo almacén
          </Boton>
        }
      />
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && !q.data.length && (
        <Panel>
          <Vacio icono="shelves" texto="Todavía no hay almacenes. Creá el primero." />
        </Panel>
      )}
      <div className="space-y-5">
        {q.data?.map((n) => (
          <Panel key={n.sucursal.id} titulo={`${n.sucursal.abreviatura} · ${n.sucursal.nombre}`} subtitulo={`${n.piezas.toLocaleString('es-BO')} piezas en almacén`}>
            <div className="space-y-4">
              {n.almacenes.map((a) => (
                <div key={a.id} className="rounded-marca border border-borde">
                  <div className="flex flex-wrap items-center gap-3 border-b border-borde bg-fondo/60 px-4 py-3">
                    <Icono nombre="warehouse" className="text-xl text-tenue" />
                    <b>{a.nombre}</b>
                    <Insignia>{a.tipo}</Insignia>
                    {!a.activo && <Insignia tono="rojo">Inactivo</Insignia>}
                    <span className="text-sm text-tenue">
                      {a.piezas} piezas · {a.ubicaciones} ubicaciones
                    </span>
                    <span className="ml-auto flex gap-2">
                      <Boton variante="fantasma" icono="edit" onClick={() => setAlmacen(a)}>
                        Editar
                      </Boton>
                      <Boton variante="secundario" icono="add" onClick={() => setZona({ almacen: a, zona: { tipo: 'GENERAL', activa: true } })}>
                        Zona
                      </Boton>
                    </span>
                  </div>
                  {a.zonas.length ? (
                    <div className="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4">
                      {a.zonas.map((z) => (
                        <button key={z.id} onClick={() => setAbierta(z)} className="rounded-marca border border-borde p-3 text-left hover:border-marca hover:bg-marca/5">
                          <div className="flex items-center gap-2">
                            <b className="text-lg">{z.codigo}</b>
                            <span className="truncate text-sm">{z.nombre}</span>
                            {!z.activa && <Insignia tono="rojo">Inactiva</Insignia>}
                          </div>
                          <p className="mt-1 text-xs text-tenue">
                            {z.tipo} · {z.ubicaciones} ubicaciones · {z.piezas} piezas
                          </p>
                        </button>
                      ))}
                    </div>
                  ) : (
                    <p className="px-4 py-3 text-sm text-tenue">Sin zonas.</p>
                  )}
                </div>
              ))}
            </div>
          </Panel>
        ))}
      </div>
      {almacen && <FormAlmacen a={almacen} onCerrar={() => setAlmacen(null)} />}
      {zona && <FormZona almacen={zona.almacen} z={zona.zona} onCerrar={() => setZona(null)} />}
      {abierta && (
        <ZonaDetalle
          z={abierta}
          onEditar={() => {
            const a = q.data?.flatMap((n) => n.almacenes).find((x) => x.id === abierta.almacen_id);
            if (a) setZona({ almacen: a, zona: abierta });
          }}
          onCerrar={() => setAbierta(null)}
        />
      )}
    </>
  );
}

function FormAlmacen({ a, onCerrar }: { a: Partial<Almacen>; onCerrar: () => void }) {
  const sucursales = useSucursales();
  const [f, setF] = useState({ nombre: a.nombre ?? '', tipo: a.tipo ?? 'GENERAL', sucursal_id: a.sucursal_id ? String(a.sucursal_id) : '', activo: a.activo ?? true });
  const g = useGuardar(
    (body: Record<string, unknown>) =>
      a.id ? datos(api.PATCH('/admin/almacenes/{almacen}', { params: { path: { almacen: String(a.id) } }, body: body as never })) : datos(api.POST('/admin/almacenes', { body: body as never })),
    { invalidar: [['almacenes']], exito: 'Almacén guardado', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo={a.id ? `Editar ${a.nombre}` : 'Nuevo almacén'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate({ ...f, sucursal_id: Number(f.sucursal_id) })}>
          Guardar
        </Boton>
      }
    >
      <Campo etiqueta="Nombre *" name="nombre" value={f.nombre} onChange={(e) => setF({ ...f, nombre: e.target.value })} error={g.errores.nombre} />
      <Grilla>
        <Selector
          etiqueta="Sucursal *"
          name="sucursal_id"
          value={f.sucursal_id}
          vacio="Elegí"
          onChange={(e) => setF({ ...f, sucursal_id: e.target.value })}
          opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))}
          error={g.errores.sucursal_id}
        />
        <Selector etiqueta="Tipo" name="tipo" value={f.tipo} onChange={(e) => setF({ ...f, tipo: e.target.value })} opciones={TIPOS_ALMACEN} error={g.errores.tipo} />
      </Grilla>
      <Interruptor etiqueta="Activo" checked={f.activo} onChange={(v) => setF({ ...f, activo: v })} />
    </Modal>
  );
}

function FormZona({ almacen, z, onCerrar }: { almacen: Almacen; z: Partial<Zona>; onCerrar: () => void }) {
  const sucursales = useSucursales();
  const [f, setF] = useState({ codigo: z.codigo ?? '', nombre: z.nombre ?? '', tipo: z.tipo ?? 'GENERAL', sucursal_destino_id: z.sucursal_destino_id ? String(z.sucursal_destino_id) : '', activa: z.activa ?? true });
  const g = useGuardar(
    (body: Record<string, unknown>) =>
      z.id
        ? datos(api.PATCH('/admin/almacenes/{almacen}/zonas/{zona}', { params: { path: { almacen: almacen.id, zona: String(z.id) } }, body: body as never }))
        : datos(api.POST('/admin/almacenes/{almacen}/zonas', { params: { path: { almacen: almacen.id } }, body: body as never })),
    { invalidar: [['almacenes']], exito: 'Zona guardada', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo={z.id ? `Zona ${z.codigo}` : `Nueva zona en ${almacen.nombre}`}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate({ ...f, sucursal_destino_id: f.sucursal_destino_id ? Number(f.sucursal_destino_id) : null })}>
          Guardar
        </Boton>
      }
    >
      <Grilla>
        <Campo etiqueta="Código *" name="codigo" placeholder="A" value={f.codigo} onChange={(e) => setF({ ...f, codigo: e.target.value.toUpperCase() })} error={g.errores.codigo} />
        <Campo etiqueta="Nombre *" name="nombre" value={f.nombre} onChange={(e) => setF({ ...f, nombre: e.target.value })} error={g.errores.nombre} />
        <Selector etiqueta="Tipo" name="tipo" value={f.tipo} onChange={(e) => setF({ ...f, tipo: e.target.value })} opciones={TIPOS_ZONA} error={g.errores.tipo} />
        <Selector
          etiqueta="Destino (zonas de despacho)"
          name="sucursal_destino_id"
          value={f.sucursal_destino_id}
          vacio="Sin destino"
          onChange={(e) => setF({ ...f, sucursal_destino_id: e.target.value })}
          opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))}
          error={g.errores.sucursal_destino_id}
        />
      </Grilla>
      <Interruptor etiqueta="Activa" checked={f.activa} onChange={(v) => setF({ ...f, activa: v })} />
    </Modal>
  );
}

function ZonaDetalle({ z, onCerrar, onEditar }: { z: Zona; onCerrar: () => void; onEditar: () => void }) {
  const avisar = useAviso();
  const q = useQuery({ queryKey: ['ubicaciones', z.id], queryFn: async () => (await datos(api.GET('/admin/zonas/{zona}/ubicaciones', { params: { path: { zona: z.id } } }))).data as unknown as Ubicacion[] });
  const [vista, setVista] = useState<'plano' | 'tabla'>('plano');
  const [generar, setGenerar] = useState(false);
  const [ubicacion, setUbicacion] = useState<Partial<Ubicacion> | null>(null);
  const [imprimiendo, setImprimiendo] = useState(false);

  const etiquetas = async () => {
    setImprimiendo(true);
    try {
      await descargar(`/admin/zonas/${z.id}/etiquetas`, `ubicaciones-${z.codigo}.pdf`);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setImprimiendo(false);
    }
  };

  return (
    <Modal abierto lateral titulo={`Zona ${z.codigo} · ${z.nombre}`} onCerrar={onCerrar}>
      <div className="flex flex-wrap gap-2">
        <Boton variante="secundario" icono="edit" onClick={onEditar}>
          Editar zona
        </Boton>
        <Boton variante="secundario" icono="grid_on" onClick={() => setGenerar(true)}>
          Generar ubicaciones
        </Boton>
        <Boton variante="secundario" icono="add" onClick={() => setUbicacion({ tipo: 'ESTANTE', activa: true })}>
          Ubicación
        </Boton>
        <Boton variante="secundario" icono="print" cargando={imprimiendo} onClick={etiquetas}>
          Etiquetas QR
        </Boton>
      </div>
      <div className="flex gap-1 text-sm">
        {(['plano', 'tabla'] as const).map((v) => (
          <button key={v} onClick={() => setVista(v)} className={`rounded-marca px-3 py-1 ${vista === v ? 'bg-marca/10 font-semibold text-marca-texto' : 'text-tenue'}`}>
            {v === 'plano' ? 'Vista plano' : 'Tabla'}
          </button>
        ))}
      </div>
      {q.isPending && <Cargando />}
      {q.data &&
        (vista === 'plano' ? (
          q.data.length ? (
            <div className="grid grid-cols-[repeat(auto-fill,minmax(84px,1fr))] gap-2">
              {q.data.map((u) => (
                <button
                  key={u.id}
                  onClick={() => setUbicacion(u)}
                  title={`${u.codigo}: ${u.piezas} piezas${u.capacidad_piezas ? ` de ${u.capacidad_piezas}` : ''}`}
                  className={`rounded-marca border p-2 text-left text-xs ${!u.activa ? 'border-borde bg-fondo text-tenue' : u.llena ? 'border-peligro/40 bg-peligro/10' : u.piezas ? 'border-marca/40 bg-marca/10' : 'border-borde'}`}
                >
                  <b className="block">{u.codigo}</b>
                  {u.piezas} {u.ocupacion_pct != null && `· ${Math.round(u.ocupacion_pct)}%`}
                </button>
              ))}
            </div>
          ) : (
            <Vacio texto="Sin ubicaciones: usá “Generar ubicaciones”." />
          )
        ) : (
          <Tabla
            filas={q.data}
            clave={(u) => u.id}
            onFila={setUbicacion}
            columnas={[
              { titulo: 'Código', celda: (u) => <b>{u.codigo}</b> },
              { titulo: 'Tipo', celda: (u) => u.tipo },
              { titulo: 'Piezas', celda: (u) => `${u.piezas}${u.capacidad_piezas ? ` / ${u.capacidad_piezas}` : ''}` },
              { titulo: 'Estado', celda: (u) => (!u.activa ? <Insignia>Inactiva</Insignia> : u.llena ? <Insignia tono="rojo">Llena</Insignia> : <Insignia tono="verde">Disponible</Insignia>) },
            ]}
          />
        ))}
      {generar && <Generar zona={z} onCerrar={() => setGenerar(false)} />}
      {ubicacion && <FormUbicacion zona={z} u={ubicacion} onCerrar={() => setUbicacion(null)} />}
    </Modal>
  );
}

function Generar({ zona, onCerrar }: { zona: Zona; onCerrar: () => void }) {
  const [f, setF] = useState({ filas: 10, niveles: 4, desde_fila: 1, tipo: 'ESTANTE', capacidad_piezas: '' });
  const g = useGuardar((body: Record<string, unknown>) => datos(api.POST('/admin/zonas/{zona}/ubicaciones/generar', { params: { path: { zona: zona.id } }, body: body as never })), {
    invalidar: [['ubicaciones', zona.id], ['almacenes']],
    exito: (r) => `Creadas ${r.data.creadas}${r.data.ya_existian ? ` (ya existían ${r.data.ya_existian})` : ''}`,
    alTerminar: onCerrar,
  });
  const ultimo = `${zona.codigo}-${String(f.desde_fila + f.filas - 1).padStart(2, '0')}-${f.niveles}`;
  return (
    <Modal
      abierto
      titulo="Generar ubicaciones"
      onCerrar={onCerrar}
      pie={
        <Boton icono="grid_on" cargando={g.isPending} onClick={() => g.mutate({ ...f, capacidad_piezas: f.capacidad_piezas ? Number(f.capacidad_piezas) : null })}>
          Generar
        </Boton>
      }
    >
      <Grilla>
        <Campo etiqueta="Filas" type="number" min={1} value={f.filas} onChange={(e) => setF({ ...f, filas: Number(e.target.value) })} error={g.errores.filas} />
        <Campo etiqueta="Niveles por fila" type="number" min={1} value={f.niveles} onChange={(e) => setF({ ...f, niveles: Number(e.target.value) })} error={g.errores.niveles} />
        <Campo etiqueta="Desde la fila" type="number" min={1} value={f.desde_fila} onChange={(e) => setF({ ...f, desde_fila: Number(e.target.value) })} error={g.errores.desde_fila} />
        <Selector etiqueta="Tipo" value={f.tipo} onChange={(e) => setF({ ...f, tipo: e.target.value })} opciones={TIPOS_UBICACION} />
        <Campo etiqueta="Capacidad (piezas, opcional)" type="number" min={1} value={f.capacidad_piezas} onChange={(e) => setF({ ...f, capacidad_piezas: e.target.value })} error={g.errores.capacidad_piezas} />
      </Grilla>
      <p className="text-sm text-tenue">
        Se crean de {zona.codigo}-{String(f.desde_fila).padStart(2, '0')}-1 a {ultimo}. Las que ya existen se saltan.
      </p>
    </Modal>
  );
}

function FormUbicacion({ zona, u, onCerrar }: { zona: Zona; u: Partial<Ubicacion>; onCerrar: () => void }) {
  const [f, setF] = useState({ codigo: u.codigo ?? '', tipo: u.tipo ?? 'ESTANTE', descripcion: u.descripcion ?? '', capacidad_piezas: u.capacidad_piezas ? String(u.capacidad_piezas) : '', activa: u.activa ?? true });
  const g = useGuardar(
    (body: Record<string, unknown>) =>
      u.id
        ? datos(api.PATCH('/admin/zonas/{zona}/ubicaciones/{ubicacion}', { params: { path: { zona: zona.id, ubicacion: String(u.id) } }, body: body as never }))
        : datos(api.POST('/admin/zonas/{zona}/ubicaciones', { params: { path: { zona: zona.id } }, body: body as never })),
    { invalidar: [['ubicaciones', zona.id], ['almacenes']], exito: 'Ubicación guardada', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo={u.id ? `Ubicación ${u.codigo}` : 'Nueva ubicación'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate({ ...f, descripcion: f.descripcion || null, capacidad_piezas: f.capacidad_piezas ? Number(f.capacidad_piezas) : null })}>
          Guardar
        </Boton>
      }
    >
      {u.id != null && <p className="text-sm text-tenue">{u.piezas} piezas ahora.</p>}
      <Grilla>
        <Campo etiqueta="Código *" value={f.codigo} placeholder={`${zona.codigo}-01-1`} onChange={(e) => setF({ ...f, codigo: e.target.value.toUpperCase() })} error={g.errores.codigo} />
        <Selector etiqueta="Tipo" value={f.tipo} onChange={(e) => setF({ ...f, tipo: e.target.value })} opciones={TIPOS_UBICACION} />
        <Campo etiqueta="Capacidad (piezas)" type="number" min={1} value={f.capacidad_piezas} onChange={(e) => setF({ ...f, capacidad_piezas: e.target.value })} error={g.errores.capacidad_piezas} />
        <Campo etiqueta="Descripción" value={f.descripcion} onChange={(e) => setF({ ...f, descripcion: e.target.value })} />
      </Grilla>
      <Interruptor etiqueta="Activa" checked={f.activa} onChange={(v) => setF({ ...f, activa: v })} />
    </Modal>
  );
}
