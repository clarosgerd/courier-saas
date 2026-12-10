import { useState, type FormEvent, type ReactNode } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router';
import { useSesion } from '@/auth/sesion';
import { ENTRADAS, type Entrada } from '@/menu';
import { existe } from '@/rutas';
import { useMarca } from '@comun/marca/contexto';
import { Icono } from '@comun/ui/basicos';

/** Las entradas del menú que el cliente puede usar (con pantalla, y si la cuenta no está activa, solo las permitidas). */
export function useEntradas(): Entrada[] {
  const { activa } = useSesion();
  return ENTRADAS.filter((e) => existe(e.ruta) && (activa || e.ruta === '/' || e.limitado));
}

export const iniciales = (nombre: string) =>
  nombre
    .split(' ')
    .filter(Boolean)
    .map((p) => p[0])
    .slice(0, 2)
    .join('')
    .toUpperCase();

/**
 * Layout de StageCLI (como `ClientApp` del prototipo): en escritorio, menú lateral fijo; en el
 * celular, barra superior compacta y barra de navegación inferior.
 */
export function Shell() {
  const { perfil, salir } = useSesion();
  const entradas = useEntradas();
  const { pathname } = useLocation();
  const actual = entradas.find((e) => (e.ruta === '/' ? pathname === '/' : pathname.startsWith(e.ruta)));
  const nombre = perfil?.usuario.nombre ?? '';
  // La empresa cliente debajo del nombre de quien la usa (a una persona no se le repite su nombre).
  const cuenta = perfil?.cliente.tipo_persona === 'CORPORATIVO' ? perfil.cliente.razon_social || perfil.cliente.nombre : null;

  return (
    <div className="min-h-screen">
      <aside className="fixed inset-y-0 left-0 z-30 hidden w-[248px] flex-col border-r border-borde bg-superficie lg:flex">
        <Logo />
        <nav className="flex-1 space-y-1 overflow-y-auto px-3 pb-4" aria-label="Menú principal">
          {entradas.map((e) => (
            <NavLink
              key={e.ruta}
              to={e.ruta}
              end={e.ruta === '/'}
              className={({ isActive }) => `flex items-center gap-3 rounded-marca px-3 py-2.5 text-sm ${isActive ? 'bg-marca/10 font-semibold text-marca-texto' : 'text-tinta hover:bg-fondo'}`}
            >
              <Icono nombre={e.icono} className="text-[21px]" />
              <span className="truncate">{e.titulo}</span>
            </NavLink>
          ))}
        </nav>
        <button onClick={() => salir()} className="flex items-center gap-3 px-6 py-3 text-sm text-tenue hover:bg-fondo">
          <Icono nombre="logout" /> Cerrar sesión
        </button>
        <TarjetaUsuario nombre={nombre} cuenta={cuenta} />
      </aside>

      <div className="lg:pl-[248px]">
        <header className="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-borde bg-superficie/95 px-4 backdrop-blur lg:px-6">
          <Link to="/" className="lg:hidden" aria-label="Inicio">
            <Isotipo />
          </Link>
          <span className="hidden text-sm text-tenue lg:inline">
            StageCLI{' '}
            {actual && (
              <>
                / <b className="text-tinta">{actual.titulo}</b>
              </>
            )}
          </span>
          <div className="flex-1">{existe('/envios') && <BuscarGuia />}</div>
          <span className="grid size-9 shrink-0 place-items-center rounded-full bg-marca text-sm font-semibold text-sobre-marca" title={nombre}>
            {iniciales(nombre)}
          </span>
          <button onClick={() => salir()} title="Cerrar sesión" className="rounded-marca p-2 text-tenue hover:bg-fondo lg:hidden">
            <Icono nombre="logout" />
          </button>
        </header>
        <main className="mx-auto max-w-[1200px] p-4 pb-24 lg:p-6 lg:pb-6">
          <Outlet />
        </main>
      </div>

      <BarraInferior entradas={entradas.filter((e) => e.movil)} />
    </div>
  );
}

