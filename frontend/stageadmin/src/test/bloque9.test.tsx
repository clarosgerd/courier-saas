import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado, perfil } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const llamada = (ll: { clave: string; cuerpo: unknown }[], clave: string) => ll.find((l) => l.clave === clave)?.cuerpo;

const talonario = {
  id: 2,
  sucursal: { id: 8, abreviatura: 'SRE', nombre: 'Sucre', tipo: 'OFICINA' },
  desde: 500,
  hasta: 549,
  cantidad: 50,
  entregado_a: 'María Choque',
  entregado_en: '2026-12-04',
  usados: 10,
  avance: 0.2,
  impreso: false,
  anulado: false,
  motivo_anulacion: null,
};

describe('ADM-26 Talonarios y agencias', () => {
  it('crea un talonario con el rango propuesto para una sucursal del usuario', async () => {
    const ll = montarLogueado(
      '/talonarios',
      {
        'GET /api/me': () => json(perfil(['talonarios.gestionar'], { sucursales: [{ id: 8, abreviatura: 'SRE', nombre: 'Sucre' }] })),
        'GET /api/admin/talonarios': () => json({ data: [talonario] }),
        'GET /api/admin/talonarios/propuesta': (req) => {
          const n = Number(new URL(req.url).searchParams.get('cantidad'));
          return json({ data: { desde: 550, hasta: 549 + n, cantidad: n } });
        },
        'POST /api/admin/talonarios': () => json({ data: { ...talonario, id: 3, desde: 550, hasta: 649 } }, 201),
      },
      ['talonarios.gestionar'],
    );
    expect(await screen.findByText('500 a 549')).toBeInTheDocument();
    expect(screen.getByText('10 de 50')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Nuevo talonario' }));
    const dlg = await screen.findByRole('dialog', { name: 'Nuevo talonario' });
    await userEvent.selectOptions(within(dlg).getByLabelText('Sucursal o agencia *'), '8');
    await userEvent.clear(within(dlg).getByLabelText('Cantidad de guías *'));
    await userEvent.type(within(dlg).getByLabelText('Cantidad de guías *'), '100');
    await waitFor(() => expect(within(dlg).getByText('649')).toBeInTheDocument(), { timeout: 2000 });
    await userEvent.type(within(dlg).getByLabelText('Entregado a *'), 'Juan Flores');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Crear talonario' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/talonarios')).toEqual({ sucursal_id: 8, cantidad: 100, entregado_a: 'Juan Flores', desde: null }));
    expect(ll.some((l) => l.clave === 'GET /api/admin/sucursales')).toBe(false);
  });

  it('anula un talonario con motivo', async () => {
    const ll = montarLogueado(
      '/talonarios',
      {
        'GET /api/admin/talonarios': () => json({ data: [talonario] }),
        'GET /api/admin/sucursales': () => json({ data: [] }),
        'POST /api/admin/talonarios/2/anular': () => json({ data: { ...talonario, anulado: true } }),
      },
      ['talonarios.gestionar', 'empresa.configurar'],
    );
    await userEvent.click(await screen.findByRole('button', { name: 'Anular talonario 500' }));
    const dlg = await screen.findByRole('dialog', { name: 'Anular talonario 500 a 549' });
    await userEvent.type(within(dlg).getByLabelText('Motivo *'), 'Talonario extraviado');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Anular' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/talonarios/2/anular')).toEqual({ motivo: 'Talonario extraviado' }));
  });

  it('cambia la comisión de una agencia y muestra el reporte del mes', async () => {
    const agencia = {
      id: 9,
      abreviatura: 'PTI',
      nombre: 'Agencia Potosí',
      activa: true,
      comision_vigente: { id: 1, porcentaje: 10, monto_por_guia: 0, vigente_desde: '2026-12-01', vigente_hasta: null },
      historial: [{ id: 1, porcentaje: 10, monto_por_guia: 0, vigente_desde: '2026-12-01', vigente_hasta: null }],
    };
    const ll = montarLogueado(
      '/talonarios',
      {
        'GET /api/admin/talonarios': () => json({ data: [] }),
        'GET /api/admin/agencias': () => json({ data: [agencia] }),
        'GET /api/admin/agencias/reporte': () =>
          json({
            data: {
              mes: '2026-12',
              nota: 'Solo guías registradas antes de despachar.',
              agencias: [{ sucursal_id: 9, abreviatura: 'PTI', nombre: 'Agencia Potosí', guias: 12, ventas: 480, comision: 48 }],
              total_comision: 48,
            },
          }),
        'POST /api/admin/agencias/9/comisiones': () => json({ data: agencia }, 201),
      },
      ['talonarios.gestionar'],
    );
    await userEvent.click(await screen.findByRole('tab', { name: 'Agencias y comisiones' }));
    expect(await screen.findByText('10% de la venta')).toBeInTheDocument();
    expect(await screen.findByText('Solo guías registradas antes de despachar.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Cambiar comisión' }));
    const dlg = await screen.findByRole('dialog', { name: 'Comisión de Agencia Potosí' });
    await userEvent.type(within(dlg).getByLabelText('Monto por guía (Bs)'), '3');
    await userEvent.clear(within(dlg).getByLabelText('Vigente desde *'));
    await userEvent.type(within(dlg).getByLabelText('Vigente desde *'), '2027-01-01');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Guardar comisión' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/agencias/9/comisiones')).toEqual({ porcentaje: null, monto_por_guia: 3, vigente_desde: '2027-01-01', vigente_hasta: null }));
  });
});

