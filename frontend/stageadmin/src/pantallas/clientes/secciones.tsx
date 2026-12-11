import { useState } from 'react';
import { api, datos } from '@/api/cliente';
import { useCiudades, useMensajeros } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { diaCorto, entero, hoy } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import type { Ficha } from './FichaCliente';

export type UsuarioNit = { id: number; nombre: string; tipo_documento_codigo: string | null; nro_documento: string | null; celular: string | null; area: string | null; ciudad_id?: number | null; puede_credito: boolean; es_admin: boolean; activo: boolean; envios?: number };
export type Ventana = {
  id: number;
  tipo: 'FIJO' | 'A_DEMANDA';
  direccion: { id: number; texto: string } | null;
  dias_semana: number[];
  hora_desde: string;
  hora_hasta: string;
  mensajero_habitual: { id: number; nombre: string } | null;
  vigente_desde: string | null;
  vigente_hasta: string | null;
  activa: boolean;
};

const DIAS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
const textoDias = (d: number[]) => (d.length === 7 ? 'Todos los días' : d.length === 5 && d.every((x) => x <= 5) ? 'Lunes a viernes' : d.map((x) => DIAS[x - 1]).join(', '));

/** Empleados del cliente corporativo: quién envía a nombre del NIT y quién puede usar el crédito. */
export function UsuariosNit({ c }: { c: Ficha }) {
  const [abierto, setAbierto] = useState<UsuarioNit | 'nuevo' | null>(null);
  return (
    <Panel
      titulo="Usuarios del NIT"
      subtitulo="Empleados que envían a nombre de la empresa. Las direcciones, destinatarios y la cuenta son del NIT."
      accion={
        <Boton variante="secundario" icono="person_add" onClick={() => setAbierto('nuevo')}>
          Agregar
        </Boton>
      }
    >
      <Tabla
        filas={c.usuarios}
        clave={(u) => u.id}
        onFila={setAbierto}
        vacio="Sin usuarios: solo envía la cuenta principal."
        columnas={[
          {
            titulo: 'Usuario',
            celda: (u) => (
              <div>
                <b>{u.nombre}</b>
                <small className="block text-tenue">{[u.area, u.celular].filter(Boolean).join(' · ')}</small>
              </div>
            ),
          },
          { titulo: 'Documento', celda: (u) => (u.nro_documento ? `${u.tipo_documento_codigo ?? ''} ${u.nro_documento}` : '—') },
          {
            titulo: 'Puede',
            celda: (u) => (
              <div className="flex flex-wrap gap-1">
                {u.es_admin && <Insignia tono="marca">Administra</Insignia>}
                {u.puede_credito && <Insignia tono="azul">Enviar a crédito</Insignia>}
              </div>
            ),
          },
          { titulo: 'Envíos', className: 'text-right', celda: (u) => entero(u.envios ?? 0) },
          { titulo: 'Estado', celda: (u) => <Insignia tono={u.activo ? 'verde' : 'gris'}>{u.activo ? 'Activo' : 'Inactivo'}</Insignia> },
        ]}
      />
      {abierto && <FormUsuario c={c} u={abierto === 'nuevo' ? null : abierto} onCerrar={() => setAbierto(null)} />}
    </Panel>
  );
}

