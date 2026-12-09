import type { ComponentType } from 'react';
import { Navigate, Route, Routes } from 'react-router';
import { useSesion } from '@/auth/sesion';
import { ENTRADAS } from '@/menu';
import { CambiarPassword } from '@/pantallas/acceso/CambiarPassword';
import { Ingreso } from '@/pantallas/acceso/Ingreso';
import { Activos } from '@/pantallas/activos/Activos';
import { Almacenes } from '@/pantallas/almacenes/Almacenes';
import { Caja } from '@/pantallas/caja/Caja';
import { Clientes } from '@/pantallas/clientes/Clientes';
import { CuentasCorrientes } from '@/pantallas/cuentas/CuentasCorrientes';
import { Cupones } from '@/pantallas/cupones/Cupones';
import { EmpresaParametros } from '@/pantallas/empresa/Empresa';
import { Facturas } from '@/pantallas/facturas/Facturas';
import { Feriados } from '@/pantallas/feriados/Feriados';
import { Flota } from '@/pantallas/flota/Flota';
import { Liquidaciones } from '@/pantallas/liquidaciones/Liquidaciones';
import { Mostrador } from '@/pantallas/mostrador/Mostrador';
import { Bandeja } from '@/pantallas/excepciones/Bandeja';
import { Reglas } from '@/pantallas/excepciones/Reglas';
import { Plantillas } from '@/pantallas/plantillas/Plantillas';
import { Marca } from '@/pantallas/marca/Marca';
import { Mensajes } from '@/pantallas/mensajes/Mensajes';
import { Reclamos } from '@/pantallas/reclamos/Reclamos';
import { SitioWeb } from '@/pantallas/sitio/Sitio';
import { Stickers } from '@/pantallas/stickers/Stickers';
import { Talonarios } from '@/pantallas/talonarios/Talonarios';
import { Reportes } from '@/pantallas/reportes/Reportes';
import { Numeracion } from '@/pantallas/numeracion/Numeracion';
import { Personal } from '@/pantallas/personal/Personal';
import { Recargos } from '@/pantallas/recargos/Recargos';
import { Servicios } from '@/pantallas/servicios/Servicios';
import { Sucursales } from '@/pantallas/sucursales/Sucursales';
import { Tablero } from '@/pantallas/tablero/Tablero';
import { Tarifarios } from '@/pantallas/tarifarios/Tarifarios';
import { UsuariosRoles } from '@/pantallas/usuarios/Usuarios';
import { ZonasReparto } from '@/pantallas/zonas/ZonasReparto';
import { Cargando, Vacio } from '@/ui/basicos';
import { Shell } from '@/ui/Shell';

/** Pantalla de cada ruta del menú (las que todavía no existen no están acá). */
const PANTALLAS: Record<string, ComponentType> = {
  '/empresa': EmpresaParametros,
  '/sucursales': Sucursales,
  '/zonas-reparto': ZonasReparto,
  '/almacenes': Almacenes,
  '/feriados': Feriados,
  '/numeracion': Numeracion,
  '/usuarios': UsuariosRoles,
  '/personal': Personal,
  '/flota': Flota,
  '/activos': Activos,
  '/servicios': Servicios,
  '/tarifarios': Tarifarios,
  '/recargos': Recargos,
  '/clientes': Clientes,
  '/cupones': Cupones,
  '/caja': Caja,
  '/cuentas-corrientes': CuentasCorrientes,
  '/facturas': Facturas,
  '/liquidaciones': Liquidaciones,
  '/mostrador': Mostrador,
  '/plantillas': Plantillas,
  '/excepciones': Reglas,
  '/bandeja-excepciones': Bandeja,
  '/reclamos': Reclamos,
  '/mensajes': Mensajes,
  '/marca': Marca,
  '/sitio': SitioWeb,
  '/talonarios': Talonarios,
  '/stickers': Stickers,
  '/reportes': Reportes,
};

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