const lote = {
  id: 4,
  numero: 1,
  formato: '10X10',
  serie_desde: 1,
  serie_hasta: 1000,
  cantidad: 1000,
  por_rollo: 500,
  primer_codigo: 'EMP-E000000001-1',
  ultimo_codigo: 'EMP-E000001000-6',
  proveedor: 'Imprenta Andina',
  costo_total: 350,
  estado: 'BORRADOR',
  creado_en: '2026-12-09 10:00',
  enviado_en: null,
  recibido_en: null,
  observaciones: null,
  rollos: { total: 0, en_almacen: 0, asignados: 0, agotados: 0, perdidos: 0 },
  usados: 0,
  disponibles: 0,
};
const rollo = {
  id: 7,
  codigo: 'R1-001',
  lote_id: 4,
  desde: 'EMP-E000000001-1',
  hasta: 'EMP-E000000500-3',
  estado: 'EN_ALMACEN',
  usados: 0,
  disponibles: 500,
  total: 500,
  asignado_a: null,
  asignado_en: null,
  observacion: null,
};

describe('ADM-27 Stickers prenumerados', () => {
  const base = () => ({
    'GET /api/admin/stickers/consumo': () => json({ data: { lotes: [], rollos_en_almacen: 0, rollos_minimos: 2, alerta: 'Quedan 0 rollos en almacén: haz un pedido nuevo.' } }),
    'GET /api/admin/stickers/lotes': () => json({ data: [lote] }),
    'GET /api/admin/stickers/lotes/4': () => json({ data: { ...lote, rollos_detalle: [] } }),
  });

  it('pide un lote nuevo y lo envía a la imprenta', async () => {
    const ll = montarLogueado(
      '/stickers',
      {
        ...base(),
        'GET /api/admin/stickers/lotes/propuesta': () => json({ data: { serie_desde: 1001, serie_hasta: 3000, primer_codigo: 'EMP-E000001001-0', ultimo_codigo: 'EMP-E000003000-4' } }),
        'POST /api/admin/stickers/lotes': () => json({ data: lote }, 201),
        'POST /api/admin/stickers/lotes/4/enviar': () => json({ data: { ...lote, estado: 'EN_IMPRENTA' } }),
      },
      ['stickers.gestionar'],
    );
    expect(await screen.findByText(/Quedan 0 rollos/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Nuevo pedido' }));
    const dlg = await screen.findByRole('dialog', { name: 'Nuevo pedido de stickers' });
    await userEvent.clear(within(dlg).getByLabelText('Cantidad *'));
    await userEvent.type(within(dlg).getByLabelText('Cantidad *'), '2000');
    expect(await within(dlg).findByText('EMP-E000003000-4', {}, { timeout: 2000 })).toBeInTheDocument();
    expect(within(dlg).getByText(/en 4 rollos/)).toBeInTheDocument();
    await userEvent.type(within(dlg).getByLabelText('Imprenta'), 'Imprenta Andina');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Crear pedido' }));
    await waitFor(() =>
      expect(llamada(ll, 'POST /api/admin/stickers/lotes')).toEqual({ formato: '10X10', cantidad: 2000, por_rollo: 500, proveedor: 'Imprenta Andina', costo_total: null, observaciones: null }),
    );
    const ficha = await screen.findByRole('dialog', { name: 'Lote N° 1' });
    await userEvent.click(await within(ficha).findByRole('button', { name: 'Enviar a la imprenta' }));
    await waitFor(() => expect(ll.some((l) => l.clave === 'POST /api/admin/stickers/lotes/4/enviar')).toBe(true));
  });

  it('asigna un rollo a una sucursal cuando no puede ver el personal', async () => {
    const ll = montarLogueado(
      '/stickers',
      {
        ...base(),
        'GET /api/me': () => json(perfil(['stickers.gestionar'], { sucursales: [{ id: 3, abreviatura: 'LPZ', nombre: 'La Paz Central' }] })),
        'GET /api/admin/stickers/rollos': () => json({ data: [rollo] }),
        'POST /api/admin/stickers/rollos/7/asignar': () => json({ data: { ...rollo, estado: 'ASIGNADO' } }),
      },
      ['stickers.gestionar'],
    );
    await userEvent.click(await screen.findByRole('tab', { name: 'Rollos' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Asignar R1-001' }));
    const dlg = await screen.findByRole('dialog', { name: 'Asignar rollo R1-001' });
    expect(within(dlg).queryByRole('option', { name: 'Un mensajero' })).not.toBeInTheDocument();
    await userEvent.selectOptions(within(dlg).getByLabelText('Sucursal'), '3');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Asignar' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/stickers/rollos/7/asignar')).toEqual({ sucursal_id: 3 }));
    expect(ll.some((l) => l.clave === 'GET /api/admin/personal')).toBe(false);
  });
});
