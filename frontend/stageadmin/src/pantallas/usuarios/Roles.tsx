import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useRoles, type RolBreve } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useEsAdmin } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';

type Modulo = { modulo: string; nombre: string; permisos: { codigo: string; descripcion: string }[] };

/** Pestaña Roles: lista de roles y la matriz de permisos por módulo (solo un admin la edita). */
export function Roles() {
  const esAdmin = useEsAdmin();
  const roles = useRoles();
  const catalogo = useQuery({
    queryKey: ['permisos'],
    queryFn: async () => (await datos(api.GET('/admin/permisos'))).data as unknown as Modulo[],
    staleTime: Infinity,
  });
  const [elegido, setElegido] = useState<number | null>(null);
  const [nuevo, setNuevo] = useState(false);
  const rol = roles.data?.find((r) => r.id === elegido) ?? roles.data?.[0];

  if (roles.isPending || catalogo.isPending) return <Cargando />;
  if (roles.isError || catalogo.isError) return <Aviso>{(roles.error ?? catalogo.error)?.message}</Aviso>;

  return (
    <div className="grid gap-5 lg:grid-cols-[18rem_1fr]">
      <Panel
        titulo="Roles"
        accion={
          esAdmin && (
            <Boton variante="secundario" icono="add" onClick={() => setNuevo(true)}>
              Nuevo
            </Boton>
          )
        }
      >
        <ul className="-mx-2 space-y-1">
          {roles.data.map((r) => (
            <li key={r.id}>
              <button onClick={() => setElegido(r.id)} className={`flex w-full items-center justify-between rounded-marca px-3 py-2 text-left text-sm ${r.id === rol?.id ? 'bg-marca/10 font-semibold text-marca-texto' : 'hover:bg-fondo'}`}>
                <span>
                  {r.nombre}
                  {!r.es_sistema && <small className="ml-1 text-xs text-tenue">(propio)</small>}
                </span>
                <small className="text-xs text-tenue">{r.usuarios} usr.</small>
              </button>
            </li>
          ))}
        </ul>
      </Panel>
      {rol && <Matriz key={rol.id + rol.permisos.join()} rol={rol} modulos={catalogo.data} editable={esAdmin && rol.editable} onBorrado={() => setElegido(null)} />}
      {nuevo && (
        <NuevoRol
          onCerrar={(id) => {
            setNuevo(false);
            if (id) setElegido(id);
          }}
        />
      )}
    </div>
  );
}

