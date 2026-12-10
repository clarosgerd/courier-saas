import { describe, expect, it } from 'vitest';
import { aplicarMarca, type Marca } from '@comun/marca/marca';

describe('marca de la empresa', () => {
  it('aplica colores, radio y tipografía como variables CSS', () => {
    const raiz = document.createElement('div');
    aplicarMarca(
      {
        nombre_comercial: 'BC&Plus',
        logo_horizontal_url: null,
        isotipo_url: null,
        favicon_url: null,
        fondo_ingreso_url: null,
        colores: { primario: { hex: '#F2C200', para_textos: '#8A6E00' }, secundario: null, acento: null },
        tipografia: 'POPPINS',
        estilo_bordes: 'REDONDEADO',
      } satisfies Marca,
      raiz,
    );
    expect(raiz.style.getPropertyValue('--brand-primary')).toBe('#F2C200');
    expect(raiz.style.getPropertyValue('--brand-primary-text')).toBe('#8A6E00');
    // Amarillo claro: el texto encima va oscuro.
    expect(raiz.style.getPropertyValue('--brand-on-primary')).toBe('#1f2933');
    expect(raiz.style.getPropertyValue('--brand-radius')).toBe('14px');
    expect(raiz.style.getPropertyValue('--brand-font')).toContain('Poppins');
    expect(document.title).toBe('BC&Plus · StageADMIN');
  });
});
