import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { vi } from 'vitest';
import { enviarFormulario } from '@/api/cliente';
import { json, montarLogueado } from './utiles';

// La subida (multipart) se simula: en jsdom, su `File` y el `FormData` de Node no se aceptan entre sí.
vi.mock('@/api/cliente', async (original) => ({ ...(await original<typeof import('@/api/cliente')>()), enviarFormulario: vi.fn() }));

const ID = '0b6f3c1e-2a4d-4c8b-9f1e-1234567890ab';
const RET = '7c1d2e3f-4a5b-4c6d-8e9f-0a1b2c3d4e5f';

const detalle = (extra: Record<string, unknown> = {}, acciones: Record<string, boolean> = {}) => ({
  data: {
    id: ID,
    numero: '90116',
    creada_en: '2026-12-09 10:00',
    estado: { codigo: 'ENT', nombre: 'Entregado' },
    destinatario: 'Ana Mamani',
    destino: 'Cochabamba',
    servicio: 'Express',
    total: 45,
    modalidad_pago: 'PREPAGO',
    fecha_estimada: '2026-12-11',
    entregada_en: '2026-12-10 11:00',
    con_incidencia: false,
    origen: 'La Paz',
    remitente: { nombre: 'Carla Rojas', telefono: '71234521' },
    destinatario_datos: { nombre: 'Ana Mamani', telefono: '70000001', direccion: 'Calle Sucre 10' },
    retira_en_sucursal: null,
    entregado_parcial: false,
    piezas: [{ codigo: '90116-1', estado: { codigo: 'ENT', nombre: 'Entregado' }, tipo_embalaje: 'CAJA', peso_kg: 2, descripcion: 'Zapatos' }],
    timeline: [],
    en_camino: null,
    prueba_entrega: null,
    importes: { flete: 45, recargos: 0, seguro: 0, total: 45, monto_cod: 0, detalle: [] },
    medio_pago: 'QR',
    pagos: [],
    facturas: [],
    recojo: null,
    es_retorno: false,
    guia_original: null,
    devolucion: null,
    reclamos: [],
    acciones: { anular: false, reimprimir: true, constancia: true, reclamar: true, devolver: true, enviar_enlace: false, pagar_qr: false, ...acciones },
    ...extra,
  },
});

const reclamo = (extra: Record<string, unknown> = {}) => ({
  id: 5,
  numero: 3,
  guia: { id: ID, numero: '90116' },
  tipo: { codigo: 'DANO', nombre: 'Daño' },
  estado: { codigo: 'EN_REVISION', nombre: 'En revisión' },
  monto_reclamado: 300,
  monto_aprobado: null,
  tope_asegurado: null,
  plazo_respuesta: '2026-12-15',
  plazo_vencido: false,
  creado_en: '2026-12-10 09:30',
  ...extra,
});

const reclamoDetalle = (timeline: unknown[] = []) => ({
  data: {
    ...reclamo(),
    descripcion: 'La caja llegó aplastada',
    resolucion: null,
    datos_bancarios: { banco: 'BNB', cuenta: '1234567', titular: 'Carla Rojas' },
    pagado_en: null,
    timeline: [
      { id: 1, tipo: 'ESTADO', autor: 'CLIENTE', texto: 'Recibido', archivo: null, fecha: '2026-12-10 09:30' },
      { id: 2, tipo: 'FOTO', autor: 'CLIENTE', texto: null, archivo: { nombre: 'caja.jpg', mime: 'image/jpeg' }, fecha: '2026-12-10 09:30' },
      { id: 3, tipo: 'MENSAJE', autor: 'EMPRESA', texto: 'Mándanos una foto del contenido, por favor.', archivo: null, fecha: '2026-12-10 10:15' },
      ...timeline,
    ],
  },
});

