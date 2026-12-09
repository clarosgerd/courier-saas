import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const permisos = ['mostrador.atender'];
const llamada = (ll: { clave: string; cuerpo: unknown }[], clave: string) => ll.find((l) => l.clave === clave)?.cuerpo;
const catalogo = {
  sucursales: [{ id: 3, nombre: 'La Paz Central', abreviatura: 'LPZ', ciudad_id: 1, ciudad: 'La Paz' }],
  sucursales_retiro: [
    { id: 3, nombre: 'La Paz Central', abreviatura: 'LPZ', ciudad_id: 1, ciudad: 'La Paz' },
    { id: 4, nombre: 'Santa Cruz', abreviatura: 'SCZ', ciudad_id: 2, ciudad: 'Santa Cruz' },
  ],
  servicios: [{ id: 7, codigo: 'STD', nombre: 'Estándar', ambito: 'NACIONAL', admite_seguro: false, peso_max_pieza_kg: null }],
  ciudades: [
    { id: 1, nombre: 'La Paz' },
    { id: 2, nombre: 'Santa Cruz' },
  ],
  tipos_embalaje: [],
};
const caja = { desde: '2026-12-09T08:00:00-04:00', efectivo: 120, qr: 35, cantidad_cobros: 4, cierres_hoy: 0, pendiente_dias_anteriores: null };
const base = () => ({
  'GET /api/mostrador/catalogo': () => json({ data: catalogo }),
  'GET /api/mostrador/caja': () => json({ data: caja }),
});

