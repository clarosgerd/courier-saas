import { Navigate, Route, Routes } from 'react-router';
import { useSesion } from '@/auth/sesion';
import { ENTRADAS } from '@/menu';
import { PANTALLAS } from '@/rutas';
import { CambiarPassword } from '@/pantallas/acceso/CambiarPassword';
import { Ingreso } from '@/pantallas/acceso/Ingreso';
import { Tablero } from '@/pantallas/tablero/Tablero';
import { Cargando, Vacio } from '@comun/ui/basicos';
import { Shell } from '@/ui/Shell';

export function App() {
  const { perfil, cargando, puede } = useSesion();

  if (cargando) return <Cargando texto="Entrando…" />;
  if (!perfil) return <Ingreso />;
  if (perfil.debe_cambiar_password) return <CambiarPassword />;

  return (
    <Routes>
      <Route element={<Shell />}>
        <Route index element={puede('tablero.ver') ? <Tablero /> : <Bienvenida />} />
        {ENTRADAS.filter((e) => e.ruta !== '/' && PANTALLAS[e.ruta] && puede(e.permiso)).map((e) => {
          const P = PANTALLAS[e.ruta];
          return <Route key={e.ruta} path={`${e.ruta.slice(1)}/*`} element={<P />} />;
        })}
        <Route path="*" element={<Navigate to="/" replace />} />
      </Route>
    </Routes>
  );
}

function Bienvenida() {
  return <Vacio icono="waving_hand" texto="Elegí una opción del menú." />;
}
