import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { vi } from 'vitest';
import { json, montarLogueado, type Ruta } from './utiles';

const ID = '0b6f3c1e-2a4d-4c8b-9f1e-1234567890ab';

const fila = (extra = {}) => ({
  id: ID,
  numero: '90116',
  creada_en: '2026-12-09 10:00',
  estado: { codigo: 'RUT', nombre: 'En camino' },
  destinatario: 'Ana Mamani',
  destino: 'Cochabamba',
  servicio: 'Express',
  piezas: 1,
  total: 45,
  modalidad_pago: 'PREPAID',
  fecha_estimada: '2026-12-11',
  entregada_en: null,
  con_incidencia: false,
  ...extra,
});

const lista = (filas = [fila()], meta = { current_page: 1, last_page: 1, total: filas.length }) => ({ data: filas, meta });

const detalle = (extra: Record<string, unknown> = {}, acciones: Record<string, boolean> = {}) => ({
  data: {
    ...fila({ estado: { codigo: 'PRE', nombre: 'Pre-guía' } }),
    origen: 'La Paz',
    remitente: { nombre: 'Carla Rojas', telefono: '71234521' },
    destinatario_datos: { nombre: 'Ana Mamani', telefono: '70000001', direccion: 'Calle Sucre 10' },
    retira_en_sucursal: null,
    entregado_parcial: false,
    piezas: [{ codigo: '90116-1', estado: { codigo: 'PRE', nombre: 'Pre-guía' }, tipo_embalaje: 'SOBRE', peso_kg: 0.3, descripcion: 'Documentos' }],
    timeline: [
      { fecha: '2026-12-09 10:00', estado: 'PRE', titulo: 'Pre-guía creada', detalle: null },
      { fecha: '2026-12-09 15:00', estado: 'RAS', titulo: 'Recojo asignado', detalle: null },
    ],
    en_camino: null,
    prueba_entrega: null,
    importes: {
      flete: 40,
      recargos: 5,
      seguro: 0,
      total: 45,
      monto_cod: 0,
      detalle: [
        { concepto: 'Flete', importe: 40 },
        { concepto: 'Combustible', importe: 5 },
      ],
    },
    medio_pago: 'MENSAJERO',
    pagos: [],
    facturas: [],
    recojo: { id: '4', desde: '2026-12-10 09:00', hasta: '2026-12-10 12:00', estado: 'PUBLICADA' },
    es_retorno: false,
    guia_original: null,
    devolucion: null,
    reclamos: [],
    acciones: { anular: true, reimprimir: true, constancia: false, reclamar: false, devolver: false, enviar_enlace: false, pagar_qr: false, ...acciones },
    ...extra,
  },
});

describe('CLI-11 Mis envíos', () => {
  it('filtra por chip, busca, pagina y exporta con los mismos filtros', async () => {
    const user = userEvent.setup();
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
    const llamadas = montarLogueado('/envios', {
      'GET /api/cli/envios': () => json(lista([fila(), fila({ id: 'b', numero: '90117', destinatario: 'Luis Paz', con_incidencia: true })], { current_page: 1, last_page: 2, total: 21 })),
      'GET /api/cli/envios/exportar': () => new Response(new Blob(['x'])),
    });

    const tabla = await screen.findByRole('table');
    expect(within(tabla).getByText('Ana Mamani')).toBeInTheDocument();
    expect(within(tabla).getAllByText(/^Llega el 11/)).toHaveLength(2);
    expect(screen.getByText('21 envíos')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: 'Con incidencia' }));
    await waitFor(() => expect(llamadas.at(-1)?.url.searchParams.get('filtro')).toBe('incidencia'));
    expect(screen.getByRole('button', { name: 'Con incidencia' })).toHaveAttribute('aria-pressed', 'true');

    await user.type(screen.getByRole('textbox', { name: 'Buscar' }), 'Luis');
    await user.click(screen.getByRole('button', { name: 'Buscar' }));
    await waitFor(() => expect(llamadas.at(-1)?.url.searchParams.get('q')).toBe('Luis'));

    await user.click(screen.getByRole('button', { name: 'Página siguiente' }));
    await waitFor(() => expect(llamadas.at(-1)?.url.searchParams.get('page')).toBe('2'));

    await user.click(screen.getByRole('button', { name: /Exportar a Excel/ }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'GET /api/cli/envios/exportar')).toBe(true));
    const exportar = llamadas.find((l) => l.clave === 'GET /api/cli/envios/exportar')!;
    expect(exportar.url.searchParams.get('filtro')).toBe('incidencia');
    expect(exportar.url.searchParams.get('q')).toBe('Luis');
    expect(exportar.url.searchParams.has('page')).toBe(false);
  });

  it('el buscador de guía lleva al detalle por número', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado('/envios', {
      'GET /api/cli/envios': () => json(lista()),
      [`GET /api/cli/envios/${ID}`]: () => json(detalle()),
    });
    await screen.findByRole('table');
    await user.type(screen.getByLabelText('Número de guía'), '90116{Enter}');
    expect(await screen.findByRole('heading', { name: /Guía 90116/ })).toBeInTheDocument();
    expect(llamadas.some((l) => l.clave === 'GET /api/cli/envios' && l.url.searchParams.get('q') === '90116')).toBe(true);
  });

  it('una guía que no es del cliente avisa que no la encontró', async () => {
    montarLogueado('/envios/55555', { 'GET /api/cli/envios': () => json(lista([])) });
    expect(await screen.findByText(/No encontramos la guía/)).toBeInTheDocument();
  });
});