function FormUsuario({ c, u, onCerrar }: { c: Ficha; u: UsuarioNit | null; onCerrar: () => void }) {
  const ciudades = useCiudades();
  const [f, setF] = useState({
    nombre: u?.nombre ?? '',
    tipo_documento_codigo: u?.tipo_documento_codigo ?? 'CI',
    nro_documento: u?.nro_documento ?? '',
    celular: u?.celular ?? '',
    area: u?.area ?? '',
    ciudad_id: u?.ciudad_id ? String(u.ciudad_id) : '',
    puede_credito: u?.puede_credito ?? false,
    es_admin: u?.es_admin ?? false,
    activo: u?.activo ?? true,
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const g = useGuardar(
    () => {
      const body = { ...f, nro_documento: f.nro_documento || null, celular: f.celular || null, area: f.area || null, ciudad_id: Number(f.ciudad_id) || null };
      return u
        ? datos(api.PATCH('/admin/clientes/{cliente}/usuarios/{usuario}', { params: { path: { cliente: c.id, usuario: u.id } as never }, body: body as never }))
        : datos(api.POST('/admin/clientes/{cliente}/usuarios', { params: { path: { cliente: c.id } as never }, body: body as never }));
    },
    { invalidar: [['clientes', 'ficha', c.id]], exito: u ? 'Usuario guardado' : 'Usuario agregado', alTerminar: onCerrar },
  );
  const e = g.errores;
  return (
    <Modal
      abierto
      titulo={u ? u.nombre : 'Nuevo usuario del NIT'}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
            Guardar
          </Boton>
        </>
      }
    >
      {e.cliente && <Aviso>{e.cliente}</Aviso>}
      <Campo etiqueta="Nombre *" value={f.nombre} onChange={set('nombre')} error={e.nombre} />
      <Grilla>
        <Selector
          etiqueta="Documento"
          value={f.tipo_documento_codigo}
          onChange={set('tipo_documento_codigo')}
          opciones={[
            { valor: 'CI', texto: 'Carnet' },
            { valor: 'PAS', texto: 'Pasaporte' },
            { valor: 'CEX', texto: 'Carnet de extranjero' },
          ]}
          error={e.tipo_documento_codigo}
        />
        <Campo etiqueta="Número" value={f.nro_documento} onChange={set('nro_documento')} error={e.nro_documento} />
        <Campo etiqueta="Celular" inputMode="tel" value={f.celular} onChange={set('celular')} error={e.celular} />
        <Campo etiqueta="Área" placeholder="Ventas, logística…" value={f.area} onChange={set('area')} error={e.area} />
        <Selector etiqueta="Ciudad" value={f.ciudad_id} vacio="—" onChange={set('ciudad_id')} opciones={(ciudades.data ?? []).map((x) => ({ valor: x.id, texto: x.nombre }))} error={e.ciudad_id} />
      </Grilla>
      <Interruptor etiqueta="Puede enviar a crédito" checked={f.puede_credito} onChange={(puede_credito) => setF({ ...f, puede_credito })} />
      <Interruptor etiqueta="Administra la cuenta" ayuda="Ve todos los envíos del NIT y gestiona a los demás usuarios en StageCLI." checked={f.es_admin} onChange={(es_admin) => setF({ ...f, es_admin })} />
      {u && <Interruptor etiqueta="Activo" checked={f.activo} onChange={(activo) => setF({ ...f, activo })} />}
    </Modal>
  );
}

/** Ventanas de recojo del cliente y sus direcciones. */
export function VentanasRecojo({ c }: { c: Ficha }) {
  const [abierta, setAbierta] = useState<Ventana | 'nueva' | null>(null);
  return (
    <div className="space-y-4">
      <Panel
        titulo="Ventanas de recojo"
        subtitulo="Fija: se genera un recojo todos los días indicados. A demanda: el cliente solo puede pedir recojos dentro de ese horario."
        accion={
          <Boton variante="secundario" icono="add" onClick={() => setAbierta('nueva')}>
            Nueva ventana
          </Boton>
        }
      >
        <Tabla
          filas={c.ventanas_recojo}
          clave={(v) => v.id}
          onFila={setAbierta}
          vacio="Sin ventanas: el cliente pide recojos en cualquier horario de la empresa."
          columnas={[
            { titulo: 'Tipo', celda: (v) => <Insignia tono={v.tipo === 'FIJO' ? 'marca' : 'azul'}>{v.tipo === 'FIJO' ? 'Fija' : 'A demanda'}</Insignia> },
            { titulo: 'Días', celda: (v) => textoDias(v.dias_semana) },
            { titulo: 'Horario', celda: (v) => `${v.hora_desde} – ${v.hora_hasta}` },
            { titulo: 'Dirección', celda: (v) => v.direccion?.texto ?? <span className="text-tenue">Todas</span> },
            { titulo: 'Mensajero', celda: (v) => v.mensajero_habitual?.nombre ?? '—' },
            { titulo: 'Vigencia', celda: (v) => (v.vigente_hasta ? `hasta ${diaCorto(v.vigente_hasta)}` : v.vigente_desde ? `desde ${diaCorto(v.vigente_desde)}` : '—') },
            { titulo: 'Estado', celda: (v) => <Insignia tono={v.activa ? 'verde' : 'gris'}>{v.activa ? 'Activa' : 'Inactiva'}</Insignia> },
          ]}
        />
      </Panel>
      <Panel titulo="Direcciones" subtitulo="Las carga el cliente desde StageCLI o la oficina al crear envíos.">
        {c.direcciones.length ? (
          <ul className="divide-y divide-borde text-sm">
            {c.direcciones.map((d) => (
              <li key={d.id} className="flex items-start justify-between gap-3 py-2">
                <span>
                  <b>{d.alias ?? d.calle}</b>
                  <small className="block text-tenue">{[`${d.calle} ${d.numero ?? ''}`.trim(), d.zona_barrio, d.ciudad, d.referencia].filter(Boolean).join(' · ')}</small>
                </span>
                <span className="flex gap-1">
                  {d.predeterminada && <Insignia tono="marca">Principal</Insignia>}
                  {d.sirve_recojo && <Insignia tono="azul">Recojo</Insignia>}
                </span>
              </li>
            ))}
          </ul>
        ) : (
          <p className="text-sm text-tenue">Sin direcciones guardadas.</p>
        )}
      </Panel>
      {abierta && <FormVentana c={c} v={abierta === 'nueva' ? null : abierta} onCerrar={() => setAbierta(null)} />}
    </div>
  );
}

function FormVentana({ c, v, onCerrar }: { c: Ficha; v: Ventana | null; onCerrar: () => void }) {
  const { puede } = useSesion();
  const verMensajeros = puede('usuario.gestionar');
  const mensajeros = useMensajeros(verMensajeros);
  const [f, setF] = useState({
    tipo: v?.tipo ?? 'A_DEMANDA',
    direccion_id: v?.direccion ? String(v.direccion.id) : '',
    dias_semana: v?.dias_semana ?? [1, 2, 3, 4, 5],
    hora_desde: v?.hora_desde ?? '09:00',
    hora_hasta: v?.hora_hasta ?? '12:00',
    user_id: v?.mensajero_habitual ? String(v.mensajero_habitual.id) : '',
    vigente_desde: v?.vigente_desde ?? hoy(),
    vigente_hasta: v?.vigente_hasta ?? '',
    activa: v?.activa ?? true,
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const dia = (d: number) => setF({ ...f, dias_semana: f.dias_semana.includes(d) ? f.dias_semana.filter((x) => x !== d) : [...f.dias_semana, d].sort() });
  const g = useGuardar(
    () => {
      const body = { ...f, direccion_id: Number(f.direccion_id) || null, vigente_hasta: f.vigente_hasta || null, ...(verMensajeros ? { user_id: Number(f.user_id) || null } : { user_id: undefined }) };
      return v
        ? datos(api.PATCH('/admin/clientes/{cliente}/ventanas/{ventana}', { params: { path: { cliente: c.id, ventana: v.id } as never }, body: body as never }))
        : datos(api.POST('/admin/clientes/{cliente}/ventanas', { params: { path: { cliente: c.id } as never }, body: body as never }));
    },
    { invalidar: [['clientes', 'ficha', c.id]], exito: v ? 'Ventana guardada' : 'Ventana creada', alTerminar: onCerrar },
  );
  const e = g.errores;
  return (
    <Modal
      abierto
      titulo={v ? 'Ventana de recojo' : 'Nueva ventana de recojo'}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
            Guardar
          </Boton>
        </>
      }
    >
      <Selector
        etiqueta="Tipo *"
        value={f.tipo}
        onChange={set('tipo')}
        opciones={[
          { valor: 'A_DEMANDA', texto: 'A demanda (el cliente pide el recojo)' },
          { valor: 'FIJO', texto: 'Fija (recojo programado diario)' },
        ]}
        error={e.tipo}
      />
      <Selector
        etiqueta={f.tipo === 'FIJO' ? 'Dirección *' : 'Dirección'}
        value={f.direccion_id}
        vacio={f.tipo === 'FIJO' ? 'Elegí' : 'Todas sus direcciones'}
        onChange={set('direccion_id')}
        opciones={c.direcciones.map((d) => ({ valor: d.id, texto: d.alias ? `${d.alias}: ${d.calle}` : d.calle }))}
        error={e.direccion_id}
      />
      <div>
        <span className="text-sm font-medium">Días *</span>
        <div className="mt-1 flex flex-wrap gap-1" role="group" aria-label="Días de recojo">
          {DIAS.map((d, i) => (
            <button
              key={d}
              type="button"
              aria-pressed={f.dias_semana.includes(i + 1)}
              onClick={() => dia(i + 1)}
              className={`rounded-marca border px-3 py-1 text-sm ${f.dias_semana.includes(i + 1) ? 'border-marca bg-marca text-sobre-marca' : 'border-borde hover:bg-fondo'}`}
            >
              {d}
            </button>
          ))}
        </div>
        {e.dias_semana && <span className="text-xs text-peligro">{e.dias_semana}</span>}
      </div>
      <Grilla>
        <Campo etiqueta="Desde *" type="time" value={f.hora_desde} onChange={set('hora_desde')} error={e.hora_desde} />
        <Campo etiqueta="Hasta *" type="time" value={f.hora_hasta} onChange={set('hora_hasta')} error={e.hora_hasta} />
        <Campo etiqueta="Vigente desde" type="date" value={f.vigente_desde} onChange={set('vigente_desde')} error={e.vigente_desde} />
        <Campo etiqueta="Vigente hasta" type="date" value={f.vigente_hasta} onChange={set('vigente_hasta')} error={e.vigente_hasta} />
      </Grilla>
      {verMensajeros ? (
        <Selector etiqueta="Mensajero habitual" value={f.user_id} vacio="Cualquiera" onChange={set('user_id')} opciones={(mensajeros.data ?? []).map((m) => ({ valor: m.id, texto: m.nombre }))} error={e.user_id} />
      ) : (
        <p className="text-xs text-tenue">Para elegir el mensajero habitual hace falta el permiso de usuarios.</p>
      )}
      {v && <Interruptor etiqueta="Activa" checked={f.activa} onChange={(activa) => setF({ ...f, activa })} />}
    </Modal>
  );
}
