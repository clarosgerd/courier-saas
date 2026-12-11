import { useMemo, useState } from 'react';
import { api, datos } from '@/api/cliente';
import { useCiudades, useSucursales, type Sucursal } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { MapaPunto } from '@comun/ui/Mapa';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';

const TIPOS = [
  { valor: 'OFICINA', texto: 'Oficina' },
  { valor: 'HUB', texto: 'Hub' },
  { valor: 'ALMACEN', texto: 'Almacén' },
  { valor: 'AEROPUERTO', texto: 'Aeropuerto' },
  { valor: 'AGENCIA', texto: 'Agencia' },
];
const NOMBRE_TIPO: Record<string, string> = Object.fromEntries([...TIPOS, { valor: 'WAREHOUSE', texto: 'Warehouse (Miami)' }].map((t) => [t.valor, t.texto]));
export const DIAS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];

/** ADM-03 · Sucursales y hubs. */
export function Sucursales() {
  const q = useSucursales();
  const { puede } = useSesion();
  const [busqueda, setBusqueda] = useState('');
  const [editando, setEditando] = useState<Sucursal | 'nueva' | null>(null);

  const filas = useMemo(() => {
    const t = busqueda.trim().toLowerCase();
    return (q.data ?? []).filter((s) => !t || `${s.abreviatura} ${s.nombre} ${s.ciudad?.nombre ?? ''}`.toLowerCase().includes(t));
  }, [q.data, busqueda]);

  return (
    <>
      <Encabezado
        titulo="Sucursales y hubs"
        subtitulo="Oficinas, hubs de tránsito y agencias, con su ubicación y horario."
        accion={
          puede('empresa.configurar') && (
            <Boton icono="add" onClick={() => setEditando('nueva')}>
              Nueva sucursal
            </Boton>
          )
        }
      />
      <Panel>
        <div className="mb-4 max-w-sm">
          <Campo etiqueta="Buscar" placeholder="Sigla, nombre o ciudad" value={busqueda} onChange={(e) => setBusqueda(e.target.value)} />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={filas}
            clave={(s) => s.id}
            onFila={(s) => setEditando(s)}
            vacio="No hay sucursales con ese filtro."
            columnas={[
              { titulo: 'Sigla', celda: (s) => <b>{s.abreviatura}</b> },
              {
                titulo: 'Nombre',
                celda: (s) => (
                  <span className="flex items-center gap-2">
                    {s.nombre}
                    {s.es_hub_transito && <Insignia tono="azul">Hub de tránsito</Insignia>}
                  </span>
                ),
              },
              { titulo: 'Tipo', celda: (s) => NOMBRE_TIPO[s.tipo] ?? s.tipo },
              { titulo: 'Ciudad', celda: (s) => s.ciudad?.nombre ?? '—' },
              { titulo: 'Modo', celda: (s) => (s.modo_operacion === 'COMPLETO' ? 'Completo' : <Insignia tono="amarillo">Simplificado</Insignia>) },
              { titulo: 'Hoy', celda: (s) => s.horario_hoy ?? <span className="text-tenue">Cerrado / sin horario</span> },
              { titulo: 'Usuarios', celda: (s) => s.usuarios_count, className: 'text-right' },
              { titulo: 'Estado', celda: (s) => (s.activa ? <Insignia tono="verde">Activa</Insignia> : <Insignia>Inactiva</Insignia>) },
            ]}
          />
        )}
      </Panel>
      {editando && <FormSucursal s={editando === 'nueva' ? null : editando} onCerrar={() => setEditando(null)} />}
    </>
  );
}

type Franja = { dia_semana: number; desde: string; hasta: string };

