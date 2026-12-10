import { useState, type FormEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { useSesion } from '@/auth/sesion';
import { mismoId } from '@/pantallas/enviar/borrador';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel, Vacio } from '@comun/ui/basicos';
import { Grilla, Interruptor } from '@comun/ui/campos';
import { momento } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Usuario = paths['/cli/usuarios']['get']['responses']['200']['content']['application/json']['data'][number];
type Form = { nombre: string; carnet: string; usuario: string; email: string; celular: string; cargo: string; area: string; es_admin: boolean; puede_credito: boolean; activo: boolean };

const VACIO: Form = { nombre: '', carnet: '', usuario: '', email: '', celular: '', cargo: '', area: '', es_admin: false, puede_credito: true, activo: true };

/** Usuarios del NIT (cuentas corporativas, solo el administrador): cada uno entra con el NIT, su usuario o correo y su celular. */
export function Usuarios() {
  const { perfil } = useSesion();
  const q = useQuery({ queryKey: ['usuarios'], queryFn: async () => (await datos(api.GET('/cli/usuarios'))).data as Usuario[] });
  const [editando, setEditando] = useState<Usuario | 'nuevo' | null>(null);

  return (
    <Panel
      titulo="Usuarios autorizados del NIT"
      subtitulo="Comparten direcciones, destinatarios y la cuenta corriente"
      accion={
        <Boton icono="person_add" onClick={() => setEditando('nuevo')}>
          Invitar usuario
        </Boton>
      }
    >
      {q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : (
        <>
          <div className="hidden md:block">
            <Tabla
              filas={q.data}
              clave={(u) => u.id}
              onFila={(u) => setEditando(u)}
              vacio="Todavía no hay otros usuarios."
              columnas={[
                {
                  titulo: 'Usuario',
                  celda: (u) => (
                    <span>
                      <b className="block">{u.nombre}</b>
                      <small className="text-tenue">{[u.usuario, u.email].filter(Boolean).join(' · ')}</small>
                    </span>
                  ),
                },
                { titulo: 'Cargo', celda: (u) => [u.cargo, u.area].filter(Boolean).join(' · ') || '—' },
                { titulo: 'Rol', celda: (u) => (u.rol === 'ADMINISTRADOR' ? 'Administrador' : 'Usuario') },
                { titulo: 'Crédito', celda: (u) => (u.puede_credito ? 'Sí' : 'No') },
                { titulo: 'Último ingreso', celda: (u) => momento(u.ultimo_ingreso) },
                { titulo: 'Estado', celda: (u) => <Insignia tono={u.activo ? 'verde' : 'gris'}>{u.activo ? 'Activo' : 'Inactivo'}</Insignia> },
              ]}
            />
          </div>
          <ul className="divide-y divide-borde md:hidden" aria-label="Usuarios">
            {q.data.length === 0 && <Vacio texto="Todavía no hay otros usuarios." />}
            {q.data.map((u) => (
              <li key={u.id}>
                <button type="button" onClick={() => setEditando(u)} className="flex w-full items-center gap-3 py-3 text-left">
                  <span className="min-w-0 flex-1">
                    <b className="block text-sm">{u.nombre}</b>
                    <small className="text-xs text-tenue">
                      {u.rol === 'ADMINISTRADOR' ? 'Administrador' : 'Usuario'} · {u.celular}
                    </small>
                  </span>
                  <Insignia tono={u.activo ? 'verde' : 'gris'}>{u.activo ? 'Activo' : 'Inactivo'}</Insignia>
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
      {editando && (
        <DialogoUsuario usuario={editando === 'nuevo' ? null : editando} yo={!!perfil && editando !== 'nuevo' && mismoId(editando.id, perfil.usuario.id)} onCerrar={() => setEditando(null)} />
      )}
    </Panel>
  );
}

function DialogoUsuario({ usuario, yo, onCerrar }: { usuario: Usuario | null; yo: boolean; onCerrar: () => void }) {
  const [f, setF] = useState<Form>(() =>
    usuario
      ? {
          nombre: usuario.nombre ?? '',
          carnet: usuario.carnet ?? '',
          usuario: usuario.usuario ?? '',
          email: usuario.email ?? '',
          celular: usuario.celular ?? '',
          cargo: usuario.cargo ?? '',
          area: usuario.area ?? '',
          es_admin: usuario.rol === 'ADMINISTRADOR',
          puede_credito: !!usuario.puede_credito,
          activo: !!usuario.activo,
        }
      : VACIO,
  );
  const guardar = useGuardar(
    async () => {
      const cuerpo = {
        nombre: f.nombre,
        carnet: f.carnet || null,
        usuario: f.usuario || null,
        email: f.email || null,
        celular: f.celular,
        cargo: f.cargo || null,
        area: f.area || null,
        es_admin: f.es_admin,
        puede_credito: f.puede_credito,
        ...(usuario ? { activo: f.activo } : {}),
      };
      return usuario
        ? datos(api.PATCH('/cli/usuarios/{usuario}', { params: { path: { usuario: Number(usuario.id) } }, body: cuerpo as never }))
        : datos(api.POST('/cli/usuarios', { body: cuerpo as never }));
    },
    { invalidar: [['usuarios']], exito: usuario ? 'Usuario guardado' : `Invitamos a ${f.nombre}: le llega un WhatsApp para ingresar`, alTerminar: onCerrar },
  );
  const e = guardar.errores;
  const poner = (k: keyof Form) => (ev: { target: { value: string } }) => setF({ ...f, [k]: ev.target.value });
  const enviar = (ev: FormEvent) => {
    ev.preventDefault();
    guardar.mutate(undefined);
  };

  return (
    <Modal
      abierto
      titulo={usuario ? `Editar a ${usuario.nombre}` : 'Invitar usuario'}
      onCerrar={onCerrar}
      ancho="max-w-2xl"
      pie={
        <>
          <Boton variante="secundario" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton type="submit" form="form-usuario" cargando={guardar.isPending}>
            {usuario ? 'Guardar' : 'Invitar'}
          </Boton>
        </>
      }
    >
      <form id="form-usuario" onSubmit={enviar} className="space-y-4">
        <Grilla>
          <Campo etiqueta="Nombre" name="nombre" value={f.nombre} onChange={poner('nombre')} error={e.nombre} />
          <Campo etiqueta="Celular" name="celular" inputMode="tel" value={f.celular} onChange={poner('celular')} error={e.celular} ayuda="Le llega la invitación y el código para ingresar." />
          <Campo etiqueta="Usuario" name="usuario" value={f.usuario} onChange={poner('usuario')} error={e.usuario} ayuda="Ingresa con su usuario o con su correo." />
          <Campo etiqueta="Correo" name="email" type="email" value={f.email} onChange={poner('email')} error={e.email} />
          <Campo etiqueta="Carnet (opcional)" name="carnet" value={f.carnet} onChange={poner('carnet')} error={e.carnet} />
          <Campo etiqueta="Cargo" name="cargo" value={f.cargo} onChange={poner('cargo')} error={e.cargo} />
          <Campo etiqueta="Área" name="area" value={f.area} onChange={poner('area')} error={e.area} />
        </Grilla>
        <div className="space-y-3 rounded-marca bg-fondo p-4">
          {!yo && <Interruptor etiqueta="Administrador" ayuda="Gestiona usuarios, la cuenta y las integraciones" checked={f.es_admin} onChange={(v) => setF({ ...f, es_admin: v })} />}
          <Interruptor etiqueta="Puede enviar a crédito" ayuda="A la cuenta corriente del NIT" checked={f.puede_credito} onChange={(v) => setF({ ...f, puede_credito: v })} />
          {usuario && !yo && <Interruptor etiqueta="Activo" ayuda="Si lo desactivas, se cierran todas sus sesiones" checked={f.activo} onChange={(v) => setF({ ...f, activo: v })} />}
        </div>
      </form>
    </Modal>
  );
}
