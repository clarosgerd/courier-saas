import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const empresa = {
  id: 'demo',
  nombre: 'Empresa Demo',
  sigla: 'EMP',
  dominio: 'demo.test',
  estado: 'active',
  plan: null,
  logo_url: null,
  color_primario: null,
  datos: { razon_social: null, nit: null, direccion: null, telefono: null, email: null },
  operacion: { hora_corte_recojos: '17:00', intentos_max_entrega: 3, exigir_dispositivo: false },
  clientes: { alta_persona: 'automatica', alta_corporativo: 'aprobacion' },
  integraciones: { facturacion_sin: true, qr: false, whatsapp: false },
};

describe('ADM-02 Empresa y parámetros', () => {
  it('marca el período de prueba en el recuadro del plan', async () => {
    montarLogueado('/empresa', { 'GET /api/admin/empresa': () => json({ data: { ...empresa, estado: 'trial' } }) });
    const plan = (await screen.findByRole('heading', { name: 'Plan' })).closest('section')!;
    expect(within(plan).getByText('Período de prueba')).toBeInTheDocument();
  });

  it('guarda un grupo de parámetros y muestra el error del campo', async () => {
    let intentos = 0;
    const llamadas = montarLogueado('/empresa', {
      'GET /api/admin/empresa': () => json({ data: empresa }),
      'PATCH /api/admin/empresa': () =>
        ++intentos === 1 ? json({ message: 'Error', errors: { 'operacion.intentos_max_entrega': ['Tiene que ser al menos 1.'] } }, 422) : json({ data: empresa }),
    });
    await userEvent.click(await screen.findByRole('tab', { name: 'Operación' }));
    const intentosMax = await screen.findByLabelText('Intentos máximos de entrega');
    await userEvent.clear(intentosMax);
    await userEvent.type(intentosMax, '0');
    const panel = intentosMax.closest('section')!;
    await userEvent.click(within(panel).getByRole('button', { name: 'Guardar' }));

    expect(await screen.findByText('Tiene que ser al menos 1.')).toBeInTheDocument();
    const patch = llamadas.find((l) => l.clave === 'PATCH /api/admin/empresa');
    expect(patch?.cuerpo).toMatchObject({ operacion: { intentos_max_entrega: 0, hora_corte_recojos: '17:00' } });
    expect(Object.keys(patch!.cuerpo as object)).toEqual(['operacion']);
  });
});

describe('ADM-03 Sucursales', () => {
  it('crea una sucursal con ciudad y horario de lunes a sábado', async () => {
    const llamadas = montarLogueado('/sucursales', {
      'GET /api/admin/sucursales': () => json({ data: [] }),
      'GET /api/admin/catalogos': () => json({ data: { ciudades: [{ id: 2, codigo: 'VVI', nombre: 'Santa Cruz', departamento: 'Santa Cruz' }] } }),
      'POST /api/admin/sucursales': () => json({ data: {} }, 201),
    });
    await userEvent.click(await screen.findByRole('button', { name: /Nueva sucursal/ }));
    await userEvent.type(screen.getByLabelText('Sigla (3 letras) *'), 'scz');
    await userEvent.type(screen.getByLabelText('Nombre *'), 'Santa Cruz Centro');
    await waitFor(() => expect(screen.getByRole('option', { name: 'Santa Cruz (Santa Cruz)' })).toBeInTheDocument());
    await userEvent.selectOptions(screen.getByLabelText('Ciudad *'), '2');
    await userEvent.type(screen.getByLabelText('Dirección *'), 'Av. Cañoto 123');
    await userEvent.click(screen.getByRole('button', { name: 'Usar lunes a sábado típico' }));
    await userEvent.click(screen.getByRole('button', { name: /Guardar/ }));

    await waitFor(() => expect(llamadas.some((l) => l.clave === 'POST /api/admin/sucursales')).toBe(true));
    const cuerpo = llamadas.find((l) => l.clave === 'POST /api/admin/sucursales')!.cuerpo as Record<string, unknown>;
    expect(cuerpo).toMatchObject({ abreviatura: 'SCZ', nombre: 'Santa Cruz Centro', ciudad_id: 2, tipo: 'OFICINA', telefono: null });
    expect(cuerpo.horarios).toHaveLength(6);
    expect(cuerpo.horarios).toContainEqual({ dia_semana: 6, desde: '09:00', hasta: '13:00' });
  });
});

describe('Feriados', () => {
  it('importa los de Bolivia del año y avisa cuántos agregó', async () => {
    const anio = new Date().getFullYear();
    const llamadas = montarLogueado('/feriados', {
      'GET /api/admin/feriados': () => json({ data: [], departamentos: ['La Paz', 'Santa Cruz'] }),
      'POST /api/admin/feriados/importar': () => json({ data: { anio, agregados: 20, ya_estaban: 0 } }),
    });
    await userEvent.click(await screen.findByRole('button', { name: new RegExp(`Importar los de Bolivia ${anio}`) }));
    expect(await screen.findByText(`Feriados de ${anio}: 20 agregados`)).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/admin/feriados/importar')?.cuerpo).toEqual({ anio });
  });
});

describe('ADM-18 Numeración', () => {
  it('avisa los rangos por agotarse', async () => {
    montarLogueado('/numeracion', {
      'GET /api/admin/numeracion': () =>
        json({
          data: [{ id: 1, tipo: 'GUIA', sucursal: null, dispositivo: null, desde: 1, hasta: 100, siguiente: 91, disponibles: 10, consumido_pct: 90, agotado: false, alerta: true, activo: true }],
          meta: { tipos: ['GUIA'], umbral_alerta_pct: 80, en_alerta: 1 },
        }),
    });
    expect(await screen.findByText(/1 rango\(s\) pasaron el 80% de uso/)).toBeInTheDocument();
    expect(screen.getByText('Por agotarse')).toBeInTheDocument();
  });
});

describe('permisos', () => {
  it('sin empresa.configurar la ruta no existe y vuelve al inicio', async () => {
    montarLogueado('/empresa', {}, ['caja.gestionar']);
    await waitFor(() => expect(screen.queryByRole('tab', { name: 'Operación' })).not.toBeInTheDocument());
    expect(await screen.findByText('Elegí una opción del menú.')).toBeInTheDocument();
  });
});