describe('CLI-12 Detalle del envío', () => {
  it('muestra seguimiento, piezas e importes, y anula con motivo', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado(`/envios/${ID}`, {
      [`GET /api/cli/envios/${ID}`]: () => json(detalle()),
      [`POST /api/cli/envios/${ID}/anular`]: () => json(detalle({ estado: { codigo: 'ANU', nombre: 'Anulada' } }, { anular: false })),
    });

    expect(await screen.findByRole('heading', { name: /Guía 90116/ })).toBeInTheDocument();
    const seguimiento = screen.getByRole('list', { name: 'Seguimiento' });
    // El más reciente arriba.
    expect(within(seguimiento).getAllByRole('listitem')[0]).toHaveTextContent('Recojo asignado');
    expect(screen.getByText('90116-1')).toBeInTheDocument();
    expect(screen.getByText('Combustible')).toBeInTheDocument();
    expect(screen.getByText('Al mensajero')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Compartir seguimiento/ })).toHaveAttribute('href', expect.stringContaining('wa.me'));
    expect(screen.queryByRole('button', { name: /constancia/ })).not.toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /Anular envío/ }));
    const dialogo = screen.getByRole('dialog');
    const anular = within(dialogo).getByRole('button', { name: 'Anular envío' });
    expect(anular).toBeDisabled();
    await user.type(within(dialogo).getByLabelText(/Por qué lo anulas/), 'Me equivoqué de destino');
    await user.click(anular);

    await waitFor(() => expect(llamadas.find((l) => l.clave.endsWith('/anular'))?.cuerpo).toEqual({ motivo: 'Me equivoqué de destino' }));
    expect(await screen.findByText('Anulada')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Anular envío/ })).not.toBeInTheDocument();
  });

  it('entregado: prueba de entrega y constancia; con QR pendiente, el QR para pagar', async () => {
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
    const user = userEvent.setup();
    const llamadas = montarLogueado(`/envios/${ID}`, {
      [`GET /api/cli/envios/${ID}`]: () =>
        json(
          detalle(
            {
              estado: { codigo: 'ENT', nombre: 'Entregado' },
              entregada_en: '2026-12-10 11:20',
              prueba_entrega: { recibio: 'Ana Mamani', documento: '•••321', parentesco: null, hora: '2026-12-10 11:20', tiene_foto: true, tiene_firma: true },
            },
            { anular: false, constancia: true, pagar_qr: true },
          ),
        ),
      [`GET /api/cli/envios/${ID}/qr`]: () =>
        json({ data: { codigo: 'Q1', estado: 'ESPERANDO', monto: 45, qr: 'SIMULADO|Q1|45', vence_en: '2026-12-10 12:00', segundos_restantes: 500, pagado_en: null } }),
      [`GET /api/cli/envios/${ID}/constancia`]: () => new Response(new Blob(['%PDF'])),
    });

    expect(await screen.findByText('•••321')).toBeInTheDocument();
    expect(screen.getByText('Foto y Firma')).toBeInTheDocument();
    expect(await screen.findByText('Paga con QR')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Descargar constancia/ }));
    await waitFor(() => expect(llamadas.some((l) => l.clave.endsWith('/constancia'))).toBe(true));
  });

  it('"Duplicar" abre el asistente con los datos de la guía', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado(`/envios/${ID}`, {
      [`GET /api/cli/envios/${ID}`]: () => json(detalle()),
      [`POST /api/cli/envios/${ID}/duplicar`]: () =>
        json({
          data: {
            entrega_courier: 'RECOJO',
            recojo: { direccion_id: 11 },
            sucursal_origen_id: null,
            destinatario: { nombre: 'Ana Mamani', celular: '70000001' },
            entrega: [],
            piezas: [{ tipo_embalaje: 'SOBRE', peso_kg: 0.3, descripcion: 'Documentos' }],
            servicio_id: 1,
            monto_cod: null,
            pago: { medio: 'MENSAJERO' },
            factura: null,
          },
        }),
      'GET /api/cli/catalogos': () =>
        json({ data: { ciudades: [], sucursales: [], tipos_embalaje: [], tipos_documento: [], tipos_envio: [], categorias: [], articulos_restringidos: [], servicios: [], seguros: [] } }),
      'GET /api/cli/direcciones': () =>
        json({
          data: [
            { id: 11, alias: 'Casa', ciudad: { id: 1, nombre: 'La Paz' }, calle: 'Av. 6 de Agosto', numero: '2100', zona_barrio: 'San Jorge', referencia: '', lat: -16.5, lng: -68.1, zona: null },
          ],
        }),
      'GET /api/cli/recojo/opciones': () => json({ data: { fecha: '2026-12-11', primera_fecha: '2026-12-11', modo: 'FRANJAS', horarios: [], recojo_programado: null, aviso_corte: null } }),
    });

    await user.click(await screen.findByRole('button', { name: /Duplicar/ }));
    // La dirección de recojo de la guía queda elegida (el id llega como número).
    expect(await screen.findByRole('radio', { name: /Casa/ })).toBeChecked();
    expect(llamadas.some((l) => l.clave.endsWith('/duplicar'))).toBe(true);
  });
});

