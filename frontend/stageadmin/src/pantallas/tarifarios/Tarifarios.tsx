import { useState } from 'react';
import { Link, Route, Routes, useNavigate, useParams } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useCatalogos, useServicios, type Ciudad } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { UltimoCambio, type Cambio } from '@comun/ui/UltimoCambio';
import { EditorFilas, type ColumnaFila, type Fila } from './EditorFilas';

type Cabecera = {
  id: number;
  nombre: string;
  servicio: { id: number; codigo: string; nombre: string } | null;
  tipo_cliente: { id: number; descripcion: string } | null;
  metodo: 'MATRIZ' | 'DISTANCIA';
  moneda: string;
  vigente_desde: string;
  vigente_hasta: string | null;
  activo: boolean;
  vigente: boolean;
  rangos_count: number;
  tramos_count: number;
};
type Detalle = Cabecera & {
  rutas?: { origen_id: number; destino_id: number; rangos: number; desde: number }[];
  tramos?: Fila[];
  huecos?: string[];
  ultimo_cambio: Cambio;
};

const METODO = { MATRIZ: 'Por ruta (origen → destino)', DISTANCIA: 'Por distancia (km)' };

/** ADM-08 Tarifarios: lista y editor de precios (matriz de rutas o tramos de km). */
export function Tarifarios() {
  return (
    <Routes>
      <Route index element={<ListaTarifarios />} />
      <Route path=":id" element={<EditorTarifario />} />
    </Routes>
  );
}

const estado = (t: Cabecera) =>
  !t.activo ? <Insignia tono="gris">Inactivo</Insignia> : t.vigente ? <Insignia tono="verde">Vigente</Insignia> : <Insignia tono="amarillo">{new Date(`${t.vigente_desde}T12:00`) > new Date() ? 'Programado' : 'Vencido'}</Insignia>;

function ListaTarifarios() {
  const navegar = useNavigate();
  const servicios = useServicios();
  const [filtro, setFiltro] = useState({ servicio_id: '', vigente: '' });
  const [nuevo, setNuevo] = useState(false);
  const q = useQuery({
    queryKey: ['tarifarios', filtro],
    queryFn: async () => {
      const query = Object.fromEntries(Object.entries(filtro).filter(([, v]) => v));
      return (await datos(api.GET('/admin/tarifarios', { params: { query: query as never } }))).data as unknown as Cabecera[];
    },
  });

  return (
    <>
      <Encabezado
        titulo="Tarifarios"
        subtitulo="Precios de flete por servicio: por ruta y peso, o por distancia. Uno vigente por servicio y tipo de cliente."
        accion={
          <Boton icono="add" onClick={() => setNuevo(true)}>
            Nuevo tarifario
          </Boton>
        }
      />
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-[16rem_12rem]">
          <Selector etiqueta="Servicio" value={filtro.servicio_id} vacio="Todos" onChange={(e) => setFiltro({ ...filtro, servicio_id: e.target.value })} opciones={(servicios.data ?? []).map((s) => ({ valor: s.id, texto: s.nombre }))} />
          <Selector
            etiqueta="Vigencia"
            value={filtro.vigente}
            vacio="Todos"
            onChange={(e) => setFiltro({ ...filtro, vigente: e.target.value })}
            opciones={[
              { valor: '1', texto: 'Vigentes hoy' },
              { valor: '0', texto: 'No vigentes' },
            ]}
          />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={q.data}
            clave={(t) => t.id}
            onFila={(t) => navegar(String(t.id))}
            vacio="No hay tarifarios con esos filtros."
            columnas={[
              { titulo: 'Tarifario', celda: (t) => <b>{t.nombre}</b> },
              { titulo: 'Servicio', celda: (t) => t.servicio?.nombre ?? '—' },
              { titulo: 'Tipo de cliente', celda: (t) => t.tipo_cliente?.descripcion ?? <span className="text-tenue">Todos</span> },
              { titulo: 'Método', celda: (t) => (t.metodo === 'MATRIZ' ? 'Por ruta' : 'Por distancia') },
              { titulo: 'Vigencia', celda: (t) => `${diaCorto(t.vigente_desde)} → ${t.vigente_hasta ? diaCorto(t.vigente_hasta) : 'sin fin'}` },
              { titulo: 'Precios', className: 'text-right', celda: (t) => (t.metodo === 'MATRIZ' ? `${t.rangos_count} rangos` : `${t.tramos_count} tramos`) },
              { titulo: 'Estado', celda: estado },
            ]}
          />
        )}
      </Panel>
      {nuevo && (
        <Modal abierto titulo="Nuevo tarifario" onCerrar={() => setNuevo(false)}>
          <FormCabecera onGuardado={(id) => navegar(String(id))} />
        </Modal>
      )}
    </>
  );
}

