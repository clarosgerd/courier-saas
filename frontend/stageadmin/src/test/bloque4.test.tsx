import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const ciudades = [
  { id: 1, codigo: 'LPB', nombre: 'La Paz', departamento: 'La Paz' },
  { id: 2, codigo: 'VVI', nombre: 'Santa Cruz', departamento: 'Santa Cruz' },
];
const catalogos = () => json({ data: { ambitos: ['LOCAL', 'NACIONAL', 'AEREO'], metodos_tarifario: ['MATRIZ', 'DISTANCIA'], tipos_carga: [], tipos_cliente: [], ciudades } });
const permisos = ['tarifa.editar', 'cliente.gestionar'];

describe('ADM-07 Servicios', () => {
  it('guarda la tasa del seguro como fracción (1,5 % → 0,015)', async () => {
    const llamadas = montarLogueado(
      '/servicios',
      {
        'GET /api/admin/servicios': () => json({ data: [] }),
        'GET /api/admin/tarifas-seguro': () => json({ data: [{ categoria: 'ELECTRONICO', configurada: false }, { categoria: 'FRAGIL', configurada: false }, { categoria: 'GENERAL', configurada: false }] }),
        'PUT /api/admin/tarifas-seguro/GENERAL': () => json({ data: { categoria: 'GENERAL', configurada: true, tasa: 0.015, tasa_pct: 1.5, prima_minima: 10, valor_max_asegurable: null, aseguradora: null } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: /Seguro/ }));
    const panel = (await screen.findByRole('heading', { name: 'General' })).closest('section')!;
    await userEvent.type(within(panel).getByLabelText('Tasa (% del valor declarado) *'), '1,5');
    await userEvent.clear(within(panel).getByLabelText('Prima mínima (Bs)'));
    await userEvent.type(within(panel).getByLabelText('Prima mínima (Bs)'), '10');
    expect(within(panel).getByText(/asegurar Bs 1.000 cuesta Bs 15,00/)).toBeInTheDocument();
    await userEvent.click(within(panel).getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PUT /api/admin/tarifas-seguro/GENERAL')?.cuerpo).toEqual({ tasa: 0.015, prima_minima: 10, valor_max_asegurable: null, aseguradora: null }));
  });
});

describe('ADM-08 Tarifarios', () => {
  it('carga los rangos de una ruta de la matriz y los guarda como números', async () => {
    const detalle = { id: 2, nombre: 'Nacional', servicio: { id: 1, codigo: 'STD', nombre: 'Estándar' }, tipo_cliente: null, metodo: 'MATRIZ', moneda: 'BOB', vigente_desde: '2026-01-01', vigente_hasta: null, activo: true, vigente: true, rangos_count: 0, tramos_count: 0, rutas: [], ultimo_cambio: null };
    const llamadas = montarLogueado(
      '/tarifarios/2',
      {
        'GET /api/admin/catalogos': catalogos,
        'GET /api/admin/servicios': () => json({ data: [{ id: 1, codigo: 'STD', nombre: 'Estándar', ambito: 'NACIONAL', activo: true }] }),
        'GET /api/admin/tarifarios/2': () => json({ data: detalle }),
        'GET /api/admin/tarifarios/2/rutas/1/2': () => json({ data: { origen_id: 1, destino_id: 2, ruta: 'La Paz → Santa Cruz', filas: [], huecos: [] } }),
        'PUT /api/admin/tarifarios/2/rutas/1/2': () => json({ data: { origen_id: 1, destino_id: 2, ruta: 'La Paz → Santa Cruz', filas: [], huecos: [] } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('button', { name: 'La Paz → Santa Cruz' }));
    const panel = await screen.findByRole('dialog', { name: 'La Paz → Santa Cruz' });
    await userEvent.click(within(panel).getByRole('button', { name: 'Agregar tramo' }));
    await userEvent.type(within(panel).getByLabelText('Hasta (kg) fila 1'), '5');
    await userEvent.clear(within(panel).getByLabelText('Precio base (Bs) fila 1'));
    await userEvent.type(within(panel).getByLabelText('Precio base (Bs) fila 1'), '35,5');
    await userEvent.click(within(panel).getByRole('button', { name: 'Agregar tramo' }));
    await userEvent.clear(within(panel).getByLabelText('Por kg adicional (Bs) fila 2'));
    await userEvent.type(within(panel).getByLabelText('Por kg adicional (Bs) fila 2'), '4');
    await userEvent.click(within(panel).getByRole('button', { name: 'Guardar precios' }));
    await waitFor(() =>
      expect(llamadas.find((l) => l.clave === 'PUT /api/admin/tarifarios/2/rutas/1/2')?.cuerpo).toEqual({
        filas: [
          { desde: 0, hasta: 5, base: 35.5, adicional: 0 },
          { desde: 5, hasta: null, base: 35.5, adicional: 4 },
        ],
      }),
    );
  });
});

describe('ADM-09 Recargos', () => {
  it('arma la condición del recargo (peso y días)', async () => {
    const llamadas = montarLogueado(
      '/recargos',
      {
        'GET /api/admin/recargos': () => json({ data: [] }),
        'POST /api/admin/recargos': () => json({ data: { id: 5, codigo: 'FDS', nombre: 'Fin de semana', tipo: 'PORCENTAJE', valor: 10, valor_vigente: 10, minimo: 0, usa_vigencias: false, condicion: null, condicion_texto: '', activo: true, vigencias: [], ultimo_cambio: null } }, 201),
        'GET /api/admin/recargos/5': () => json({ data: { id: 5, codigo: 'FDS', nombre: 'Fin de semana', tipo: 'PORCENTAJE', valor: 10, valor_vigente: 10, minimo: 0, usa_vigencias: false, condicion: null, condicion_texto: '', activo: true, vigencias: [], ultimo_cambio: null } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('button', { name: /Nuevo recargo/ }));
    await userEvent.type(screen.getByLabelText('Código *'), 'FDS');
    await userEvent.type(screen.getByLabelText('Nombre *'), 'Fin de semana');
    await userEvent.type(screen.getByLabelText('Valor (%) *'), '10');
    await userEvent.type(screen.getByLabelText('La pieza pesa más de (kg)'), '30');
    await userEvent.click(screen.getByRole('button', { name: 'Dom' }));
    await userEvent.click(screen.getByRole('button', { name: 'Sáb' }));
    await userEvent.click(screen.getByRole('button', { name: 'Crear recargo' }));
    await waitFor(() =>
      expect(llamadas.find((l) => l.clave === 'POST /api/admin/recargos')?.cuerpo).toMatchObject({
        codigo: 'FDS',
        tipo: 'PORCENTAJE',
        valor: 10,
        condicion: { peso_kg_mayor: 30, largo_cm_mayor: null, dia_semana: [6, 7], solo_cod: false, zona_extendida: false, sobre: 'flete' },
      }),
    );
  });
});

describe('ADM-10 Clientes', () => {
  const pendiente = {
    id: 7,
    codigo: null,
    tipo_persona: 'CORPORATIVO',
    nombre: 'Ferretería Andina',
    razon_social: 'Ferretería Andina SRL',
    documento: 'NIT 123456',
    tipo_cliente: null,
    modalidad_pago: 'PREPAGO',
    sucursal_id: null,
    saldo: 0,
    estado: 'PENDIENTE',
    canal_alta: 'WEB',
    celular: '70000000',
    ultimo_envio: null,
    created_at: '2026-12-08T10:00:00Z',
  };
  const ficha = {
    ...pendiente,
    datos: { nombre: 'Ferretería Andina', tipo_documento_codigo: null, nro_documento: null, complemento_doc: null, email: null, celular: '70000000' },
    facturacion: { razon_social: 'Ferretería Andina SRL', nit: '123456', email: null },
    credito: { modalidad_pago: 'PREPAGO', limite_credito: 0, dias_credito: 0, saldo: 0, vencido: 0, disponible: null, bloqueado: false },
    tarifa_especial: null,
    seguridad_aerea: { expedidor_conocido: false, vence: null, vigente: false },
    alta: { canal: 'WEB', aprobado_por: null, aprobado_en: null, motivo_rechazo: null },
    usuarios: [],
    direcciones: [],
    ventanas_recojo: [],
    envios: [],
    reclamos: [],
    ultimo_cambio: null,
  };
  const tipos = [{ id: 3, codigo: 'CORP', descripcion: 'Corporativo', permite_credito: true }];

  it('aprueba una solicitud de alta con crédito', async () => {
    const llamadas = montarLogueado(
      '/clientes',
      {
        'GET /api/admin/clientes': () => json({ data: [pendiente], meta: { current_page: 1, last_page: 1, total: 1, pendientes: 1, tipos_cliente: tipos } }),
        'GET /api/admin/clientes/7': () => json({ data: ficha }),
        'GET /api/admin/sucursales': () => json({ data: [] }),
        'GET /api/admin/tarifarios': () => json({ data: [] }),
        'POST /api/admin/clientes/7/aprobar': () => json({ data: { ...ficha, estado: 'ACTIVO' } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: /Solicitudes de alta \(1\)/ }));
    await userEvent.click(await screen.findByText('Ferretería Andina'));
    await userEvent.click(await screen.findByRole('button', { name: 'Aprobar' }));
    const dialogo = await screen.findByRole('dialog', { name: 'Aprobar a Ferretería Andina' });
    await userEvent.selectOptions(within(dialogo).getByLabelText('Tipo de cliente'), '3');
    await userEvent.selectOptions(within(dialogo).getByLabelText('Forma de pago'), 'CREDITO');
    await userEvent.type(within(dialogo).getByLabelText('Límite (Bs) *'), '5000');
    await userEvent.type(within(dialogo).getByLabelText('Días de crédito *'), '30');
    await userEvent.click(within(dialogo).getByRole('button', { name: 'Aprobar' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'POST /api/admin/clientes/7/aprobar')?.cuerpo).toEqual({ tipo_cliente_id: 3, modalidad_pago: 'CREDITO', limite_credito: 5000, dias_credito: 30 }));
  });

  it('rechazar un horario especial pide la respuesta al cliente', async () => {
    const horario = {
      id: 4,
      estado: 'PENDIENTE',
      cliente: { id: 7, codigo: 'CLI-7', nombre: 'Ferretería Andina' },
      pedido_por: 'Luis',
      recojo: { id: 10, estado: 'PUBLICADA', direccion: 'Depósito: Av. Busch 12', desde: '2026-12-10 09:00', hasta: '2026-12-10 12:00' },
      pedido: { desde: '2026-12-10 18:00', hasta: '2026-12-10 19:00', motivo: 'Cerramos tarde' },
      respuesta: null,
      creado_en: null,
    };
    const llamadas = montarLogueado(
      '/clientes',
      {
        'GET /api/admin/clientes': () => json({ data: [], meta: { current_page: 1, last_page: 1, total: 0, pendientes: 0, tipos_cliente: [] } }),
        'GET /api/admin/sucursales': () => json({ data: [] }),
        'GET /api/admin/clientes/horarios-especiales': () => json({ data: [horario] }),
        'POST /api/admin/clientes/horarios-especiales/4/rechazar': () => json({ data: { ...horario, estado: 'RECHAZADO', respuesta: 'No hay mensajeros a esa hora' } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: /Horarios especiales/ }));
    expect(await screen.findByText(/18:00 – 19:00/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Rechazar' }));
    const dialogo = await screen.findByRole('dialog');
    const boton = within(dialogo).getByRole('button', { name: 'Rechazar' });
    expect(boton).toBeDisabled();
    await userEvent.type(within(dialogo).getByLabelText('Respuesta al cliente *'), 'No hay mensajeros a esa hora');
    await userEvent.click(boton);
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'POST /api/admin/clientes/horarios-especiales/4/rechazar')?.cuerpo).toEqual({ respuesta: 'No hay mensajeros a esa hora' }));
  });
});
