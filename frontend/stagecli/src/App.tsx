import { Navigate, Route, Routes } from 'react-router';
import { useSesion } from '@/auth/sesion';
import { PANTALLAS } from '@/rutas';
import { Ingreso } from '@/pantallas/acceso/Ingreso';
import { Registro } from '@/pantallas/acceso/Registro';
import { CuentaNoActiva } from '@/pantallas/cuenta/CuentaNoActiva';
import { Inicio } from '@/pantallas/inicio/Inicio';
import { Shell, useEntradas } from '@/ui/Shell';
import { Cargando } from '@comun/ui/basicos';

export function App() {
  const { perfil, cargando, activa } = useSesion();
  const entradas = useEntradas();

  if (cargando) return <Cargando texto="Entrando…" />;

  if (!perfil)
    return (
      <Routes>
        <Route path="registro" element={<Registro />} />
        <Route path="*" element={<Ingreso />} />
      </Routes>
    );

  return (
    <Routes>
      <Route element={<Shell />}>
        <Route index element={activa ? <Inicio /> : <CuentaNoActiva />} />
        {entradas
          .filter((e) => e.ruta !== '/')
          .map((e) => {
            const P = PANTALLAS[e.ruta];
            return <Route key={e.ruta} path={`${e.ruta.slice(1)}/*`} element={<P />} />;
          })}
        {/* /ingreso, /registro y lo desconocido: al inicio. */}
        <Route path="*" element={<Navigate to="/" replace />} />
      </Route>
    </Routes>
  );
}