const recojo = (extra: Record<string, unknown> = {}) => ({
  id: 4,
  direccion: { id: 11, alias: 'Casa', texto: 'Av. 6 de Agosto 2100' },
  desde: '2026-12-11 09:00',
  hasta: '2026-12-11 12:00',
  estado: { codigo: 'PUBLICADA', nombre: 'Por recoger' },
  programado: false,
  guias: [{ id: ID, numero: '90116', piezas: 1 }],
  piezas: 1,
  mensajero: null,
  motivo_fallo: null,
  horario_especial: null,
  acciones: { cambiar_horario: true, cancelar: true, reprogramar: false },
  ...extra,
});

const recojos = (extra = {}) => ({
  data: {
    proximos: [recojo()],
    programados: { ventanas: [{ id: 2, dias_semana: [1, 3, 5], hora_desde: '15:00', hora_hasta: '17:00', direccion: { id: 11, alias: 'Casa', texto: 'Av. 6 de Agosto 2100' } }], proximos: [] },
    historial: [
      recojo({
        id: 3,
        desde: '2026-12-05 09:00',
        hasta: '2026-12-05 12:00',
        estado: { codigo: 'FALLIDA', nombre: 'Fallido' },
        motivo_fallo: 'No había nadie',
        acciones: { cambiar_horario: false, cancelar: false, reprogramar: true },
      }),
    ],
    ...extra,
  },
});

const opciones: Ruta = (req) => {
  const fecha = new URL(req.url).searchParams.get('fecha') ?? '2026-12-11';
  return json({
    data: {
      fecha,
      primera_fecha: '2026-12-11',
      modo: 'FRANJAS',
      horarios: [
        { codigo: 'MANANA', tipo: 'FRANJA', desde: '09:00', hasta: '12:00' },
        { codigo: 'TARDE', tipo: 'FRANJA', desde: '14:00', hasta: '18:00' },
      ],
      recojo_programado: null,
      aviso_corte: null,
    },
  });
};

