import { describe, expect, it } from 'vitest';
import { diaCorto, enLaPaz, fechaHora, fechaNum, hora, momento } from '@comun/ui/formato';

/** Convención de fechas de la API: sin zona = hora de La Paz; con zona = instante (se convierte). */
describe('fechas en hora de La Paz', () => {
  it('un instante con zona se pasa a La Paz (UTC−4), también de un día al anterior', () => {
    expect(enLaPaz('2026-12-11T03:54:55+00:00')).toEqual({ fecha: '2026-12-10', hora: '23:54' });
    expect(enLaPaz('2026-12-09T18:42:16Z')).toEqual({ fecha: '2026-12-09', hora: '14:42' });
    expect(enLaPaz('2026-12-11T03:54:55.000000Z')).toEqual({ fecha: '2026-12-10', hora: '23:54' });
    expect(enLaPaz('2026-12-09 20:40:00+00')).toEqual({ fecha: '2026-12-09', hora: '16:40' });
  });

  it('sin zona se muestra tal cual (hora de pared o ya convertida)', () => {
    expect(enLaPaz('2026-12-09 20:40')).toEqual({ fecha: '2026-12-09', hora: '20:40' });
    expect(enLaPaz('2026-12-09T08:00:00')).toEqual({ fecha: '2026-12-09', hora: '08:00' });
    expect(enLaPaz('2026-12-08')).toEqual({ fecha: '2026-12-08', hora: null });
  });

  it('los formatos usan la fecha y la hora de La Paz', () => {
    const noche = '2026-12-11T03:54:55+00:00';
    expect(fechaNum(noche)).toBe('10/12/2026');
    expect(fechaHora(noche)).toBe('10/12 23:54');
    expect(fechaHora(noche, { anio: true })).toBe('10/12/2026 23:54');
    expect(fechaHora(null, { vacio: 'Nunca' })).toBe('Nunca');
    expect(hora(noche)).toBe('23:54');
    expect(diaCorto(noche)).toMatch(/^10 dic/);
    expect(momento(noche)).toMatch(/^10 dic.*, 23:54$/);
    expect(momento('2026-12-08')).toMatch(/^08 dic/);
  });
});
