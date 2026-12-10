import type { ComponentType } from 'react';
import { Inicio } from '@/pantallas/inicio/Inicio';

/** Pantalla de cada entrada del menú (las que todavía no existen no se muestran). */
export const PANTALLAS: Record<string, ComponentType> = {
  '/': Inicio,
};

/** Hay pantalla para esa ruta (para mostrar enlaces solo cuando llevan a algo). */
export const existe = (ruta: string) => ruta in PANTALLAS;
