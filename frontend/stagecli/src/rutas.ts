import type { ComponentType } from 'react';
import { CargaMasiva } from '@/pantallas/carga/CargaMasiva';
import { Casillero } from '@/pantallas/casillero/Casillero';
import { Cotizar } from '@/pantallas/cotizar/Cotizar';
import { Enviar } from '@/pantallas/enviar/Enviar';
import { Envios } from '@/pantallas/envios/Envios';
import { Inicio } from '@/pantallas/inicio/Inicio';
import { Libreta } from '@/pantallas/libreta/Libreta';
import { Pagos } from '@/pantallas/pagos/Pagos';
import { Perfil } from '@/pantallas/perfil/Perfil';
import { Reclamos } from '@/pantallas/reclamos/Reclamos';
import { Recojos } from '@/pantallas/recojos/Recojos';
import { Servicios } from '@/pantallas/servicios/Servicios';

/** Pantalla de cada entrada del menú (las que todavía no existen no se muestran). */
export const PANTALLAS: Record<string, ComponentType> = {
  '/': Inicio,
  '/enviar': Enviar,
  '/cotizar': Cotizar,
  '/envios': Envios,
  '/recojos': Recojos,
  '/carga-masiva': CargaMasiva,
  '/casillero': Casillero,
  '/pagos': Pagos,
  '/libreta': Libreta,
  '/reclamos': Reclamos,
  '/servicios': Servicios,
  '/perfil': Perfil,
};

/** Hay pantalla para esa ruta (para mostrar enlaces solo cuando llevan a algo). */
export const existe = (ruta: string) => ruta in PANTALLAS;