function FormCabecera({ t, onGuardado }: { t?: Detalle; onGuardado?: (id: number) => void }) {
  const servicios = useServicios();
  const cat = useCatalogos();
  const [f, setF] = useState({
    nombre: t?.nombre ?? '',
    servicio_id: t?.servicio ? String(t.servicio.id) : '',
    tipo_cliente_id: t?.tipo_cliente ? String(t.tipo_cliente.id) : '',
    metodo: t?.metodo ?? 'MATRIZ',
    vigente_desde: t?.vigente_desde ?? new Date().toLocaleDateString('en-CA', { timeZone: 'America/La_Paz' }),
    vigente_hasta: t?.vigente_hasta ?? '',
    activo: t?.activo ?? true,
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const g = useGuardar(
    async () => {
      const body = { ...f, servicio_id: Number(f.servicio_id) || null, tipo_cliente_id: Number(f.tipo_cliente_id) || null, vigente_hasta: f.vigente_hasta || null };
      const r = t ? api.PATCH('/admin/tarifarios/{tarifario}', { params: { path: { tarifario: t.id } as never }, body: body as never }) : api.POST('/admin/tarifarios', { body: body as never });
      return (await datos(r)) as unknown as { data: Detalle };
    },
    { invalidar: [['tarifarios']], exito: t ? 'Tarifario guardado' : 'Tarifario creado', alTerminar: (r) => onGuardado?.(r.data.id) },
  );
  const e = g.errores;
  const conPrecios = !!t && (t.rangos_count > 0 || t.tramos_count > 0);
  return (
    <div className="space-y-4">
      <Grilla>
        <Campo etiqueta="Nombre *" placeholder="Nacional 2027" value={f.nombre} onChange={set('nombre')} error={e.nombre} />
        <Selector etiqueta="Servicio *" value={f.servicio_id} vacio="Elegí" onChange={set('servicio_id')} opciones={(servicios.data ?? []).map((s) => ({ valor: s.id, texto: s.nombre }))} error={e.servicio_id} />
        <Selector etiqueta="Tipo de cliente" value={f.tipo_cliente_id} vacio="Todos (tarifa general)" onChange={set('tipo_cliente_id')} opciones={(cat.data?.tipos_cliente ?? []).map((c) => ({ valor: c.id, texto: c.descripcion }))} error={e.tipo_cliente_id} />
        <Selector etiqueta="Método *" value={f.metodo} disabled={conPrecios} onChange={set('metodo')} opciones={Object.entries(METODO).map(([valor, texto]) => ({ valor, texto }))} error={e.metodo} />
        <Campo etiqueta="Vigente desde *" type="date" value={f.vigente_desde} onChange={set('vigente_desde')} error={e.vigente_desde} />
        <Campo etiqueta="Vigente hasta" type="date" value={f.vigente_hasta} onChange={set('vigente_hasta')} error={e.vigente_hasta} ayuda="Vacío = sin fecha de fin." />
      </Grilla>
      {conPrecios && <p className="text-xs text-tenue">El método no se cambia con precios cargados: para otro método, creá otro tarifario.</p>}
      {t && <Interruptor etiqueta="Activo" checked={f.activo} onChange={(activo) => setF({ ...f, activo })} />}
      <div className="flex justify-end">
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {t ? 'Guardar' : 'Crear y cargar precios'}
        </Boton>
      </div>
    </div>
  );
}

function EditorTarifario() {
  const id = Number(useParams().id);
  const cat = useCatalogos();
  const [ruta, setRuta] = useState<{ origen: Ciudad; destino: Ciudad } | null>(null);
  const q = useQuery({
    queryKey: ['tarifarios', 'detalle', id],
    queryFn: async () => (await datos(api.GET('/admin/tarifarios/{tarifario}', { params: { path: { tarifario: id } as never } }))).data as unknown as Detalle,
  });
  const t = q.data;

  return (
    <>
      <Link to=".." relative="path" className="mb-3 inline-flex items-center gap-1 text-sm text-tenue hover:text-tinta">
        <Icono nombre="arrow_back" /> Tarifarios
      </Link>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {t && (
        <>
          <Encabezado titulo={t.nombre} subtitulo={`${t.servicio?.nombre ?? ''} · ${METODO[t.metodo]}${t.tipo_cliente ? ` · ${t.tipo_cliente.descripcion}` : ''}`} accion={estado(t)} />
          <div className="grid gap-5 xl:grid-cols-[1fr_22rem]">
            <div className="min-w-0 space-y-5">
              {t.metodo === 'MATRIZ' ? (
                <Panel titulo="Precios por ruta" subtitulo="Cada celda es una ruta origen → destino. Tocá una para cargar sus rangos de peso.">
                  {cat.data ? <Matriz t={t} ciudades={cat.data.ciudades} onElegir={(origen, destino) => setRuta({ origen, destino })} /> : <Cargando />}
                </Panel>
              ) : (
                <Panel titulo="Tramos de distancia" subtitulo="Precio = base + km × por km + kg × por kg (con el peso mínimo del tramo).">
                  <EditorTramos key={JSON.stringify(t.tramos)} t={t} />
                </Panel>
              )}
            </div>
            <div className="space-y-5">
              <Simulador t={t} ciudades={cat.data?.ciudades ?? []} />
              <Panel titulo="Datos del tarifario">
                <FormCabecera key={JSON.stringify(t)} t={t} />
                <div className="mt-3">
                  <UltimoCambio cambio={t.ultimo_cambio} />
                </div>
              </Panel>
            </div>
          </div>
          {ruta && <EditorRuta t={t} origen={ruta.origen} destino={ruta.destino} onCerrar={() => setRuta(null)} />}
        </>
      )}
    </>
  );
}

function Matriz({ t, ciudades, onElegir }: { t: Detalle; ciudades: Ciudad[]; onElegir: (o: Ciudad, d: Ciudad) => void }) {
  const precios = new Map((t.rutas ?? []).map((r) => [`${r.origen_id}-${r.destino_id}`, r]));
  return (
    <div className="overflow-x-auto">
      <table className="w-full border-collapse text-sm">
        <thead>
          <tr>
            <th className="sticky left-0 bg-superficie p-2 text-left text-xs font-medium text-tenue">Origen ↓ / Destino →</th>
            {ciudades.map((d) => (
              <th key={d.id} className="p-2 text-center text-xs font-semibold" title={d.nombre}>
                {d.codigo}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {ciudades.map((o) => (
            <tr key={o.id}>
              <th className="sticky left-0 bg-superficie p-2 text-left font-semibold whitespace-nowrap">{o.nombre}</th>
              {ciudades.map((d) => {
                const r = precios.get(`${o.id}-${d.id}`);
                return (
                  <td key={d.id} className="border border-borde p-0">
                    <button
                      onClick={() => onElegir(o, d)}
                      aria-label={`${o.nombre} → ${d.nombre}`}
                      className={`block min-h-12 w-full min-w-20 px-2 py-1 text-center hover:bg-marca/10 ${r ? 'bg-exito/5' : o.id === d.id ? 'bg-fondo' : ''}`}
                    >
                      {r ? (
                        <>
                          <b className="block">{bs(r.desde, 0)}</b>
                          <small className="text-tenue">{r.rangos === 1 ? '1 rango' : `${r.rangos} rangos`}</small>
                        </>
                      ) : (
                        <span className="text-tenue">—</span>
                      )}
                    </button>
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-2 text-xs text-tenue">El monto es el precio base más bajo de la ruta. La diagonal es el envío dentro de la misma ciudad.</p>
    </div>
  );
}

const COLUMNAS_RUTA: ColumnaFila[] = [
  { campo: 'desde', titulo: 'Desde (kg)' },
  { campo: 'hasta', titulo: 'Hasta (kg)', opcional: true, ayuda: 'Vacío = sin tope' },
  { campo: 'base', titulo: 'Precio base (Bs)' },
  { campo: 'adicional', titulo: 'Por kg adicional (Bs)' },
];

type Ruta = { origen_id: number; destino_id: number; ruta: string; filas: Fila[]; huecos: string[] };

function EditorRuta({ t, origen, destino, onCerrar }: { t: Detalle; origen: Ciudad; destino: Ciudad; onCerrar: () => void }) {
  const ruta = { tarifario: t.id, origen: origen.id, destino: destino.id };
  const [alcance, setAlcance] = useState('inversa');
  const q = useQuery({
    queryKey: ['tarifarios', 'ruta', ruta],
    queryFn: async () => (await datos(api.GET('/admin/tarifarios/{tarifario}/rutas/{origen}/{destino}', { params: { path: ruta as never } }))).data as unknown as Ruta,
  });
  const invalidar = [['tarifarios']];
  const guardar = useGuardar((filas: Fila[]) => datos(api.PUT('/admin/tarifarios/{tarifario}/rutas/{origen}/{destino}', { params: { path: ruta as never }, body: { filas } as never })), { invalidar, exito: 'Precios de la ruta guardados' });
  const vaciar = useGuardar(() => datos(api.DELETE('/admin/tarifarios/{tarifario}/rutas/{origen}/{destino}', { params: { path: ruta as never } })), { invalidar, exito: 'Ruta vaciada' });
  const copiar = useGuardar(
    async () => (await datos(api.POST('/admin/tarifarios/{tarifario}/rutas/{origen}/{destino}/copiar', { params: { path: ruta as never }, body: { alcance } as never }))) as unknown as { data: { rutas_actualizadas: number } },
    { invalidar, exito: (r) => `Copiado a ${r.data.rutas_actualizadas} ruta(s)` },
  );

  return (
    <Modal abierto lateral ancho="max-w-3xl" titulo={`${origen.nombre} → ${destino.nombre}`} onCerrar={onCerrar}>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <>
          <EditorFilas
            key={JSON.stringify(q.data.filas)}
            filas={q.data.filas}
            columnas={COLUMNAS_RUTA}
            nueva={(ultima) => ({ desde: ultima?.hasta ?? 0, hasta: null, base: ultima?.base ?? 0, adicional: ultima?.adicional ?? 0 })}
            errores={guardar.errores}
            guardando={guardar.isPending}
            onGuardar={(filas) => guardar.mutate(filas)}
          />
          {q.data.huecos.map((h) => (
            <Aviso key={h} tono="alerta">
              {h}
            </Aviso>
          ))}
          {q.data.filas.length > 0 && (
            <Panel titulo="Copiar estos precios" subtitulo="Reemplaza los rangos de las rutas elegidas.">
              <div className="flex flex-wrap items-end gap-3">
                <div className="min-w-64 flex-1">
                  <Selector
                    etiqueta="A qué rutas"
                    value={alcance}
                    onChange={(e) => setAlcance(e.target.value)}
                    opciones={[
                      { valor: 'inversa', texto: `La inversa (${destino.nombre} → ${origen.nombre})` },
                      { valor: 'fila', texto: `Todas las que salen de ${origen.nombre}` },
                      { valor: 'vacias', texto: 'Todas las rutas sin precio' },
                      { valor: 'todas', texto: 'Todas las rutas (pisa las cargadas)' },
                    ]}
                    error={copiar.errores.alcance ?? copiar.errores.ruta}
                  />
                </div>
                <Boton variante="secundario" icono="content_copy" cargando={copiar.isPending} onClick={() => copiar.mutate(undefined)}>
                  Copiar
                </Boton>
                <Boton variante="fantasma" icono="delete" cargando={vaciar.isPending} onClick={() => vaciar.mutate(undefined)}>
                  Vaciar ruta
                </Boton>
              </div>
            </Panel>
          )}
        </>
      )}
    </Modal>
  );
}

const COLUMNAS_TRAMO: ColumnaFila[] = [
  { campo: 'desde', titulo: 'Desde (km)' },
  { campo: 'hasta', titulo: 'Hasta (km)', opcional: true, ayuda: 'Vacío = sin tope' },
  { campo: 'base', titulo: 'Base (Bs)' },
  { campo: 'por_km', titulo: 'Por km (Bs)' },
  { campo: 'por_kg', titulo: 'Por kg (Bs)' },
  { campo: 'peso_minimo', titulo: 'Peso mínimo (kg)' },
];

function EditorTramos({ t }: { t: Detalle }) {
  const g = useGuardar((filas: Fila[]) => datos(api.PUT('/admin/tarifarios/{tarifario}/tramos', { params: { path: { tarifario: t.id } as never }, body: { filas } as never })), { invalidar: [['tarifarios']], exito: 'Tramos guardados' });
  return (
    <>
      <EditorFilas
        filas={t.tramos ?? []}
        columnas={COLUMNAS_TRAMO}
        nueva={(u) => ({ desde: u?.hasta ?? 0, hasta: null, base: u?.base ?? 0, por_km: u?.por_km ?? 0, por_kg: u?.por_kg ?? 0, peso_minimo: u?.peso_minimo ?? 0 })}
        errores={g.errores}
        guardando={g.isPending}
        onGuardar={(filas) => g.mutate(filas)}
      />
      {(t.huecos ?? []).map((h) => (
        <div key={h} className="mt-3">
          <Aviso tono="alerta">{h}</Aviso>
        </div>
      ))}
    </>
  );
}

function Simulador({ t, ciudades }: { t: Detalle; ciudades: Ciudad[] }) {
  const [f, setF] = useState({ origen_id: '', destino_id: '', km: '', peso: '' });
  const n = (s: string) => Number(s.replace(',', '.'));
  const g = useGuardar(
    async () =>
      (await datos(
        api.POST('/admin/tarifarios/{tarifario}/simular', {
          params: { path: { tarifario: t.id } as never },
          body: (t.metodo === 'MATRIZ' ? { origen_id: Number(f.origen_id), destino_id: Number(f.destino_id), peso: n(f.peso) } : { km: n(f.km), peso: n(f.peso) }) as never,
        }),
      )) as unknown as { data: { flete: number | null; sin_precio: boolean; detalle: string } },
  );
  const r = g.data?.data;
  const opciones = ciudades.map((c) => ({ valor: c.id, texto: c.nombre }));
  return (
    <Panel titulo="Simular un envío" subtitulo="El mismo cálculo del cotizador, sin recargos.">
      <div className="space-y-3">
        {t.metodo === 'MATRIZ' ? (
          <Grilla>
            <Selector etiqueta="Origen" value={f.origen_id} vacio="Elegí" onChange={(e) => setF({ ...f, origen_id: e.target.value })} opciones={opciones} error={g.errores.origen_id} />
            <Selector etiqueta="Destino" value={f.destino_id} vacio="Elegí" onChange={(e) => setF({ ...f, destino_id: e.target.value })} opciones={opciones} error={g.errores.destino_id} />
          </Grilla>
        ) : (
          <Campo etiqueta="Distancia (km)" inputMode="decimal" value={f.km} onChange={(e) => setF({ ...f, km: e.target.value })} error={g.errores.km} />
        )}
        <Campo etiqueta="Peso (kg)" inputMode="decimal" value={f.peso} onChange={(e) => setF({ ...f, peso: e.target.value })} error={g.errores.peso} />
        <Boton variante="secundario" icono="calculate" className="w-full" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          Calcular flete
        </Boton>
        {r && (
          <div className="rounded-marca bg-fondo p-3 text-center" role="status">
            {r.sin_precio ? <span className="text-peligro">Sin precio para {r.detalle}</span> : <b className="text-2xl">{bs(r.flete)}</b>}
            <small className="block text-tenue">{r.detalle}</small>
          </div>
        )}
      </div>
    </Panel>
  );
}
