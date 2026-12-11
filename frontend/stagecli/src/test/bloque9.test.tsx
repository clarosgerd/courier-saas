import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { vi } from 'vitest';
import { enviarFormulario } from '@/api/cliente';
import { json, montarLogueado } from './utiles';

// La subida (multipart) se simula: en jsdom, su `File` y el `FormData` de Node no se aceptan entre sí.
vi.mock('@/api/cliente', async (original) => ({ ...(await original<typeof import('@/api/cliente')>()), enviarFormulario: vi.fn() }));

const casillero = {
  id: 1,
  codigo: 'BOX1000',
  estado: 'ACTIVO',
  warehouse: { id: 10, nombre: 'Warehouse Miami' },
  sucursal_destino: { id: 5, nombre: 'La Paz Centro', ciudad: 'La Paz' },
  tarifa: { nombre: 'Miami estándar', modalidad: 'AEREO_CARGA', usd_kg: 30, cobrable: 'MAYOR_REAL_VOL', factor_volumetrico: 6000, redondeo_kg: 0.5, minimo_kg: 1 },
  paquetes_mes: 2,
  prealertas_pendientes: 1,
  direccion_de_compra: {
    nombre: 'Carla Rojas BOX1000',
    direccion: '8400 NW 25th St, Doral, FL 33122, USA',
    telefono: '+1 305 555 0100',
    indicacion: 'Pon tu código BOX1000 junto a tu nombre en cada compra.',
  },
  tipo_cambio: 6.96,
};
const prealerta = (extra: Record<string, unknown> = {}) => ({
  id: 5,
  tienda: 'Amazon',
  transportista_ext: 'UPS',
  tracking: '1Z999AA10123456784',
  contenido: 'Audífonos',
  valor_usd: 89.9,
  categoria: null,
  tiene_factura: false,
  estado: 'PENDIENTE',
  guia_id: null,
  creada_en: '2026-12-10T14:00:00Z',
  ...extra,
});
const paquete = (extra: Record<string, unknown> = {}) => ({
  id: 7,
  codigo: 'UBB-B00000007-1/1',
  estado: 'LISTO',
  estado_publico: 'Listo para retirar',
  tienda: 'Nike',
  contenido: 'Zapatillas',
  categoria: 'NORMAL',
  tiene_foto: false,
  peso_cobrable_kg: 1.5,
  importe_usd: 45,
  importe_bs_hoy: 313.2,
  pagado: false,
  recibido_en: '2026-12-08T15:00:00Z',
  ...extra,
});
const detalle = (extra: Record<string, unknown> = {}) => ({
  data: {
    ...paquete(),
    tracking: 'NK-123456',
    peso_real_kg: 1.2,
    peso_volumetrico_kg: 1.5,
    embarque: { codigo: 'EMB-0003', modalidad: 'Aéreo' },
    factura_id: null,
    rastreo: [
      {
        empresa: 'Empresa Demo',
        eventos: [
          { estado: 'BOX_MIA', nombre: 'Recibido en Miami', ocurrido_en: '2026-12-08T15:00:00Z' },
          { estado: 'BOX_LST', nombre: 'Listo para retirar', ocurrido_en: '2026-12-10T13:30:00Z' },
        ],
      },
    ],
    ...extra,
  },
});
const catalogos = {
  'GET /api/cli/catalogos': () =>
    json({
      data: {
        ciudades: [
          { id: 3, codigo: 'CBB', nombre: 'Cochabamba', departamento: 'Cochabamba' },
          { id: 4, codigo: 'SRE', nombre: 'Sucre', departamento: 'Chuquisaca' },
        ],
        sucursales: [{ id: '5', nombre: 'La Paz Centro' }],
        tipos_embalaje: [],
        servicios: [],
        categorias: [{ codigo: 'NORMAL', descripcion: 'Carga general', etiqueta: 'General', aceptada: true }],
      },
    }),
};