function Isotipo() {
  const marca = useMarca();
  return marca?.isotipo_url ? (
    <img src={marca.isotipo_url} alt="" className="size-9 rounded-marca object-contain" />
  ) : (
    <span className="grid size-9 place-items-center rounded-marca bg-marca text-sobre-marca">
      <Icono nombre="local_shipping" />
    </span>
  );
}

function Logo() {
  const marca = useMarca();
  return (
    <div className="flex items-center gap-3 px-5 pt-5 pb-5">
      <Isotipo />
      <div className="min-w-0">
        <b className="block truncate">{marca?.nombre_comercial ?? 'StageCLI'}</b>
        <small className="text-xs tracking-wide text-tenue">MI CUENTA</small>
      </div>
    </div>
  );
}

function TarjetaUsuario({ nombre, cuenta }: { nombre: string; cuenta?: string | null }) {
  const contenido: ReactNode = (
    <>
      <span className="grid size-9 shrink-0 place-items-center rounded-full bg-marca/15 text-sm font-semibold text-marca-texto">{iniciales(nombre)}</span>
      <span className="min-w-0 text-left leading-tight">
        <b className="block truncate text-sm">{nombre}</b>
        {cuenta && <small className="block truncate text-xs text-tenue">{cuenta}</small>}
      </span>
    </>
  );
  const clase = 'flex items-center gap-3 border-t border-borde px-5 py-4';
  return existe('/perfil') ? (
    <Link to="/perfil" className={`${clase} hover:bg-fondo`}>
      {contenido}
    </Link>
  ) : (
    <div className={clase}>{contenido}</div>
  );
}

/** Barra de navegación del celular (se oculta en escritorio). */
function BarraInferior({ entradas }: { entradas: Entrada[] }) {
  if (entradas.length < 2) return null;
  return (
    <nav className="fixed inset-x-0 bottom-0 z-30 flex border-t border-borde bg-superficie lg:hidden" aria-label="Navegación">
      {entradas.map((e) => (
        <NavLink
          key={e.ruta}
          to={e.ruta}
          end={e.ruta === '/'}
          className={({ isActive }) => `flex flex-1 flex-col items-center gap-0.5 py-2 text-[11px] ${isActive ? 'font-semibold text-marca-texto' : 'text-tenue'}`}
        >
          <Icono nombre={e.icono} className="text-[22px]" />
          {e.corto ?? e.titulo}
        </NavLink>
      ))}
    </nav>
  );
}

/** "Buscar por número de guía" → el detalle del envío. */
export function BuscarGuia({ grande = false }: { grande?: boolean }) {
  const navigate = useNavigate();
  const [numero, setNumero] = useState('');
  const buscar = (e: FormEvent) => {
    e.preventDefault();
    const n = numero.trim();
    if (n) navigate(`/envios/${encodeURIComponent(n)}`);
  };
  return (
    <form onSubmit={buscar} role="search" className={`flex items-center gap-2 rounded-marca border border-borde bg-fondo px-3 ${grande ? 'py-3' : 'max-w-md py-2'}`}>
      <Icono nombre="search" className="text-tenue" />
      <input value={numero} onChange={(e) => setNumero(e.target.value)} placeholder="Ingresa un número de guía" aria-label="Número de guía" className="w-full bg-transparent text-sm outline-none" />
    </form>
  );
}

export function Encabezado({ titulo, subtitulo, accion }: { titulo: string; subtitulo?: string; accion?: ReactNode }) {
  return (
    <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
      <div>
        <span className="text-[11px] font-semibold tracking-wider text-tenue">STAGECLI</span>
        <h1 className="text-2xl font-bold">{titulo}</h1>
        {subtitulo && <p className="text-tenue">{subtitulo}</p>}
      </div>
      {accion}
    </div>
  );
}