describe('ADM-20 Admisión rápida', () => {
  const cliente = { id: 11, codigo: 'CLI-000011', tipo_persona: 'NATURAL', nombre: 'Lucía Rojas', razon_social: null, documento: '4455667', celular: '71112222', estado: 'ACTIVO', modalidad_pago: 'CONTADO', puede_enviar: true, saldo_a_favor: 0 };
  const cotizacion = { tiene_tarifa: true, flete: 50, recargos: [{ concepto: 'COMB', importe: 5 }], seguro: 0, total: 55, cantidad_piezas: 1, peso_real_kg: 2.5, peso_volumetrico_kg: 0, peso_tarifable_kg: 2.5, excede_peso: null };
  const admitido = {
    guia: { id: 'uuid-1', numero: 501, modalidad_pago: 'PREPAGO', total_piezas: 1, piezas: ['EMP-501-1/1'], importe_total: 55, monto_cod: 0, cargos: [] },
    cobro: { medio: 'EFECTIVO', importe: 55, cambio: 45 },
    cupon: null,
    saldo_favor: null,
    factura: { estado: 'EMITIDA', numero: 'SIM-4', nit_ci: '4455667', razon_social: 'Lucía Rojas' },
  };

  it('busca al remitente, cotiza, cobra en efectivo y muestra el cambio', async () => {
    const ll = montarLogueado(
      '/mostrador',
      {
        ...base(),
        'GET /api/mostrador/clientes': () => json({ data: [cliente] }),
        'GET /api/mostrador/clientes/11/destinatarios': () => json({ data: [] }),
        'POST /api/mostrador/cotizar': () => json({ data: cotizacion }),
        'POST /api/mostrador/admisiones': () => json({ data: admitido }, 201),
      },
      permisos,
    );
    await userEvent.type(await screen.findByLabelText('CI o NIT'), '4455667');
    await userEvent.click(screen.getByRole('button', { name: 'Buscar' }));
    expect(await screen.findByText('Puede enviar')).toBeInTheDocument();

    await userEvent.type(screen.getByLabelText('Nombre *'), 'Pedro Mamani');
    await userEvent.type(screen.getByLabelText('Celular *'), '76543210');
    await userEvent.selectOptions(screen.getByLabelText('Ciudad destino *'), 'Santa Cruz');
    await userEvent.type(screen.getByLabelText('Dirección *'), 'Calle 1');
    await userEvent.type(screen.getByLabelText('Peso (kg) *'), '2.5');
    await userEvent.click(screen.getByRole('button', { name: 'Calcular precio' }));
    expect(await screen.findByLabelText('Total')).toHaveTextContent('55,00');

    await userEvent.type(screen.getByLabelText('Recibido (Bs)'), '100');
    expect(screen.getByText(/Cambio:/)).toHaveTextContent('45,00');
    await userEvent.type(screen.getByLabelText('Contenido'), 'Ropa');
    // Cambiar el envío invalida el precio: hay que volver a calcular.
    expect(screen.getByRole('button', { name: 'Calcular precio' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Calcular precio' }));
    // Lo recibido se conserva al recalcular.
    expect(await screen.findByLabelText('Recibido (Bs)')).toHaveValue(100);
    await userEvent.click(screen.getByRole('button', { name: 'Cobrar e imprimir' }));

    await waitFor(() =>
      expect(llamada(ll, 'POST /api/mostrador/admisiones')).toMatchObject({
        sucursal_id: 3,
        cliente_id: 11,
        servicio_id: 7,
        ciudad_destino_id: 2,
        destinatario: { nombre: 'Pedro Mamani', celular: '76543210', direccion: 'Calle 1' },
        piezas: [{ peso_kg: 2.5, descripcion: 'Ropa' }],
        modalidad_pago: 'PREPAGO',
        cobro: { medio: 'EFECTIVO', recibido: 100, cupon: null, saldo_favor: false },
        factura: { nit_ci: '4455667', razon_social: 'Lucía Rojas' },
      }),
    );
    const dlg = await screen.findByRole('dialog', { name: 'Guía 501' });
    expect(within(dlg).getByText(/Cambio:/)).toHaveTextContent('45,00');
  }, 15_000);

  it('da de alta al remitente que no existe con el CI buscado', async () => {
    const ll = montarLogueado(
      '/mostrador',
      {
        ...base(),
        'GET /api/mostrador/clientes': () => json({ data: [] }),
        'POST /api/mostrador/clientes': () => json({ data: cliente }, 201),
        'GET /api/mostrador/clientes/11/destinatarios': () => json({ data: [] }),
      },
      permisos,
    );
    await userEvent.type(await screen.findByLabelText('CI o NIT'), '4455667');
    await userEvent.click(screen.getByRole('button', { name: 'Buscar' }));
    expect(await screen.findByText(/No hay clientes con ese dato/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Nuevo cliente' }));
    const dlg = await screen.findByRole('dialog', { name: 'Nuevo cliente' });
    expect(within(dlg).getByLabelText('Número *')).toHaveValue('4455667');
    await userEvent.type(within(dlg).getByLabelText('Nombre completo *'), 'Lucía Rojas');
    await userEvent.type(within(dlg).getByLabelText('Celular *'), '71112222');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Dar de alta' }));
    await waitFor(() =>
      expect(llamada(ll, 'POST /api/mostrador/clientes')).toEqual({
        sucursal_id: 3,
        tipo_persona: 'NATURAL',
        nombre: 'Lucía Rojas',
        celular: '71112222',
        email: null,
        tipo_documento_codigo: 'CI',
        nro_documento: '4455667',
      }),
    );
    expect(await screen.findByText('Puede enviar')).toBeInTheDocument();
  });
});

describe('ADM-21 Entrega en ventanilla', () => {
  it('exige leer todas las piezas y manda la entrega con el cobro en multipart', async () => {
    const retiro = {
      id: 'uuid-9',
      numero: 90104,
      estado: 'ALD',
      disponible: true,
      destinatario: { nombre: 'Pedro Mamani', telefono: '76543210', documento: '998877' },
      asegurado: false,
      piezas: ['EMP-90104-1/2', 'EMP-90104-2/2'],
      dias_en_custodia: 2,
      custodia_vencida: false,
      por_cobrar: { FLETE: 50 },
    };
    const ll = montarLogueado(
      '/mostrador',
      {
        ...base(),
        'GET /api/mostrador/retiros': () => json({ data: [retiro], meta: { sucursal: 'LPZ', dias_custodia: 7 } }),
        'POST /api/mostrador/retiros/uuid-9/entregar': () =>
          json({
            data: {
              constancia: { guia: 90104, entregado_a: 'Pedro Mamani', documento: '998877', parentesco: null, sucursal: 'La Paz Central', atendido_por: 'María', fecha: null, piezas: retiro.piezas },
              cobros: [{ concepto: 'FLETE', medio: 'EFECTIVO', importe: 50 }],
              cambio: 0,
              estado: 'ENT',
            },
          }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: 'Entregar en ventanilla' }));
    await userEvent.click(await screen.findByText('90104'));
    const dlg = await screen.findByRole('dialog', { name: 'Entregar guía 90104' });
    const confirmar = within(dlg).getByRole('button', { name: 'Confirmar entrega' });

    const lector = within(dlg).getByLabelText(/Escaneá o escribí/);
    await userEvent.type(lector, 'OTRA-1{Enter}');
    expect(within(dlg).getByText('OTRA-1 no es de esta guía.')).toBeInTheDocument();
    await userEvent.type(lector, 'emp-90104-1/2{Enter}');
    expect(within(dlg).getByText('Piezas leídas (1/2)')).toBeInTheDocument();
    await userEvent.type(within(dlg).getByLabelText('CI presentado *'), '998877');
    expect(confirmar).toBeDisabled();
    await userEvent.type(lector, 'EMP-90104-2/2{Enter}');
    await userEvent.type(within(dlg).getByLabelText('Recibido (Bs)'), '50');
    expect(confirmar).toBeEnabled();
    await userEvent.click(confirmar);

    await waitFor(() =>
      expect(llamada(ll, 'POST /api/mostrador/retiros/uuid-9/entregar')).toMatchObject({
        sucursal_id: '3',
        receptor_nombre: 'Pedro Mamani',
        receptor_doc: '998877',
        'piezas[0]': 'EMP-90104-1/2',
        'piezas[1]': 'EMP-90104-2/2',
        'cobro[medio]': 'EFECTIVO',
        'cobro[recibido]': '50',
        enviar_constancia: '1',
      }),
    );
    expect(await screen.findByRole('dialog', { name: 'Entrega registrada' })).toHaveTextContent('Guía 90104 entregada a Pedro Mamani');
  });
});

describe('Caja del mostrador', () => {
  it('cierra la caja declarando el efectivo', async () => {
    const ll = montarLogueado(
      '/mostrador',
      { ...base(), 'POST /api/mostrador/caja/cerrar': () => json({ data: { arqueo_id: 5, esperado: 120, entregado: 110, diferencia: -10, qr: 35 } }, 201) },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: /Mi caja/ }));
    await userEvent.click(await screen.findByRole('button', { name: 'Cerrar caja' }));
    const dlg = await screen.findByRole('dialog', { name: 'Cerrar caja' });
    await userEvent.type(within(dlg).getByLabelText('Efectivo que entregás (Bs)'), '110');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Declarar cierre' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/mostrador/caja/cerrar')).toEqual({ sucursal_id: 3, importe_entregado: 110, denominaciones: null, observaciones: null }));
    expect(await screen.findByText(/arqueo #5/)).toBeInTheDocument();
  });
});
