import type { ComponentType } from 'react';
import { Cotizar } from '@/pantallas/cotizar/Cotizar';
import { Enviar } from '@/pantallas/enviar/Enviar';
import { Inicio } from '@/pantallas/inicio/Inicio';

/** Pantalla de cada entrada del menú (las que todavía no existen no se muestran). */
export const PANTALLAS: Record<string, ComponentType> = {
  '/': Inicio,
  '/enviar': Enviar,
  '/cotizar': Cotizar,
};

/** Hay pantalla para esa ruta (para mostrar enlaces solo cuando llevan a algo). */
export const existe = (ruta: string) => ruta in PANTALLAS;
