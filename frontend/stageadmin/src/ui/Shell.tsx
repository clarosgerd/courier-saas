import { useState } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router';
import { useSesion } from '@/auth/sesion';
import { ENTRADAS, SECCIONES } from '@/menu';
import { useMarca } from '@/marca/contexto';
import { Icono } from './basicos';

/** Layout de StageADMIN (como `InternalApp` del prototipo): menú lateral contraíble y barra superior. */
export function Shell() {
  const { perfil, puede, salir } = useSesion();
  const marca = useMarca();
  const [contraido, setContraido] = useState(() => localStorage.getItem('stageadmin.menu') === 'contraido');
  const { pathname } = useLocation();
  const actual = ENTRADAS.find((e) => puede(e.permiso) && (e.ruta === '/' ? pathname === '/' : pathname.startsWith(e.ruta)));
  const iniciales = (perfil?.name ?? '')
    .split(' ')
    .map((p) => p[0])
    .slice(0, 2)
    .join('')
    .toUpperCase();

  const alternar = () => {
    localStorage.setItem('stageadmin.menu', contraido ? 'abierto' : 'contraido');
    setContraido(!contraido);
  };

  return (
    <div className="min-h-screen">
      <aside className={`fixed inset-y-0 left-0 z-30 flex flex-col border-r border-borde bg-superficie transition-all ${contraido ? 'w-[76px]' : 'w-[246px]'}`}>
        <div className="flex items-center gap-3 px-4 pt-5 pb-4">
          {marca?.isotipo_url ? (
            <img src={marca.isotipo_url} alt="" className="size-9 rounded-marca object-contain" />
          ) : (
            <span className="grid size-9 place-items-center rounded-marca bg-marca text-sobre-marca">
              <Icono nombre="local_shipping" />
            </span>
          )}
          {!contraido && (
            <div className="min-w-0">
              <b className="block truncate">{marca?.nombre_comercial ?? 'StageADMIN'}</b>
              <small className="text-xs tracking-wide text-tenue">ADMINISTRACIÓN</small>
            </div>
          )}
        </div>
        <nav className="flex-1 space-y-4 overflow-y-auto px-3 pb-4">
          {SECCIONES.map((s) => {
            const visibles = s.entradas.filter((e) => puede(e.permiso));
            if (!visibles.length) return null;
            return (
              <div key={s.titulo}>
                {!contraido && <p className="mb-1 px-2 text-[11px] font-semibold tracking-wider text-tenue uppercase">{s.titulo}</p>}
                {visibles.map((e) =>
                  e.listo ? (
                    <NavLink
                      key={e.ruta}
                      to={e.ruta}
                      end={e.ruta === '/'}
                      title={e.titulo}
                      className={({ isActive }) =>
                        `flex items-center gap-3 rounded-marca px-2 py-2 text-sm ${isActive ? 'bg-marca/10 font-semibold text-marca-texto' : 'text-tinta hover:bg-fondo'}`
                      }
                    >
                      <Icono nombre={e.icono} className="text-[21px]" />
                      {!contraido && <span className="truncate">{e.titulo}</span>}
                    </NavLink>
                  ) : (
                    <span key={e.ruta} title={`${e.titulo} · próximamente`} className="flex cursor-default items-center gap-3 rounded-marca px-2 py-2 text-sm text-tenue/60">
                      <Icono nombre={e.icono} className="text-[21px]" />
                      {!contraido && (
                        <>
                          <span className="truncate">{e.titulo}</span>
                          <small className="ml-auto text-[10px] uppercase">pronto</small>
                        </>
                      )}
                    </span>
                  ),
                )}
              </div>
            );
          })}
        </nav>
        <button onClick={alternar} className="flex items-center gap-3 border-t border-borde px-5 py-3 text-sm text-tenue hover:bg-fondo">
          <Icono nombre={contraido ? 'keyboard_double_arrow_right' : 'keyboard_double_arrow_left'} />
          {!contraido && 'Contraer menú'}
        </button>
      </aside>

      <div className={`transition-all ${contraido ? 'pl-[76px]' : 'pl-[246px]'}`}>
        <header className="sticky top-0 z-20 flex h-16 items-center justify-between gap-4 border-b border-borde bg-superficie/95 px-6 backdrop-blur">
          <span className="text-sm text-tenue">
            StageADMIN {actual && <>/ <b className="text-tinta">{actual.titulo}</b></>}
          </span>
          <div className="flex items-center gap-3">
            <span className="grid size-9 place-items-center rounded-full bg-marca text-sm font-semibold text-sobre-marca">{iniciales}</span>
            <div className="hidden leading-tight sm:block">
              <b className="block text-sm">{perfil?.name}</b>
              <small className="text-xs text-tenue">{perfil?.email}</small>
            </div>
            <button onClick={() => salir()} title="Salir" className="rounded-marca p-2 text-tenue hover:bg-fondo">
              <Icono nombre="logout" />
            </button>
          </div>
        </header>
        <main className="mx-auto max-w-[1400px] p-6">
          <Outlet />
        </main>
      </div>
    </div>
  );
}

export function Encabezado({ titulo, subtitulo, accion }: { titulo: string; subtitulo?: string; accion?: React.ReactNode }) {
  return (
    <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 className="text-2xl font-bold">{titulo}</h1>
        {subtitulo && <p className="text-tenue">{subtitulo}</p>}
      </div>
      {accion}
    </div>
  );
}
