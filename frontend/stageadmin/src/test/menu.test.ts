import { describe, expect, it } from 'vitest';
import { ENTRADAS } from '@/menu';
import { PANTALLAS } from '@/rutas';

describe('Menú', () => {
  it('cada entrada del menú tiene su pantalla y no hay pantallas sueltas', () => {
    const rutas = ENTRADAS.map((e) => e.ruta).filter((r) => r !== '/');
    expect(rutas.filter((r) => !PANTALLAS[r])).toEqual([]);
    expect(Object.keys(PANTALLAS).filter((r) => !rutas.includes(r))).toEqual([]);
    expect(new Set(rutas).size).toBe(rutas.length);
  });
});
