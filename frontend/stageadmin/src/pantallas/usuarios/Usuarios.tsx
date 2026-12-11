import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useRoles, useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useEsAdmin, useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { PasswordTemporal } from '@comun/ui/Dialogos';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { fechaHora } from '@comun/ui/formato';
import { Dispositivos } from './Dispositivos';
import { Roles } from './Roles';

type Adicional = { codigo: string; sucursal: { id: number; abreviatura: string } | null };
export type Usuario = {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  role: string;
  roles_adicionales: Adicional[];
  is_active: boolean;
  debe_cambiar_password: boolean;
  last_login_at: string | null;
  sucursales: { id: number; abreviatura: string; nombre: string }[];
};
type ConPassword = Usuario & { password_temporal: string; correo_enviado: boolean };

const ultimoIngreso = (iso: string | null) => fechaHora(iso, { anio: true, vacio: 'Nunca' });

/** ADM-04 Usuarios y roles: personal con acceso, matriz de permisos y celulares de los mensajeros. */
export function UsuariosRoles() {
  const [pestana, setPestana] = useState<'usuarios' | 'roles' | 'dispositivos'>('usuarios');
  return (
    <>
      <Encabezado titulo="Usuarios y roles" subtitulo="Quién entra al sistema, con qué permisos y desde qué celulares." />
      <Pestanas
        actual={pestana}
        onCambiar={setPestana}
        pestanas={[
          { valor: 'usuarios', texto: 'Usuarios', icono: 'group' },
          { valor: 'roles', texto: 'Roles y permisos', icono: 'admin_panel_settings' },
          { valor: 'dispositivos', texto: 'Dispositivos', icono: 'smartphone' },
        ]}
      />
      <div className="mt-5">
        {pestana === 'usuarios' && <ListaUsuarios />}
        {pestana === 'roles' && <Roles />}
        {pestana === 'dispositivos' && <Dispositivos />}
      </div>
    </>
  );
}

function ListaUsuarios() {
  const [filtro, setFiltro] = useState({ q: '', role: '', activo: '' });
  const [editando, setEditando] = useState<Usuario | 'nuevo' | null>(null);
  const roles = useRoles();
  const nombreRol = (c: string) => roles.data?.find((r) => r.codigo === c)?.nombre ?? c;
  const q = useQuery({
    queryKey: ['usuarios', filtro],
    queryFn: async () => {
      const query = { ...(filtro.q ? { q: filtro.q } : {}), ...(filtro.role ? { role: filtro.role } : {}), ...(filtro.activo ? { activo: filtro.activo } : {}) };
      return (await datos(api.GET('/admin/usuarios', { params: { query: query as never } }))) as unknown as { data: Usuario[]; meta: { total: number } };
    },
  });

  return (
    <Panel
      accion={
        <Boton icono="person_add" onClick={() => setEditando('nuevo')}>
          Invitar usuario
        </Boton>
      }
    >
      <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_14rem_12rem]">
        <Campo etiqueta="Buscar" placeholder="Nombre o correo" value={filtro.q} onChange={(e) => setFiltro({ ...filtro, q: e.target.value })} />
        <Selector etiqueta="Rol" value={filtro.role} vacio="Todos" onChange={(e) => setFiltro({ ...filtro, role: e.target.value })} opciones={(roles.data ?? []).map((r) => ({ valor: r.codigo, texto: r.nombre }))} />
        <Selector
          etiqueta="Acceso"
          value={filtro.activo}
          vacio="Todos"
          onChange={(e) => setFiltro({ ...filtro, activo: e.target.value })}
          opciones={[
            { valor: '1', texto: 'Activos' },
            { valor: '0', texto: 'Bloqueados' },
          ]}
        />
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <Tabla
          filas={q.data.data}
          clave={(u) => u.id}
          onFila={setEditando}
          vacio="No hay usuarios con esos filtros."
          columnas={[
            {
              titulo: 'Usuario',
              celda: (u) => (
                <div>
                  <b className="font-medium">{u.name}</b>
                  <small className="block text-tenue">{u.email}</small>
                </div>
              ),
            },
            {
              titulo: 'Rol',
              celda: (u) => (
                <div className="flex flex-wrap gap-1">
                  <Insignia tono="marca">{nombreRol(u.role)}</Insignia>
                  {u.roles_adicionales.map((r) => (
                    <Insignia key={r.codigo + (r.sucursal?.id ?? '')}>
                      {nombreRol(r.codigo)}
                      {r.sucursal ? ` · ${r.sucursal.abreviatura}` : ''}
                    </Insignia>
                  ))}
                </div>
              ),
            },
            { titulo: 'Sucursales', celda: (u) => (u.sucursales.length ? u.sucursales.map((s) => s.abreviatura).join(', ') : <span className="text-tenue">Todas</span>) },
            { titulo: 'Último ingreso', celda: (u) => <span className="text-tenue">{ultimoIngreso(u.last_login_at)}</span> },
            {
              titulo: 'Estado',
              celda: (u) => (!u.is_active ? <Insignia tono="rojo">Bloqueado</Insignia> : u.debe_cambiar_password ? <Insignia tono="amarillo">Contraseña temporal</Insignia> : <Insignia tono="verde">Activo</Insignia>),
            },
          ]}
        />
      )}
      {editando && <FormUsuario u={editando === 'nuevo' ? null : editando} onCerrar={() => setEditando(null)} />}
    </Panel>
  );
}

