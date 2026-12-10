import { NavLink, Navigate, Route, Routes } from 'react-router';
import { useSesion } from '@/auth/sesion';
import { Encabezado } from '@/ui/Shell';
import { Icono } from '@comun/ui/basicos';
import { Insignia } from '@comun/ui/Tabla';
import { Integraciones } from './Integraciones';
import { MiCuenta } from './MiCuenta';
import { Notificaciones } from './Notificaciones';
import { Sesiones } from './Sesiones';
import { Usuarios } from './Usuarios';

const iniciales = (n: string) =>
  n
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join('');

/**
 * CLI-18 · Mi perfil, como `Profile` del prototipo: la tarjeta con las secciones a un lado. Usuarios
 * (solo cuentas corporativas) e integraciones son del administrador de la cuenta.
 */
export function Perfil() {
  const { perfil } = useSesion();
  if (!perfil) return null;
  const admin = perfil.usuario.es_admin;
  const corporativo = perfil.cliente.tipo_persona === 'CORPORATIVO';
  const secciones = [
    { ruta: '', icono: 'person', texto: 'Mi cuenta' },
    ...(admin && corporativo ? [{ ruta: 'usuarios', icono: 'group', texto: 'Usuarios' }] : []),
    { ruta: 'notificaciones', icono: 'notifications', texto: 'Notificaciones' },
    { ruta: 'sesiones', icono: 'devices', texto: 'Sesiones' },
    ...(admin ? [{ ruta: 'integraciones', icono: 'integration_instructions', texto: 'Integraciones' }] : []),
  ];

  return (
    <div className="space-y-5">
      <Encabezado titulo="Mi perfil" />
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-[260px_1fr]">
        <aside className="h-fit min-w-0 rounded-marca border border-borde bg-superficie p-5 shadow-tarjeta">
          <div className="flex items-center gap-3 lg:flex-col lg:text-center">
            <span className="grid size-14 shrink-0 place-items-center rounded-full bg-marca text-lg font-bold text-sobre-marca">{iniciales(perfil.usuario.nombre)}</span>
            <div className="min-w-0">
              <b className="block truncate">{perfil.usuario.nombre}</b>
              <small className="block truncate text-tenue">{corporativo ? perfil.cliente.razon_social || perfil.cliente.nombre : 'Cuenta personal'}</small>
              <span className="mt-1 inline-block">
                <Insignia tono={admin ? 'marca' : 'gris'}>{admin ? 'Administrador' : 'Usuario'}</Insignia>
              </span>
            </div>
          </div>
          <nav className="mt-4 flex gap-1 overflow-x-auto border-t border-borde pt-4 lg:flex-col" aria-label="Secciones del perfil">
            {secciones.map((s) => (
              <NavLink
                key={s.ruta}
                to={s.ruta ? `/perfil/${s.ruta}` : '/perfil'}
                end
                className={({ isActive }) =>
                  `flex shrink-0 items-center gap-2 rounded-marca px-3 py-2 text-sm font-medium ${isActive ? 'bg-marca/10 text-marca-texto' : 'text-tenue hover:bg-fondo hover:text-tinta'}`
                }
              >
                <Icono nombre={s.icono} className="text-lg" /> {s.texto}
              </NavLink>
            ))}
          </nav>
        </aside>
        <section className="min-w-0">
          <Routes>
            <Route index element={<MiCuenta />} />
            <Route path="usuarios" element={admin && corporativo ? <Usuarios /> : <Navigate to="/perfil" replace />} />
            <Route path="notificaciones" element={<Notificaciones />} />
            <Route path="sesiones" element={<Sesiones />} />
            <Route path="integraciones" element={admin ? <Integraciones /> : <Navigate to="/perfil" replace />} />
          </Routes>
        </section>
      </div>
    </div>
  );
}