describe('CLI-16 Reclamos', () => {
  it('lista por estado y abre la conversación; responde con texto y adjunto', async () => {
    const user = userEvent.setup();
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
    vi.mocked(enviarFormulario).mockResolvedValue(reclamoDetalle([{ id: 4, tipo: 'MENSAJE', autor: 'CLIENTE', texto: 'Ahí va la foto.', archivo: null, fecha: '2026-12-10 10:30' }]));
    const llamadas = montarLogueado('/reclamos', {
      'GET /api/cli/reclamos': () =>
        json({ data: [reclamo(), reclamo({ id: 6, numero: 2, tipo: { codigo: 'DEMORA', nombre: 'Demora' }, estado: { codigo: 'PAGADO', nombre: 'Pagado' }, monto_aprobado: 40 })] }),
      'GET /api/cli/reclamos/5': () => json(reclamoDetalle()),
      'GET /api/cli/reclamos/5/adjuntos/2': () => new Response(new Blob(['x'])),
    });

    const tabla = await screen.findByRole('table');
    expect(within(tabla).getByText('Hasta el 15 dic')).toBeInTheDocument();
    expect(within(tabla).getByText('Bs 40,00')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Pagados' }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'GET /api/cli/reclamos' && l.url.searchParams.get('estado') === 'PAGADO')).toBe(true));
    await user.click(screen.getByRole('button', { name: 'Todos' }));

    await user.click(await within(await screen.findByRole('table')).findByText('Daño'));
    const conversacion = await screen.findByRole('list', { name: 'Conversación' });
    expect(within(conversacion).getByText('Mándanos una foto del contenido, por favor.')).toBeInTheDocument();
    expect(within(conversacion).getByText('La empresa')).toBeInTheDocument();
    await user.click(within(conversacion).getByRole('button', { name: /caja\.jpg/ }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'GET /api/cli/reclamos/5/adjuntos/2')).toBe(true));
    expect(screen.getByText('1234567')).toBeInTheDocument();

    expect(screen.getByRole('button', { name: 'Enviar' })).toBeDisabled();
    await user.type(screen.getByLabelText('Escribe a la empresa'), 'Ahí va la foto.');
    const foto = new File(['x'], 'contenido.jpg', { type: 'image/jpeg' });
    fireEvent.change(screen.getByLabelText('Adjuntos'), { target: { files: [foto] } });
    expect(screen.getByText('contenido.jpg')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Enviar' }));
    await waitFor(() => expect(enviarFormulario).toHaveBeenCalledWith('/cli/reclamos/5/mensajes', { texto: 'Ahí va la foto.', adjuntos: [foto] }));
    expect(await within(conversacion).findByText('Ahí va la foto.')).toBeInTheDocument();
    expect(screen.getByLabelText('Escribe a la empresa')).toHaveValue('');
  });

  it('nuevo reclamo desde el envío: motivo, fotos y cuenta bancaria', async () => {
    const user = userEvent.setup();
    vi.mocked(enviarFormulario).mockResolvedValue({ data: { ...reclamoDetalle().data, numero: 4 } });
    montarLogueado(`/reclamos/nuevo?guia=${ID}`, {
      [`GET /api/cli/envios/${ID}`]: () => json(detalle()),
      'GET /api/cli/reclamos/5': () => json(reclamoDetalle()),
    });

    expect(await screen.findByText('90116')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Cambiar' })).not.toBeInTheDocument();
    await user.click(screen.getByLabelText(/^Daño/));
    await user.type(screen.getByLabelText('Descripción'), 'La caja llegó aplastada');
    await user.type(screen.getByLabelText(/^Monto que reclamas/), '300,50');
    const foto = new File(['x'], 'caja.jpg', { type: 'image/jpeg' });
    fireEvent.change(screen.getByLabelText('Fotos'), { target: { files: [foto] } });
    await user.click(screen.getByLabelText('Agregar mi cuenta bancaria'));
    await user.type(screen.getByLabelText('Banco'), 'BNB');
    await user.type(screen.getByLabelText('Número de cuenta'), '1234567');
    await user.click(screen.getByRole('button', { name: 'Enviar reclamo' }));

    await waitFor(() =>
      expect(enviarFormulario).toHaveBeenCalledWith('/cli/reclamos', {
        guia_id: ID,
        tipo: 'DANO',
        descripcion: 'La caja llegó aplastada',
        monto_reclamado: '300.50',
        fotos: [foto],
        documentos: [],
        'datos_bancarios[banco]': 'BNB',
        'datos_bancarios[cuenta]': '1234567',
        'datos_bancarios[titular]': null,
        'datos_bancarios[documento]': null,
      }),
    );
    expect(await screen.findByRole('heading', { name: /Reclamo N\.º 3/ })).toBeInTheDocument();
  });

  it('nuevo reclamo sin guía: la busca por número y muestra los errores de la API', async () => {
    const user = userEvent.setup();
    const { ErrorApi } = await import('@/api/cliente');
    vi.mocked(enviarFormulario).mockRejectedValue(new ErrorApi(422, 'Datos inválidos', { descripcion: ['La descripción es obligatoria.'] }));
    montarLogueado('/reclamos/nuevo', {
      'GET /api/cli/envios': () =>
        json({
          data: [{ id: ID, numero: '90116', destinatario: 'Ana Mamani', destino: 'Cochabamba', total: 45, estado: { codigo: 'ENT', nombre: 'Entregado' }, con_incidencia: false }],
          meta: { current_page: 1, last_page: 1, total: 1 },
        }),
    });
    expect(await screen.findByRole('button', { name: 'Enviar reclamo' })).toBeDisabled();
    await user.type(screen.getByLabelText('Buscar la guía'), '90116{Enter}');
    await user.click(await within(await screen.findByRole('list', { name: 'Guías encontradas' })).findByRole('button', { name: /90116/ }));
    expect(screen.getByRole('button', { name: 'Cambiar' })).toBeInTheDocument();
    await user.click(screen.getByLabelText(/^Demora/));
    await user.click(screen.getByRole('button', { name: 'Enviar reclamo' }));
    expect(await screen.findByText('La descripción es obligatoria.')).toBeInTheDocument();
  });
});

describe('CLI-17 Devoluciones', () => {
  const datosDevolucion = {
    data: {
      puede: true,
      motivo: null,
      original: { id: ID, numero: '90116', servicio: 'Express', destinatario: 'Ana Mamani', destino: 'Cochabamba', entregada_en: '2026-12-10 11:00' },
      piezas: [
        { codigo: '90116-1', tipo_embalaje: 'CAJA', peso_kg: 2, descripcion: 'Zapatos' },
        { codigo: '90116-2', tipo_embalaje: 'CAJA', peso_kg: 1, descripcion: 'Cartera' },
      ],
      devuelve: { nombre: 'Ana Mamani', celular: '70000001', direccion: { ciudad_id: 2, calle: 'Calle Sucre', numero: '10', zona_barrio: 'Centro', referencia: null, lat: -17.39, lng: -66.15 } },
      destino_sugerido: { direccion_id: 11, alias: 'Casa' },
      servicio_id: 3,
    },
  };
  const rutas = {
    'GET /api/cli/catalogos': () =>
      json({
        data: {
          ciudades: [
            { id: 1, codigo: 'LPB', nombre: 'La Paz', departamento: 'La Paz' },
            { id: 2, codigo: 'CBB', nombre: 'Cochabamba', departamento: 'Cochabamba' },
          ],
          sucursales: [{ id: 8, nombre: 'Central La Paz', direccion: 'Av. Camacho 100', ciudad_id: 1, horarios: [] }],
          tipos_embalaje: [],
          tipos_documento: [],
          tipos_envio: [],
          categorias: [],
          articulos_restringidos: [],
          servicios: [],
          seguros: [],
        },
      }),
    'GET /api/cli/direcciones': () => json({ data: [{ id: 11, alias: 'Casa', ciudad: { id: 1, nombre: 'La Paz' }, calle: 'Av. 6 de Agosto', numero: '2100', zona_barrio: 'San Jorge' }] }),
    'GET /api/cli/zonas/ubicar': () => json({ data: { cobertura: true, zona: { codigo: 'Z1', nombre: 'Centro', es_extendida: false } } }),
    [`GET /api/cli/envios/${ID}/devolucion`]: () => json(datosDevolucion),
  };

  it('desde el detalle: prellenada, elige piezas y destino; al crearla, QR y enlace por WhatsApp', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado(`/envios/${ID}`, {
      ...rutas,
      [`GET /api/cli/envios/${ID}`]: () => json(detalle({ reclamos: [{ id: 5, numero: 3, estado: 'En revisión' }] })),
      [`POST /api/cli/envios/${ID}/devolucion`]: () =>
        json(
          {
            data: {
              guia: { id: RET, numero: '90120', estado: 'PRE', total: 30, medio_pago: 'QR', guia_original: '90116' },
              recojo: { solicitud_id: 9, desde: '2026-12-11 09:00', hasta: '2026-12-11 12:00' },
              qr: { codigo: 'Q9', estado: 'ESPERANDO', monto: 30, qr: 'SIMULADO|Q9|30', vence_en: '2026-12-10 12:00', segundos_restantes: 500, pagado_en: null },
              enlaces: {},
            },
          },
          201,
        ),
      [`POST /api/cli/envios/${RET}/enviar-enlace`]: () => json({ message: 'Le enviamos el enlace por WhatsApp.', enlace: 'http://x/?guia=90120' }),
    });

    // En el detalle: su reclamo y las acciones.
    expect(await screen.findByRole('link', { name: 'N.º 3' })).toHaveAttribute('href', '/reclamos/5');
    expect(screen.getByRole('link', { name: /Hacer un reclamo/ })).toHaveAttribute('href', `/reclamos/nuevo?guia=${ID}`);
    await user.click(screen.getByRole('link', { name: /Crear devolución/ }));

    expect(await screen.findByRole('heading', { name: 'Crear devolución' })).toBeInTheDocument();
    expect(screen.getByLabelText('Nombre')).toHaveValue('Ana Mamani');
    expect(screen.getByLabelText('Calle o avenida')).toHaveValue('Calle Sucre');
    await user.click(screen.getByLabelText(/90116-2/));
    fireEvent.change(screen.getByLabelText('Horario'), { target: { value: 'TARDE' } });
    await user.click(screen.getByText('La retiro en una sucursal'));
    await user.selectOptions(screen.getByLabelText('Sucursal donde la retiro'), '8');
    await user.click(screen.getByRole('button', { name: 'Crear devolución' }));

    expect(await screen.findByText('Devolución 90120')).toBeInTheDocument();
    const cuerpo = llamadas.find((l) => l.clave === `POST /api/cli/envios/${ID}/devolucion`)?.cuerpo as Record<string, unknown>;
    expect(cuerpo).toMatchObject({
      paga: 'REMITENTE',
      piezas: ['90116-1'],
      devuelve: { nombre: 'Ana Mamani', celular: '70000001', direccion: { ciudad_id: 2, calle: 'Calle Sucre', lat: -17.39 } },
      recojo: { modo: 'DIRECCION', desde: '14:00', hasta: '18:00' },
      destino: { sucursal_id: 8 },
    });
    expect(screen.getByText(/Esperando pago/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Enviar enlace por WhatsApp' }));
    expect(await screen.findByText('Le enviamos el enlace por WhatsApp.')).toBeInTheDocument();
  });

  it('si ya no se puede, explica por qué', async () => {
    montarLogueado(`/envios/${ID}/devolucion`, {
      ...rutas,
      [`GET /api/cli/envios/${ID}/devolucion`]: () => json({ data: { ...datosDevolucion.data, puede: false, motivo: 'Este envío ya tiene una devolución.' } }),
    });
    expect(await screen.findByText('Este envío ya tiene una devolución.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Crear devolución' })).not.toBeInTheDocument();
  });

  it('la guía de retorno enlaza a la original y reenvía el enlace', async () => {
    const user = userEvent.setup();
    montarLogueado(`/envios/${RET}`, {
      [`GET /api/cli/envios/${RET}`]: () =>
        json(
          detalle({ id: RET, numero: '90120', estado: { codigo: 'PRE', nombre: 'Pre-guía' }, es_retorno: true, guia_original: { id: ID, numero: '90116' } }, { devolver: false, enviar_enlace: true }),
        ),
      [`POST /api/cli/envios/${RET}/enviar-enlace`]: () => json({ message: 'Le enviamos el enlace por WhatsApp.' }),
    });
    expect(await screen.findByRole('link', { name: '90116' })).toHaveAttribute('href', `/envios/${ID}`);
    expect(screen.queryByRole('link', { name: /Crear devolución/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Enviar enlace a quien devuelve' }));
    expect(await screen.findByText('Le enviamos el enlace por WhatsApp.')).toBeInTheDocument();
  });
});