function Matriz({ rol, modulos, editable, onBorrado }: { rol: RolBreve; modulos: Modulo[]; editable: boolean; onBorrado: () => void }) {
  const [permisos, setPermisos] = useState(new Set(rol.permisos));
  const [datosRol, setDatosRol] = useState({ nombre: rol.nombre, descripcion: rol.descripcion ?? '' });
  const cambiado = permisos.size !== rol.permisos.length || rol.permisos.some((p) => !permisos.has(p)) || datosRol.nombre !== rol.nombre || datosRol.descripcion !== (rol.descripcion ?? '');
  const guardar = useGuardar(
    () => datos(api.PATCH('/admin/roles/{rol}', { params: { path: { rol: rol.id } as never }, body: { nombre: datosRol.nombre, descripcion: datosRol.descripcion || null, permisos: [...permisos] } as never })),
    { invalidar: [['roles']], exito: `Rol “${rol.nombre}” guardado` },
  );
  const borrar = useGuardar(() => datos(api.DELETE('/admin/roles/{rol}', { params: { path: { rol: rol.id } as never } })), { invalidar: [['roles']], exito: 'Rol borrado', alTerminar: onBorrado });
  const alternar = (codigo: string) => {
    const s = new Set(permisos);
    if (s.has(codigo)) s.delete(codigo);
    else s.add(codigo);
    setPermisos(s);
  };
  const modulo = (m: Modulo, todos: boolean) => {
    const s = new Set(permisos);
    m.permisos.forEach((p) => (todos ? s.add(p.codigo) : s.delete(p.codigo)));
    setPermisos(s);
  };
  const errorGeneral = guardar.errores.permisos ?? guardar.errores.rol ?? borrar.errores.rol;

  return (
    <Panel
      titulo={rol.nombre}
      subtitulo={rol.codigo === 'admin' ? 'Tiene todos los permisos; su matriz no se edita.' : (rol.descripcion ?? undefined)}
      accion={
        editable && (
          <div className="flex gap-2">
            {!rol.es_sistema && (
              <Boton variante="fantasma" icono="delete" cargando={borrar.isPending} onClick={() => confirm(`¿Borrar el rol “${rol.nombre}”?`) && borrar.mutate(undefined)}>
                Borrar
              </Boton>
            )}
            <Boton icono="save" disabled={!cambiado} cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
              Guardar
            </Boton>
          </div>
        )
      }
    >
      {!editable && rol.codigo !== 'admin' && <Aviso tono="info">Solo un administrador puede cambiar los permisos de los roles.</Aviso>}
      {errorGeneral && <Aviso>{errorGeneral}</Aviso>}
      {editable && (
        <div className="mb-4 grid gap-3 sm:grid-cols-2">
          <Campo etiqueta="Nombre" value={datosRol.nombre} onChange={(e) => setDatosRol({ ...datosRol, nombre: e.target.value })} error={guardar.errores.nombre} />
          <Campo etiqueta="Descripción" value={datosRol.descripcion} onChange={(e) => setDatosRol({ ...datosRol, descripcion: e.target.value })} error={guardar.errores.descripcion} />
        </div>
      )}
      <p className="mb-3 text-sm text-tenue">
        {permisos.size} permiso(s) · {rol.usuarios} usuario(s) con este rol
      </p>
      <div className="space-y-4">
        {modulos.map((m) => {
          const activos = m.permisos.filter((p) => permisos.has(p.codigo)).length;
          return (
            <section key={m.modulo} className="rounded-marca border border-borde">
              <header className="flex items-center justify-between border-b border-borde bg-fondo px-4 py-2">
                <h3 className="text-sm font-semibold">
                  {m.nombre} <Insignia tono={activos ? 'marca' : 'gris'}>{`${activos}/${m.permisos.length}`}</Insignia>
                </h3>
                {editable && (
                  <div className="flex gap-3 text-xs">
                    <button className="text-marca-texto hover:underline" onClick={() => modulo(m, true)}>
                      Todos
                    </button>
                    <button className="text-tenue hover:underline" onClick={() => modulo(m, false)}>
                      Ninguno
                    </button>
                  </div>
                )}
              </header>
              <ul className="divide-y divide-borde">
                {m.permisos.map((p) => (
                  <li key={p.codigo}>
                    <label className={`flex items-start gap-3 px-4 py-2 text-sm ${editable ? 'cursor-pointer hover:bg-fondo' : ''}`}>
                      <input type="checkbox" className="mt-0.5 size-4 accent-[var(--brand-primary)]" checked={permisos.has(p.codigo)} disabled={!editable} onChange={() => alternar(p.codigo)} aria-label={p.codigo} />
                      <span>
                        <code className="text-xs font-semibold">{p.codigo}</code>
                        <span className="block text-tenue">{p.descripcion}</span>
                      </span>
                    </label>
                  </li>
                ))}
              </ul>
            </section>
          );
        })}
      </div>
      {editable && cambiado && (
        <div className="sticky bottom-0 mt-4 flex items-center justify-end gap-2 border-t border-borde bg-superficie py-3">
          <Icono nombre="info" className="text-alerta" />
          <span className="mr-auto text-sm">Tenés cambios sin guardar.</span>
          <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
            Guardar
          </Boton>
        </div>
      )}
    </Panel>
  );
}

function NuevoRol({ onCerrar }: { onCerrar: (id?: number) => void }) {
  const [v, setV] = useState({ codigo: '', nombre: '', descripcion: '' });
  const g = useGuardar(
    async () => (await datos(api.POST('/admin/roles', { body: { ...v, descripcion: v.descripcion || null, permisos: [] } as never }))) as unknown as { data: RolBreve },
    { invalidar: [['roles']], exito: 'Rol creado: marcale los permisos', alTerminar: (r) => onCerrar(r.data.id) },
  );
  return (
    <Modal
      abierto
      titulo="Nuevo rol"
      onCerrar={() => onCerrar()}
      pie={
        <Boton icono="add" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          Crear
        </Boton>
      }
    >
      <Campo etiqueta="Código *" placeholder="supervisor_log" ayuda="Minúsculas, números y guión bajo." value={v.codigo} onChange={(e) => setV({ ...v, codigo: e.target.value })} error={g.errores.codigo} />
      <Campo etiqueta="Nombre *" placeholder="Supervisor de logística" value={v.nombre} onChange={(e) => setV({ ...v, nombre: e.target.value })} error={g.errores.nombre} />
      <AreaTexto etiqueta="Descripción" value={v.descripcion} onChange={(e) => setV({ ...v, descripcion: e.target.value })} error={g.errores.descripcion} />
    </Modal>
  );
}
