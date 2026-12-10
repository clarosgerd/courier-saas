import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { vi } from 'vitest';
import { json, montarLogueado, perfil } from './utiles';

const meta = { current_page: 1, last_page: 1, total: 1 };
const sinSaldoFavor = { 'GET /api/cli/saldo-a-favor': () => json({ data: { saldo_a_favor: 0, movimientos: [] } }) };

const pagos = {
  data: [
    { id: 1, fecha: '2026-12-09 09:30', guia: { id: 50, numero: 'SCZ-000123' }, concepto: 'FLETE', medio: 'QR', importe: 40, estado: 'CONFIRMADO', referencia: null },
    { id: 2, fecha: '2026-12-08 15:10', guia: null, concepto: 'ABONO_CC', medio: 'QR', importe: 120, estado: 'CONFIRMADO', referencia: null },
  ],
  meta,
};

const facturas = {
  data: [
    { id: 9, numero: '1842', fecha: '2026-12-09', tipo: 'INDIVIDUAL', periodo: null, importe: 40, guias: 1, estado: 'EMITIDA', tiene_pdf: true },
    { id: 10, numero: null, fecha: '2026-12-10', tipo: 'INDIVIDUAL', periodo: null, importe: 25, guias: 1, estado: 'PENDIENTE', tiene_pdf: false },
  ],
  meta,
};

const estadoCuenta = (extra: Record<string, unknown> = {}) => ({
  data: {
    saldo: 80,
    vencido: 80,
    dias_mora: 5,
    linea: 500,
    disponible: 420,
    dias_credito: 30,
    ultimo_pago: null,
    saldo_inicial: 0,
    movimientos: [
      { fecha: '2026-11-01', tipo: 'CARGO', descripcion: 'Guía SCZ-000100', guia: 'SCZ-000100', factura: null, cargo: 40, abono: null, vence_en: '2026-12-01', saldo: 40 },
      { fecha: '2026-11-02', tipo: 'CARGO', descripcion: 'Guía SCZ-000101', guia: 'SCZ-000101', factura: null, cargo: 40, abono: null, vence_en: '2026-12-02', saldo: 80 },
    ],
    cortes: [{ factura_id: 30, periodo: '2026-11', guias: 2, importe: 80, estado: 'EMITIDA', numero: '1900' }],
    qr_pendiente: null,
    ...extra,
  },
});

const cobro = (estado = 'ESPERANDO', monto = 50) => ({ codigo: 'QS1', estado, monto, qr: `SIMULADO|QS1|${monto}`, vence_en: '2026-12-10 12:00', segundos_restantes: 500, pagado_en: null });

describe('CLI-15 Pagos y facturas · contado', () => {
  it('sin crédito no hay estado de cuenta: pagos con su guía y facturas con PDF', async () => {
    const user = userEvent.setup();
    const ventana = { location: { href: '' }, close: vi.fn() };
    vi.spyOn(window, 'open').mockReturnValue(ventana as unknown as Window);
    const llamadas = montarLogueado('/pagos', {
      ...sinSaldoFavor,
      'GET /api/cli/pagos': () => json(pagos),
      'GET /api/cli/facturas': () => json(facturas),
      'GET /api/cli/facturas/9/pdf': () => json({ data: { url: 'https://erp.example/f/9.pdf' } }),
      'GET /api/cli/cupones': () => json({ data: [] }),
    });

    expect(await screen.findByRole('heading', { name: 'Pagos y facturas' })).toBeInTheDocument();
    expect(screen.queryByRole('tab', { name: 'Estado de cuenta' })).not.toBeInTheDocument();
    expect(screen.getByRole('tab', { name: 'Pagos' })).toHaveAttribute('aria-selected', 'true');

    const tabla = (await screen.findAllByRole('table'))[0];
    expect(within(tabla).getByRole('link', { name: 'SCZ-000123' })).toHaveAttribute('href', '/envios/50');
    expect(within(tabla).getByText('Pago de saldo')).toBeInTheDocument();
    expect(within(tabla).getByText('09 dic · 09:30')).toBeInTheDocument();

    // Filtro de fechas: va a la consulta.
    await user.type(screen.getAllByLabelText('Desde')[0], '2026-12-01');
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'GET /api/cli/pagos' && l.url.searchParams.get('desde') === '2026-12-01')).toBe(true));

    await user.click(screen.getByRole('tab', { name: 'Facturas' }));
    expect(await screen.findByText('1842')).toBeInTheDocument();
    expect(screen.getAllByText('En proceso').length).toBeGreaterThan(0);
    await user.click(screen.getAllByRole('button', { name: 'PDF de la factura 1842' })[0]);
    await waitFor(() => expect(ventana.location.href).toBe('https://erp.example/f/9.pdf'));

    await user.click(screen.getByRole('tab', { name: 'Mis cupones' }));
    expect(await screen.findByText(/No tienes cupones/)).toBeInTheDocument();
  });

  it('saldo a favor: aviso con sus movimientos', async () => {
    const user = userEvent.setup();
    montarLogueado('/pagos', {
      'GET /api/cli/saldo-a-favor': () =>
        json({ data: { saldo_a_favor: 15.5, movimientos: [{ fecha: '2026-12-01 10:00', tipo: 'ABONO', importe: -15.5, descripcion: 'Devolución por guía dividida', guia: 'SCZ-000120' }] } }),
      'GET /api/cli/pagos': () => json({ data: [], meta }),
    });
    expect(await screen.findByText(/de saldo a favor/)).toHaveTextContent('Bs 15,50');
    await user.click(screen.getByRole('button', { name: 'Ver movimientos' }));
    expect(await screen.findByText('Devolución por guía dividida')).toBeInTheDocument();
  });
});