describe('Abrir el casillero', () => {
  it('elige la sucursal y muestra la dirección de Miami', async () => {
    const u = userEvent.setup();
    let abierto = false;
    const llamadas = montarLogueado('/casillero', {
      ...catalogos,
      'GET /api/cli/casillero': () => json({ data: abierto ? casillero : null }),
      'POST /api/cli/casillero': () => {
        abierto = true;
        return json({ data: casillero }, 201);
      },
      'GET /api/cli/casillero/prealertas': () => json({ data: [] }),
    });

    const abrir = await screen.findByRole('button', { name: /Abrir mi casillero/ });
    expect(abrir).toBeDisabled();
    await screen.findByRole('option', { name: 'La Paz Centro' });
    await u.selectOptions(screen.getByLabelText('¿Dónde retiras tus compras?'), 'La Paz Centro');
    await u.click(abrir);

    expect(await screen.findByText('Carla Rojas BOX1000')).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/casillero')!.cuerpo).toEqual({ sucursal_destino_id: 5 });
    expect(screen.getByText('8400 NW 25th St, Doral, FL 33122, USA')).toBeInTheDocument();
    expect(screen.getByText('USD 30,00/kg')).toBeInTheDocument();
    expect(screen.getByText('Todavía no cargaste prealertas.')).toBeInTheDocument();
  });
});