type Valores = { name: string; email: string; phone: string; role: string; sucursal_ids: number[]; roles_adicionales: { codigo: string; sucursal_id: number | null }[] };

function FormUsuario({ u, onCerrar }: { u: Usuario | null; onCerrar: () => void }) {
  const esAdmin = useEsAdmin();
  const { perfil } = useSesion();
  const soyYo = u?.id === (perfil as unknown as { id?: number } | null)?.id;
  const roles = useRoles();
  const sucursales = useSucursales();
  const [v, setV] = useState<Valores>({
    name: u?.name ?? '',
    email: u?.email ?? '',
    phone: u?.phone ?? '',
    role: u?.role ?? '',
    sucursal_ids: u?.sucursales.map((s) => s.id) ?? [],
    roles_adicionales: u?.roles_adicionales.map((r) => ({ codigo: r.codigo, sucursal_id: r.sucursal?.id ?? null })) ?? [],
  });
  const [password, setPassword] = useState<ConPassword | null>(null);
  const opcionesRol = (roles.data ?? []).filter((r) => esAdmin || r.codigo !== 'admin').map((r) => ({ valor: r.codigo, texto: r.nombre }));

  const guardar = useGuardar(
    async (body: Valores) => {
      const cuerpo = { ...body, phone: body.phone || null };
      if (u) return (await datos(api.PATCH('/admin/usuarios/{usuario}', { params: { path: { usuario: u.id } as never }, body: cuerpo as never }))) as unknown as { data: Usuario };
      return (await datos(api.POST('/admin/usuarios', { body: cuerpo as never }))) as unknown as { data: ConPassword };
    },
    {
      invalidar: [['usuarios'], ['roles']],
      exito: u ? 'Usuario guardado' : 'Usuario invitado',
      alTerminar: (r) => ('password_temporal' in r.data ? setPassword(r.data as ConPassword) : onCerrar()),
    },
  );
  const accion = useGuardar(
    async (que: 'bloquear' | 'desbloquear' | 'restablecer-acceso') => {
      const ruta = `/admin/usuarios/{usuario}/${que}` as '/admin/usuarios/{usuario}/bloquear';
      return (await datos(api.POST(ruta, { params: { path: { usuario: u!.id } as never } }))) as unknown as { data: Usuario & Partial<ConPassword> };
    },
    {
      invalidar: [['usuarios']],
      alTerminar: (r) => (r.data.password_temporal ? setPassword(r.data as ConPassword) : onCerrar()),
      exito: (r) => (r.data.password_temporal ? 'Acceso restablecido' : r.data.is_active ? 'Usuario desbloqueado' : 'Usuario bloqueado'),
    },
  );
  const e = { ...guardar.errores, ...accion.errores };

  if (password) return <PasswordTemporal nombre={password.name} password={password.password_temporal} correoEnviado={password.correo_enviado} onCerrar={onCerrar} />;

  return (
    <Modal
      abierto
      lateral
      titulo={u ? u.name : 'Invitar usuario'}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono={u ? 'save' : 'send'} cargando={guardar.isPending} onClick={() => guardar.mutate(v)}>
            {u ? 'Guardar' : 'Invitar'}
          </Boton>
        </>
      }
    >
      {!u && <Aviso tono="info">Le llega un correo con una contraseña temporal; al entrar la cambia.</Aviso>}
      {(e.usuario || e.rol) && <Aviso>{e.usuario ?? e.rol}</Aviso>}
      <Campo etiqueta="Nombre *" value={v.name} onChange={(ev) => setV({ ...v, name: ev.target.value })} error={e.name} />
      <Grilla>
        <Campo etiqueta="Correo *" type="email" value={v.email} disabled={!!u} onChange={(ev) => setV({ ...v, email: ev.target.value })} error={e.email} />
        <Campo etiqueta="Celular" value={v.phone} onChange={(ev) => setV({ ...v, phone: ev.target.value })} error={e.phone} />
      </Grilla>
      <Selector etiqueta="Rol principal *" value={v.role} vacio="Elegí un rol" disabled={soyYo} onChange={(ev) => setV({ ...v, role: ev.target.value })} opciones={opcionesRol} error={e.role} />
      {soyYo && <small className="-mt-2 block text-xs text-tenue">No podés cambiar tus propios roles.</small>}

      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">Sucursales donde trabaja</legend>
        <small className="block text-xs text-tenue">Sin ninguna marcada trabaja en todas.</small>
        <div className="flex flex-wrap gap-2">
          {(sucursales.data ?? []).map((s) => {
            const marcada = v.sucursal_ids.includes(s.id);
            return (
              <label key={s.id} className={`cursor-pointer rounded-full border px-3 py-1 text-sm ${marcada ? 'border-marca bg-marca/10 text-marca-texto' : 'border-borde'}`}>
                <input type="checkbox" className="sr-only" checked={marcada} onChange={() => setV({ ...v, sucursal_ids: marcada ? v.sucursal_ids.filter((x) => x !== s.id) : [...v.sucursal_ids, s.id] })} />
                {s.abreviatura} · {s.nombre}
              </label>
            );
          })}
        </div>
        {e.sucursal_ids && <span className="text-xs text-peligro">{e.sucursal_ids}</span>}
      </fieldset>

      <fieldset className="space-y-2">
        <legend className="text-sm font-medium">Roles adicionales</legend>
        <small className="block text-xs text-tenue">Suman permisos al rol principal; se pueden limitar a una sucursal (ej. cajero solo en LPZ).</small>
        {v.roles_adicionales.map((r, i) => (
          <div key={i} className="flex items-end gap-2">
            <div className="flex-1">
              <Selector
                etiqueta={`Rol adicional ${i + 1}`}
                value={r.codigo}
                disabled={soyYo}
                onChange={(ev) => setV({ ...v, roles_adicionales: v.roles_adicionales.map((x, j) => (j === i ? { ...x, codigo: ev.target.value } : x)) })}
                opciones={opcionesRol.filter((o) => o.valor !== v.role)}
                error={e[`roles_adicionales.${i}.codigo`]}
              />
            </div>
            <div className="flex-1">
              <Selector
                etiqueta="En"
                value={r.sucursal_id ?? ''}
                vacio="Todas las sucursales"
                disabled={soyYo}
                onChange={(ev) => setV({ ...v, roles_adicionales: v.roles_adicionales.map((x, j) => (j === i ? { ...x, sucursal_id: ev.target.value ? Number(ev.target.value) : null } : x)) })}
                opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))}
              />
            </div>
            {!soyYo && (
              <button aria-label={`Quitar rol adicional ${i + 1}`} onClick={() => setV({ ...v, roles_adicionales: v.roles_adicionales.filter((_, j) => j !== i) })} className="mb-1 rounded-marca p-2 text-tenue hover:text-peligro">
                <Icono nombre="delete" />
              </button>
            )}
          </div>
        ))}
        {e.roles_adicionales && <span className="block text-xs text-peligro">{e.roles_adicionales}</span>}
        {!soyYo && (
          <Boton variante="secundario" icono="add" onClick={() => setV({ ...v, roles_adicionales: [...v.roles_adicionales, { codigo: opcionesRol.find((o) => o.valor !== v.role)?.valor ?? '', sucursal_id: null }] })}>
            Agregar rol
          </Boton>
        )}
      </fieldset>

      {u && !soyYo && (
        <div className="space-y-2 border-t border-borde pt-4">
          <h3 className="text-sm font-semibold">Acceso</h3>
          <div className="flex flex-wrap gap-2">
            <Boton
              variante="secundario"
              icono="lock_reset"
              cargando={accion.isPending && accion.variables === 'restablecer-acceso'}
              onClick={() => confirm(`¿Generar una contraseña temporal nueva para ${u.name}? Se cierran sus sesiones abiertas.`) && accion.mutate('restablecer-acceso')}
            >
              Restablecer acceso
            </Boton>
            {u.is_active ? (
              <Boton variante="peligro" icono="block" cargando={accion.isPending && accion.variables === 'bloquear'} onClick={() => confirm(`¿Bloquear a ${u.name}? No va a poder entrar.`) && accion.mutate('bloquear')}>
                Bloquear
              </Boton>
            ) : (
              <Boton variante="secundario" icono="lock_open" cargando={accion.isPending} onClick={() => accion.mutate('desbloquear')}>
                Desbloquear
              </Boton>
            )}
          </div>
        </div>
      )}
    </Modal>
  );
}