function FormSucursal({ s, onCerrar }: { s: Sucursal | null; onCerrar: () => void }) {
  const ciudades = useCiudades();
  const { puede } = useSesion();
  const soloLectura = !puede('empresa.configurar') || s?.tipo === 'WAREHOUSE';
  const [f, setF] = useState({
    abreviatura: s?.abreviatura ?? '',
    nombre: s?.nombre ?? '',
    tipo: s?.tipo ?? 'OFICINA',
    ciudad_id: s?.ciudad?.id ? String(s.ciudad.id) : '',
    direccion: s?.direccion ?? '',
    telefono: s?.telefono ?? '',
    email: s?.email ?? '',
    lat: s?.lat ?? null,
    lng: s?.lng ?? null,
    activa: s?.activa ?? true,
    es_hub_transito: s?.es_hub_transito ?? false,
  });
  const [horarios, setHorarios] = useState<Franja[]>(s?.horarios.map((h) => ({ ...h, dia_semana: Number(h.dia_semana), desde: h.desde.slice(0, 5), hasta: h.hasta.slice(0, 5) })) ?? []);

  const guardar = useGuardar(
    (body: Record<string, unknown>) =>
      s ? datos(api.PATCH('/admin/sucursales/{sucursal}', { params: { path: { sucursal: s.id } }, body: body as never })) : datos(api.POST('/admin/sucursales', { body: body as never })),
    { invalidar: [['sucursales']], exito: s ? 'Sucursal guardada' : 'Sucursal creada', alTerminar: onCerrar },
  );
  const e = guardar.errores;
  const set = (k: keyof typeof f) => (ev: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: ev.target.value });

  const enviar = () =>
    guardar.mutate({
      ...f,
      ciudad_id: Number(f.ciudad_id),
      telefono: f.telefono || null,
      email: f.email || null,
      horarios,
    });

  const errorHorario = Object.entries(e).find(([k]) => k.startsWith('horarios'))?.[1];

  return (
    <Modal
      abierto
      lateral
      titulo={s ? `${s.abreviatura} · ${s.nombre}` : 'Nueva sucursal'}
      onCerrar={onCerrar}
      pie={
        !soloLectura && (
          <>
            <Boton variante="fantasma" onClick={onCerrar}>
              Cancelar
            </Boton>
            <Boton icono="save" cargando={guardar.isPending} onClick={enviar}>
              Guardar
            </Boton>
          </>
        )
      }
    >
      {s?.tipo === 'WAREHOUSE' && <Aviso tono="info">El warehouse de Miami se administra desde StageBOX.</Aviso>}
      <fieldset disabled={soloLectura} className="space-y-4">
        <Grilla>
          <Campo etiqueta="Sigla (3 letras) *" name="abreviatura" maxLength={5} value={f.abreviatura} onChange={(ev) => setF({ ...f, abreviatura: ev.target.value.toUpperCase() })} error={e.abreviatura} />
          <Campo etiqueta="Nombre *" name="nombre" value={f.nombre} onChange={set('nombre')} error={e.nombre} />
          <Selector etiqueta="Tipo *" name="tipo" value={f.tipo} onChange={set('tipo')} opciones={TIPOS} error={e.tipo} />
          <Selector
            etiqueta="Ciudad *"
            name="ciudad_id"
            value={f.ciudad_id}
            onChange={set('ciudad_id')}
            vacio="Elegí una ciudad"
            opciones={(ciudades.data ?? []).map((c) => ({ valor: c.id, texto: `${c.nombre} (${c.departamento})` }))}
            error={e.ciudad_id}
          />
        </Grilla>
        <Campo etiqueta="Dirección *" name="direccion" value={f.direccion} onChange={set('direccion')} error={e.direccion} />
        <Grilla>
          <Campo etiqueta="Teléfono" name="telefono" value={f.telefono} onChange={set('telefono')} error={e.telefono} />
          <Campo etiqueta="Correo" name="email" type="email" value={f.email} onChange={set('email')} error={e.email} />
        </Grilla>
        <div className="space-y-1">
          <span className="text-sm font-medium">Ubicación</span>
          <MapaPunto lat={f.lat} lng={f.lng} onCambiar={soloLectura ? undefined : (lat, lng) => setF({ ...f, lat, lng })} />
          <small className="text-xs text-tenue">{f.lat != null ? `${f.lat}, ${f.lng} · click en el mapa para moverla` : 'Click en el mapa para marcarla.'}</small>
          {(e.lat || e.lng) && <p className="text-xs text-peligro">{e.lat ?? e.lng}</p>}
        </div>
        <div className="space-y-3">
          <Interruptor etiqueta="Es hub de tránsito" ayuda="Recibe y reexpide envíos entre ciudades." checked={f.es_hub_transito} onChange={(v) => setF({ ...f, es_hub_transito: v })} />
          <Interruptor etiqueta="Activa" checked={f.activa} onChange={(v) => setF({ ...f, activa: v })} />
        </div>
        <Horarios horarios={horarios} onCambiar={setHorarios} />
        {errorHorario && <Aviso>{errorHorario}</Aviso>}
      </fieldset>
    </Modal>
  );
}

function Horarios({ horarios, onCambiar }: { horarios: Franja[]; onCambiar: (h: Franja[]) => void }) {
  const cambiar = (i: number, k: 'desde' | 'hasta', v: string) => onCambiar(horarios.map((h, j) => (j === i ? { ...h, [k]: v } : h)));
  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between">
        <span className="text-sm font-medium">Horario de atención</span>
        <button
          type="button"
          className="text-xs text-marca-texto hover:underline"
          onClick={() => onCambiar([1, 2, 3, 4, 5].map((d) => ({ dia_semana: d, desde: '08:30', hasta: '18:30' })).concat([{ dia_semana: 6, desde: '09:00', hasta: '13:00' }]))}
        >
          Usar lunes a sábado típico
        </button>
      </div>
      <div className="divide-y divide-borde rounded-marca border border-borde">
        {DIAS.map((nombre, d) => {
          const dia = d + 1;
          const franjas = horarios.map((h, i) => ({ h, i })).filter(({ h }) => h.dia_semana === dia);
          return (
            <div key={dia} className="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
              <b className="w-24 font-medium">{nombre}</b>
              {franjas.length === 0 && <span className="text-tenue">Cerrado</span>}
              {franjas.map(({ h, i }) => (
                <span key={i} className="flex items-center gap-1">
                  <input type="time" aria-label={`${nombre} desde`} value={h.desde} onChange={(e) => cambiar(i, 'desde', e.target.value)} className="rounded-marca border border-borde px-2 py-1" />–
                  <input type="time" aria-label={`${nombre} hasta`} value={h.hasta} onChange={(e) => cambiar(i, 'hasta', e.target.value)} className="rounded-marca border border-borde px-2 py-1" />
                  <button type="button" aria-label="Quitar franja" onClick={() => onCambiar(horarios.filter((_, j) => j !== i))} className="text-tenue hover:text-peligro">
                    <Icono nombre="close" />
                  </button>
                </span>
              ))}
              <button type="button" onClick={() => onCambiar([...horarios, { dia_semana: dia, desde: '09:00', hasta: '18:00' }])} className="ml-auto text-xs text-marca-texto hover:underline">
                + franja
              </button>
            </div>
          );
        })}
      </div>
    </div>
  );
}