describe('CLI-10 Mis recojos', () => {
  it('cambia el horario, pide uno especial y cancela', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado('/recojos', {
      'GET /api/cli/recojos': () => json(recojos()),
      'GET /api/cli/recojo/opciones': opciones,
      'PATCH /api/cli/recojos/4': () => json({ data: recojo() }),
      'POST /api/cli/recojos/4/horario-especial': () => json({ data: recojo() }, 201),
      'POST /api/cli/recojos/4/cancelar': () => json({ data: recojo({ estado: { codigo: 'CANCELADA', nombre: 'Cancelado' } }) }),
    });

    const tarjeta = await screen.findByRole('article', { name: /11.* · 09:00–12:00/ });
    expect(within(tarjeta).getByRole('link', { name: '90116' })).toHaveAttribute('href', `/envios/${ID}`);

    // Cambiar horario: al día siguiente por la tarde.
    await user.click(within(tarjeta).getByRole('button', { name: /Cambiar horario/ }));
    let dialogo = screen.getByRole('dialog');
    await user.click(await within(dialogo).findByRole('radio', { name: /Tarde 14:00–18:00/ }));
    await user.click(within(dialogo).getByRole('button', { name: 'Guardar horario' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/recojos/4')?.cuerpo).toEqual({ fecha: '2026-12-11', desde: '14:00', hasta: '18:00' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    // Horario especial.
    await user.click(within(tarjeta).getByRole('button', { name: /Horario especial/ }));
    dialogo = screen.getByRole('dialog');
    await user.type(within(dialogo).getByLabelText('Desde'), '19:00');
    await user.type(within(dialogo).getByLabelText('Hasta'), '20:00');
    await user.type(within(dialogo).getByLabelText(/Motivo/), 'Trabajo hasta tarde');
    await user.click(within(dialogo).getByRole('button', { name: 'Pedir horario' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave.endsWith('/horario-especial'))?.cuerpo).toMatchObject({ desde: '19:00', hasta: '20:00', motivo: 'Trabajo hasta tarde' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    // Cancelar.
    await user.click(within(tarjeta).getByRole('button', { name: /Cancelar/ }));
    dialogo = screen.getByRole('dialog');
    expect(dialogo).toHaveTextContent('vuelve a borrador');
    await user.click(within(dialogo).getByRole('button', { name: 'Cancelar recojo' }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'POST /api/cli/recojos/4/cancelar')).toBe(true));
  });

  it('muestra los recojos fijos y reprograma uno fallido; un horario especial pendiente se ve', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado('/recojos', {
      'GET /api/cli/recojos': () => json(recojos({ proximos: [recojo({ horario_especial: { estado: 'PENDIENTE', desde: '2026-12-11 19:00', hasta: '2026-12-11 20:00', respuesta: null } })] })),
      'GET /api/cli/recojo/opciones': opciones,
      'POST /api/cli/recojos/3/reprogramar': () => json({ data: recojo({ id: 9 }) }, 201),
    });

    expect(await screen.findByText(/esperando aprobación/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Horario especial/ })).not.toBeInTheDocument();

    await user.click(screen.getByRole('tab', { name: 'Programados' }));
    expect(screen.getByText('lun, mié, vie · 15:00–17:00')).toBeInTheDocument();

    await user.click(screen.getByRole('tab', { name: 'Historial' }));
    expect(screen.getByText(/No había nadie/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Reprogramar/ }));
    const dialogo = screen.getByRole('dialog');
    const dia = within(dialogo).getByLabelText('Día');
    await waitFor(() => expect(dia).toHaveValue('2026-12-11'));
    fireEvent.change(dia, { target: { value: '2026-12-12' } });
    await user.click(await within(dialogo).findByRole('radio', { name: /Mañana 09:00–12:00/ }));
    await user.click(within(dialogo).getByRole('button', { name: 'Reprogramar' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave.endsWith('/reprogramar'))?.cuerpo).toEqual({ fecha: '2026-12-12', desde: '09:00', hasta: '12:00' }));
  });
});
