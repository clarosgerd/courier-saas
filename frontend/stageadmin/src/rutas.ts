import type { ComponentType } from 'react';
import { Activos } from '@/pantallas/activos/Activos';
import { Almacenes } from '@/pantallas/almacenes/Almacenes';
import { Bandeja } from '@/pantallas/excepciones/Bandeja';
import { Caja } from '@/pantallas/caja/Caja';
import { Clientes } from '@/pantallas/clientes/Clientes';
import { CuentasCorrientes } from '@/pantallas/cuentas/CuentasCorrientes';
import { Cupones } from '@/pantallas/cupones/Cupones';
import { EmpresaParametros } from '@/pantallas/empresa/Empresa';
import { CodigosSin } from '@/pantallas/facturas/CodigosSin';
import { Facturas } from '@/pantallas/facturas/Facturas';
import { Feriados } from '@/pantallas/feriados/Feriados';
import { Flota } from '@/pantallas/flota/Flota';
import { Liquidaciones } from '@/pantallas/liquidaciones/Liquidaciones';
import { Marca } from '@/pantallas/marca/Marca';
import { Mensajes } from '@/pantallas/mensajes/Mensajes';
import { Mostrador } from '@/pantallas/mostrador/Mostrador';
import { Numeracion } from '@/pantallas/numeracion/Numeracion';
import { Personal } from '@/pantallas/personal/Personal';
import { Plantillas } from '@/pantallas/plantillas/Plantillas';
import { Recargos } from '@/pantallas/recargos/Recargos';
import { Reclamos } from '@/pantallas/reclamos/Reclamos';
import { Reglas } from '@/pantallas/excepciones/Reglas';
import { Reportes } from '@/pantallas/reportes/Reportes';
import { Servicios } from '@/pantallas/servicios/Servicios';
import { SitioWeb } from '@/pantallas/sitio/Sitio';
import { Stickers } from '@/pantallas/stickers/Stickers';
import { Sucursales } from '@/pantallas/sucursales/Sucursales';
import { Talonarios } from '@/pantallas/talonarios/Talonarios';
import { Tarifarios } from '@/pantallas/tarifarios/Tarifarios';
import { UsuariosRoles } from '@/pantallas/usuarios/Usuarios';
import { ZonasReparto } from '@/pantallas/zonas/ZonasReparto';

/** Pantalla de cada ruta del menú (`src/menu.ts`), salvo el tablero (`/`), que es la portada. */
export const PANTALLAS: Record<string, ComponentType> = {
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
  '/facturacion-sin': CodigosSin,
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