describe('Prealertas', () => {
  const rutas = (lista: unknown[]) => ({
    ...catalogos,
    'GET /api/cli/casillero': () => json({ data: casillero }),
    'GET /api/cli/casillero/prealertas': () => json({ data: lista }),
    'DELETE /api/cli/casillero/prealertas/5': () => json({ data: { id: 5, estado: 'CANCELADA' } }),
  });

  it('carga una prealerta con su factura', async () => {
    const u = userEvent.setup();
    vi.mocked(enviarFormulario).mockResolvedValue({ data: prealerta() });
    montarLogueado('/casillero', rutas([]));

    await u.click(await screen.findByRole('button', { name: /Nueva prealerta/ }));
    const d = screen.getByRole('dialog');
    await u.type(within(d).getByLabelText('Tienda'), 'Amazon');
    await u.selectOptions(within(d).getByLabelText('Transportista en EE. UU.'), 'UPS');
    await u.type(within(d).getByLabelText('Tracking'), '1Z999AA10123456784');
    await u.type(within(d).getByLabelText('Valor de la compra (USD)'), '89,90');
    await u.type(within(d).getByLabelText('Contenido'), 'Audífonos');
    fireEvent.change(d.querySelector('input[type=file]')!, { target: { files: [new File(['%PDF'], 'factura.pdf', { type: 'application/pdf' })] } });
    await u.click(within(d).getByRole('button', { name: 'Cargar prealerta' }));

    expect(await screen.findByText('Prealerta cargada: te avisamos cuando llegue a Miami')).toBeInTheDocument();
    const [ruta, campos] = vi.mocked(enviarFormulario).mock.calls.at(-1)!;
    expect(ruta).toBe('/cli/casillero/prealertas');
    expect(campos).toMatchObject({ tienda: 'Amazon', transportista_ext: 'UPS', tracking: '1Z999AA10123456784', contenido: 'Audífonos', valor_usd: '89.90', categoria: null });
    expect((campos.factura as File).name).toBe('factura.pdf');
  });

  it('muestra los errores de la prealerta', async () => {
    const u = userEvent.setup();
    const { ErrorApi } = await import('@/api/cliente');
    vi.mocked(enviarFormulario).mockRejectedValue(new ErrorApi(422, 'Datos inválidos', { tracking: ['Ya hay una prealerta con ese tracking.'] }));
    montarLogueado('/casillero', rutas([]));

    await u.click(await screen.findByRole('button', { name: /Nueva prealerta/ }));
    await u.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Cargar prealerta' }));
    expect(await screen.findByText('Ya hay una prealerta con ese tracking.')).toBeInTheDocument();
  });

  it('corrige y anula una prealerta pendiente; la que llegó no se toca', async () => {
    const u = userEvent.setup();
    vi.mocked(enviarFormulario).mockResolvedValue({ data: prealerta({ contenido: 'Audífonos Sony' }) });
    const llamadas = montarLogueado('/casillero', rutas([prealerta(), prealerta({ id: 6, tienda: 'Nike', tracking: 'NK-1', estado: 'RECIBIDA' })]));

    expect(await screen.findByText('Llegó a Miami')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Corregir la prealerta de Nike' })).not.toBeInTheDocument();

    await u.click(screen.getByRole('button', { name: 'Corregir la prealerta de Amazon' }));
    const d = screen.getByRole('dialog');
    expect(within(d).getByLabelText('Tracking')).toHaveValue('1Z999AA10123456784');
    await u.type(within(d).getByLabelText('Contenido'), ' Sony');
    await u.click(within(d).getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(vi.mocked(enviarFormulario).mock.calls.at(-1)![0]).toBe('/cli/casillero/prealertas/5'));
    expect(vi.mocked(enviarFormulario).mock.calls.at(-1)![1]).toMatchObject({ contenido: 'Audífonos Sony' });

    await u.click(await screen.findByRole('button', { name: 'Anular la prealerta de Amazon' }));
    await u.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Anular' }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'DELETE /api/cli/casillero/prealertas/5')).toBe(true));
    expect(await screen.findByText('Anulamos la prealerta')).toBeInTheDocument();
  });
});

describe('Paquetes', () => {
  it('lista por pestaña y abre el detalle con el rastreo', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/casillero', {
      ...catalogos,
      'GET /api/cli/casillero': () => json({ data: casillero }),
      'GET /api/cli/casillero/prealertas': () => json({ data: [] }),
      'GET /api/cli/casillero/paquetes': () => json({ data: [paquete()] }),
      'GET /api/cli/casillero/paquetes/7': () => json(detalle()),
    });

    await u.click(await screen.findByRole('tab', { name: 'Listos para retirar' }));
    await u.click(await screen.findByRole('button', { name: /Nike · Zapatillas/ }));
    expect(llamadas.find((l) => l.clave === 'GET /api/cli/casillero/paquetes')!.url.searchParams.get('estado')).toBe('LISTO');

    expect(await screen.findByText('Casillero · Empresa Demo')).toBeInTheDocument();
    expect(screen.getByText('Recibido en Miami', { selector: 'b' })).toBeInTheDocument();
    expect(screen.getByText('10 dic, 09:30')).toBeInTheDocument();
    expect(screen.getByText('EMB-0003 · Aéreo')).toBeInTheDocument();
    expect(screen.getByText('Bs 313,20 con el dólar de hoy')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Enviar a otra ciudad/ })).not.toBeInTheDocument();
    expect(screen.getByText('Para mandarlo a otra ciudad, primero págalo.')).toBeInTheDocument();
  });

  it('paga el paquete con QR', async () => {
    const u = userEvent.setup();
    const cobro = { codigo: 'QR-9', estado: 'ESPERANDO', monto: 313.2, qr: 'texto-qr', vence_en: '2026-12-10T15:00:00Z', segundos_restantes: 600, pagado_en: null };
    const llamadas = montarLogueado('/casillero/paquetes/7', {
      ...catalogos,
      'GET /api/cli/casillero/paquetes/7': () => json(detalle()),
      'POST /api/cli/casillero/paquetes/7/pagar': () => json({ data: cobro }, 201),
      'GET /api/cli/casillero/paquetes/7/qr': () => json({ data: cobro }),
    });

    await u.click(await screen.findByRole('button', { name: /Pagar con QR/ }));
    expect(await screen.findByRole('dialog', { name: /Pagar UBB-B00000007/ })).toBeInTheDocument();
    expect(llamadas.some((l) => l.clave === 'POST /api/cli/casillero/paquetes/7/pagar')).toBe(true);
  });

  it('muestra por qué no se puede pagar', async () => {
    const u = userEvent.setup();
    montarLogueado('/casillero/paquetes/7', {
      ...catalogos,
      'GET /api/cli/casillero/paquetes/7': () => json(detalle()),
      'POST /api/cli/casillero/paquetes/7/pagar': () => json({ message: 'x', errors: { paquete: ['El paquete UBB-B00000007-1/1 no tiene nada para pagar (EN_MIAMI).'] } }, 422),
    });

    await u.click(await screen.findByRole('button', { name: /Pagar con QR/ }));
    expect(await screen.findByText(/no tiene nada para pagar/)).toBeInTheDocument();
  });

  it('pagado y en Bolivia: lo manda a otra ciudad con una courier aliada', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/casillero/paquetes/7', {
      ...catalogos,
      'GET /api/cli/casillero/paquetes/7': () => json(detalle({ pagado: true, factura_id: 12 })),
      'GET /api/cli/casillero/interior': () => json({ data: [{ empresa_id: 'courier-sur', empresa: 'Courier Sur', ciudades: ['CBB', 'SRE'], servicio: 'Estándar' }] }),
      'POST /api/cli/casillero/paquetes/7/interior': () => json({ data: { id: 1, estado: 'PENDIENTE' } }, 201),
    });

    expect(await screen.findByRole('button', { name: /Descargar factura/ })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Pagar con QR/ })).not.toBeInTheDocument();
    await u.click(screen.getByRole('button', { name: /Enviar a otra ciudad/ }));
    const d = await screen.findByRole('dialog');
    await within(d).findByRole('option', { name: 'Courier Sur · Estándar' });
    expect(within(d).getByLabelText('Ciudad')).toBeDisabled();
    await u.selectOptions(within(d).getByLabelText('Courier'), 'Courier Sur · Estándar');
    await u.selectOptions(within(d).getByLabelText('Ciudad'), 'Sucre');
    await u.type(within(d).getByLabelText('Dirección de entrega'), 'Calle Bolívar 50');
    await u.click(within(d).getByRole('button', { name: 'Pedir el envío' }));

    await waitFor(() =>
      expect(llamadas.find((l) => l.clave === 'POST /api/cli/casillero/paquetes/7/interior')?.cuerpo).toEqual({
        empresa_id: 'courier-sur',
        ciudad_destino: 'SRE',
        direccion: 'Calle Bolívar 50',
        referencia: null,
      }),
    );
    expect(await screen.findByText('Pedimos el envío: te avisamos cuando la courier lo acepte')).toBeInTheDocument();
  });

  it('si ya fue a otra ciudad muestra los dos tramos y no lo ofrece de nuevo', async () => {
    montarLogueado('/casillero/paquetes/7', {
      ...catalogos,
      'GET /api/cli/casillero/paquetes/7': () =>
        json(
          detalle({
            pagado: true,
            rastreo: [...detalle().data.rastreo, { empresa: 'Courier Sur', guia: '5001', eventos: [{ estado: 'REC', nombre: 'Recogido', ocurrido_en: '2026-12-10T18:00:00Z' }] }],
          }),
        ),
    });

    expect(await screen.findByText('Envío a otra ciudad · Courier Sur')).toBeInTheDocument();
    expect(screen.getByText(/guía 5001/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Enviar a otra ciudad/ })).not.toBeInTheDocument();
  });
});

describe('Calculadora', () => {
  it('calcula con peso y medidas', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/casillero', {
      ...catalogos,
      'GET /api/cli/casillero': () => json({ data: casillero }),
      'GET /api/cli/casillero/prealertas': () => json({ data: [] }),
      'POST /api/cli/casillero/cotizar': () =>
        json({ data: { peso_real_kg: 1.2, peso_volumetrico_kg: 1.5, peso_cobrable_kg: 1.5, usd_kg: 30, importe_usd: 45, tipo_cambio: 6.96, importe_bs: 313.2 } }),
    });

    await u.type(await screen.findByLabelText('Peso (kg)'), '1,2');
    await u.type(screen.getByLabelText('Largo'), '30');
    await u.type(screen.getByLabelText('Ancho'), '20');
    await u.type(screen.getByLabelText('Alto'), '15');
    await u.click(screen.getByRole('button', { name: /Calcular/ }));

    expect(await screen.findByText('Se cobran 1.5 kg (volumétrico 1.5 kg).')).toBeInTheDocument();
    expect(screen.getByText('USD 45,00')).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/casillero/cotizar')!.cuerpo).toEqual({ peso_kg: 1.2, largo_cm: 30, ancho_cm: 20, alto_cm: 15 });
  });
});
