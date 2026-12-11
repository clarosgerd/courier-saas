import { ENTRADAS } from '@/menu';
import { PANTALLAS } from '@/rutas';

describe('menú', () => {
  it('cada pantalla tiene su entrada en el menú y las rutas no se repiten', () => {
    const rutas = ENTRADAS.map((e) => e.ruta);
    expect(new Set(rutas).size).toBe(rutas.length);
    Object.keys(PANTALLAS).forEach((r) => expect(rutas).toContain(r));
  });

  it('la barra del celular no pasa de cinco entradas', () => {
    expect(ENTRADAS.filter((e) => e.movil).length).toBeLessThanOrEqual(5);
  });
});
