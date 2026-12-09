import { screen, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado } from './utiles';

afterEach(() => vi.unstubAllGlobals());

// Respuesta real del tablero de la demo (sin el bloque `empresa`, que cambia en cada prueba).
const BASE = {
  periodo: { desde: '2026-12-03', hasta: '2026-12-09', dias: 7, anterior: { desde: '2026-11-26', hasta: '2026-12-02' } },
  kpis: {
    envios: { valor: 16, anterior: 0, variacion_pct: null },
    ventas: { valor: 690, anterior: 0, variacion_pct: null },
    entrega_a_tiempo_pct: { valor: null, medidas: 0 },
    entrega_primer_intento_pct: { valor: null, entregadas: 0 },
    dano_perdida_pct: { valor: 0, reclamos: 0 },
    reclamos_abiertos: { valor: 0 },
    costo_por_parada: { valor: null, nota: 'No disponible: el sistema todavía no registra costos de flota (combustible, sueldos, mantenimiento).' },
    calificacion_promedio: { valor: null },
  },
  graficos: {
    envios_por_dia: [
      { fecha: '2026-12-03', envios: 0, envios_periodo_anterior: 0 },
      { fecha: '2026-12-04', envios: 11, envios_periodo_anterior: 0 },
      { fecha: '2026-12-05', envios: 0, envios_periodo_anterior: 0 },
      { fecha: '2026-12-06', envios: 0, envios_periodo_anterior: 0 },
      { fecha: '2026-12-07', envios: 0, envios_periodo_anterior: 0 },
      { fecha: '2026-12-08', envios: 4, envios_periodo_anterior: 0 },
      { fecha: '2026-12-09', envios: 1, envios_periodo_anterior: 0 },
    ],
    a_tiempo_por_sucursal: [],
    motivos_fallidos: [],
    top_clientes: [
      { cliente_id: 3, codigo: 'CLI-000003', nombre: 'Marco Quispe', envios: 12, ventas: 487.5 },
      { cliente_id: 2, codigo: 'CLI-000002', nombre: 'Tienda Kantuta SRL', envios: 4, ventas: 202.5 },
    ],
    cambios_destinatario: [],
  },
};
const tablero = (empresa: object) => () => json({ data: { ...BASE, empresa } });

describe('ADM-01 Tablero: avisos de la empresa', () => {
  it('avisa el período de prueba y qué le falta al cotizador, con enlaces si puede editar tarifas', async () => {
    montarLogueado('/', { 'GET /api/admin/tablero': tablero({ estado: 'trial', plan: 'Inicial', cotizador: { servicios_visibles: 1, tarifarios_vigentes: 0, listo: false } }) }, [
      'tablero.ver',
      'tarifa.editar',
    ]);
    expect(await screen.findByText(/período de prueba/)).toBeInTheDocument();
    expect(screen.getByText('Inicial')).toBeInTheDocument();
    expect(screen.getByText(/Falta un tarifario vigente con precios por ruta\./)).toBeInTheDocument();
    const aviso = screen.getByText(/cotizador en línea/).closest('div')!;
    expect(within(aviso).getByRole('link', { name: 'Tarifarios' })).toHaveAttribute('href', '/tarifarios');
  });

  it('sin permiso de tarifas avisa igual pero sin enlaces', async () => {
    montarLogueado('/', { 'GET /api/admin/tablero': tablero({ estado: 'active', plan: null, cotizador: { servicios_visibles: 0, tarifarios_vigentes: 0, listo: false } }) }, ['tablero.ver']);
    expect(await screen.findByText(/un servicio activo y visible para clientes y un tarifario vigente/)).toBeInTheDocument();
    expect(screen.queryByText(/período de prueba/)).not.toBeInTheDocument();
    expect(within(screen.getByText(/cotizador en línea/).closest('div')!).queryByRole('link')).not.toBeInTheDocument();
  });

  it('empresa activa con el cotizador listo: sin avisos', async () => {
    montarLogueado('/', { 'GET /api/admin/tablero': tablero({ estado: 'active', plan: 'Profesional', cotizador: { servicios_visibles: 2, tarifarios_vigentes: 2, listo: true } }) }, ['tablero.ver']);
    expect(await screen.findByText('Envíos por día')).toBeInTheDocument();
    expect(screen.queryByText(/período de prueba|cotizador en línea/)).not.toBeInTheDocument();
  });
});