describe('CLI-15 Estado de cuenta · crédito', () => {
  it('saldo vencido, movimientos y cortes; paga una parte del saldo con QR', async () => {
    const user = userEvent.setup();
    let pagado = false;
    const llamadas = montarLogueado(
      '/pagos',
      {
        ...sinSaldoFavor,
        'GET /api/cli/estado-cuenta': () => json(estadoCuenta(pagado ? { saldo: 30, vencido: 30 } : {})),
        'POST /api/cli/estado-cuenta/qr': () => json({ data: cobro() }, 201),
        'GET /api/cli/estado-cuenta/qr': () => json({ data: cobro(pagado ? 'PAGADO' : 'ESPERANDO') }),
        'POST /api/cli/pagos-qr/QS1/simular-pago': () => {
          pagado = true;
          return json({ data: cobro('PAGADO') });
        },
      },
      perfil({ modalidad_pago: 'CREDITO' }),
    );

    expect(await screen.findByRole('tab', { name: 'Estado de cuenta' })).toHaveAttribute('aria-selected', 'true');
    expect(await screen.findByText(/saldo vencido de/)).toHaveTextContent('Bs 80,00');
    expect(screen.getByText('Crédito disponible').closest('article')).toHaveTextContent('Bs 420,00');
    expect(screen.getAllByText('Guía SCZ-000101').length).toBeGreaterThan(0);
    expect(screen.getByText('Corte 2026-11')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Pagar saldo con QR' }));
    const dialogo = await screen.findByRole('dialog', { name: 'Pagar saldo con QR' });
    await user.click(within(dialogo).getByLabelText('Una parte'));
    await user.type(within(dialogo).getByLabelText('Importe (Bs)'), '500');
    await user.click(within(dialogo).getByRole('button', { name: 'Generar QR' }));
    expect(await within(dialogo).findByText(/No puede superar tu saldo/)).toBeInTheDocument();

    await user.clear(within(dialogo).getByLabelText('Importe (Bs)'));
    await user.type(within(dialogo).getByLabelText('Importe (Bs)'), '50');
    await user.click(within(dialogo).getByRole('button', { name: 'Generar QR' }));
    expect(await within(dialogo).findByText(/Esperando pago/)).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/estado-cuenta/qr')?.cuerpo).toEqual({ importe: 50 });

    await user.click(within(dialogo).getByRole('button', { name: /Simular pago/ }));
    expect(await within(dialogo).findByText('Pago recibido')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByText('Saldo vencido').closest('article')).toHaveTextContent('Bs 30,00'));
  });

  it('con un QR de saldo en curso ofrece verlo en lugar de generar otro', async () => {
    montarLogueado(
      '/pagos',
      { ...sinSaldoFavor, 'GET /api/cli/estado-cuenta': () => json(estadoCuenta({ qr_pendiente: cobro('ESPERANDO', 80) })) },
      perfil({ modalidad_pago: 'CREDITO' }),
    );
    expect(await screen.findByRole('button', { name: 'Ver el QR en curso (Bs 80,00)' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Pagar saldo con QR' })).not.toBeInTheDocument();
  });
});

describe('CLI-15 Mis cupones', () => {
  it('vigentes con lo que queda, condiciones y usos; los agotados aparte', async () => {
    const user = userEvent.setup();
    const cupon = (extra: Record<string, unknown>) => ({
      id: 1,
      codigo: 'BIENVENIDA',
      tipo: 'SALDO',
      valor_texto: 'Bs 100,00',
      vigente_desde: '2026-12-01',
      vigente_hasta: '2026-12-31',
      estado: 'ACTIVO',
      usos: 1,
      monto_usado: 40,
      saldo: 60,
      envios_restantes: null,
      avance: 0.4,
      restricciones: { servicio: 'Express', peso_max_kg: null, monto_minimo: 0, usos_max_por_cliente: null },
      descripcion: null,
      usos_detalle: [{ fecha: '2026-12-05 11:00', guia: { id: 50, numero: 'SCZ-000123' }, monto: 40 }],
      ...extra,
    });
    montarLogueado('/pagos?ver=cupones', {
      ...sinSaldoFavor,
      'GET /api/cli/cupones': () =>
        json({ data: [cupon({}), cupon({ id: 2, codigo: 'CINCO', tipo: 'ENVIO', valor_texto: '5 envíos', estado: 'AGOTADO', saldo: null, envios_restantes: 0, avance: 1, usos_detalle: [] })] }),
    });

    const bienvenida = await screen.findByRole('article', { name: 'Cupón BIENVENIDA' });
    expect(bienvenida).toHaveTextContent('Bs 60,00 disponibles');
    expect(bienvenida).toHaveTextContent('Solo Express');
    expect(within(bienvenida).getByRole('progressbar')).toHaveAttribute('aria-valuenow', '40');
    await user.click(within(bienvenida).getByRole('button', { name: 'Ver usos (1)' }));
    expect(within(bienvenida).getByRole('link', { name: 'SCZ-000123' })).toBeInTheDocument();

    expect(screen.getByText('Usados, vencidos o anulados')).toBeInTheDocument();
    const cinco = screen.getByRole('article', { name: 'Cupón CINCO' });
    expect(cinco).toHaveTextContent('Agotado');
    expect(within(cinco).queryByRole('button', { name: /Copiar/ })).not.toBeInTheDocument();
  });
});
