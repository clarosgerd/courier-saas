import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { inicioVacio, json, montarLogueado, perfil, type Ruta } from './utiles';

const catalogos = {
  data: {
    ciudades: [
      { id: 1, codigo: 'LPB', nombre: 'La Paz', departamento: 'La Paz' },
      { id: 3, codigo: 'CBB', nombre: 'Cochabamba', departamento: 'Cochabamba' },
    ],
    sucursales: [{ id: '5', abreviatura: 'LPZ', nombre: 'La Paz Centro', ciudad_id: '1', direccion: 'Av. Arce 1', telefono: '', lat: null, lng: null, horarios: [] }],
    tipos_embalaje: [
      { codigo: 'SOBRE', descripcion: 'Sobre', requiere_dimensiones: false, peso_maximo_kg: 2 },
      { codigo: 'CAJA', descripcion: 'Caja', requiere_dimensiones: true, peso_maximo_kg: null },
    ],
    tipos_documento: [],
    tipos_envio: [],
    categorias: [],
    articulos_restringidos: [],
    servicios: [
      {
        id: '1',
        codigo: 'EXP',
        nombre: 'Express',
        ambito: 'NACIONAL',
        tipo_carga: '',
        horas_compromiso: '24',
        admite_seguro: true,
        permite_ventana_entrega: false,
        permite_cambio_fecha: true,
        permite_cambio_lugar: true,
      },
      {
        id: '2',
        codigo: 'STD',
        nombre: 'Estándar',
        ambito: 'NACIONAL',
        tipo_carga: '',
        horas_compromiso: '',
        admite_seguro: false,
        permite_ventana_entrega: false,
        permite_cambio_fecha: true,
        permite_cambio_lugar: true,
      },
    ],
    seguros: [],
  },
};

const opcion = (id: string, nombre: string, total: number, extra = {}) => ({
  servicio: { id, codigo: nombre.slice(0, 3).toUpperCase(), nombre, ambito: 'NACIONAL', horas_compromiso: '24' },
  disponible: true,
  motivo: null,
  aviso: null,
  total,
  desglose: { flete: total - 5, recargos: [{ codigo: 'COMB', nombre: 'Combustible', importe: 5 }], seguro: 0 },
  peso_real_kg: 0.3,
  peso_volumetrico_kg: null,
  peso_tarifable_kg: 0.5,
  cantidad_piezas: 1,
  fecha_estimada: '2026-12-10',
  zona_extendida: false,
  ...extra,
});

const cotizacion = {
  data: {
    origen: { ciudad: { id: 1, nombre: 'La Paz' }, sucursal_id: '5' },
    destino: { ciudad: { id: 3, nombre: 'Cochabamba' }, zona: null, cobertura: true },
    servicios: [opcion('1', 'Express', 45), opcion('2', 'Estándar', 30, { disponible: false, motivo: 'SIN_TARIFA', total: null, desglose: null })],
    nota: 'Cobramos el mayor entre el peso real y el volumétrico.',
  },
};

const casa = {
  id: '11',
  alias: 'Casa',
  ciudad: { id: 1, nombre: 'La Paz' },
  calle: 'Av. 6 de Agosto',
  numero: '2100',
  piso_depto: '',
  zona_barrio: 'Sopocachi',
  referencia: '',
  lat: -16.5,
  lng: -68.1,
  zona: null,
  predeterminada: true,
  sirve_recojo: true,
  contacto_sitio: '',
  celular_sitio: '',
  horario_recepcion: null,
  tiene_foto: false,
  tiene_audio: false,
  ventanas_recojo: [],
};
const oficinaAna = { ...casa, id: '21', alias: 'Oficina', ciudad: { id: 3, nombre: 'Cochabamba' }, calle: 'Av. Ballivián', numero: '550', sirve_recojo: false };
const ana = { id: '9', nombre: 'Ana Flores', empresa: '', celular: '76543298', email: '', documento: { tipo: 'CI', numero: '7845123' }, nit: '', direcciones_count: 1, ultimo_envio: null };

const opcionesRecojo = {
  data: {
    primera_fecha: '2026-12-10',
    aviso_corte: null,
    fecha: '2026-12-10',
    modo: 'FRANJAS',
    horarios: [
      { codigo: 'MANANA', tipo: 'FRANJA', desde: '08:00', hasta: '13:00' },
      { codigo: 'TARDE', tipo: 'FRANJA', desde: '14:00', hasta: '19:00' },
    ],
    recojo_programado: null,
  },
};

const validacion = {
  data: { cotizacion: { total: 45, flete: 40, seguro: 0, recargos: [{ concepto: 'Combustible', importe: 5 }], peso_tarifable_kg: 0.5 }, modalidad_pago: 'PREPAGO', recojo: null, cupon: null },
};

const qr = (estado: string) => ({
  data: {
    codigo: 'QR-1',
    estado,
    monto: 45,
    qr: estado === 'ESPERANDO' ? 'SIMULADO|QR-1|45.00' : null,
    vence_en: '2026-12-10 10:10:00',
    segundos_restantes: estado === 'ESPERANDO' ? 600 : 0,
    pagado_en: null,
  },
});

const creado = {
  data: {
    guia: {
      id: 'g-1',
      numero: '90116',
      estado: 'RAS',
      total: 45,
      modalidad_pago: 'PREPAGO',
      medio_pago: 'QR',
      total_piezas: 1,
      pagado_cupon: 0,
      pagado_saldo_favor: 0,
      por_pagar: 45,
      imprime_mensajero: false,
    },
    recojo: { solicitud_id: '3', desde: '2026-12-10 08:00', hasta: '2026-12-10 13:00', estado: 'PUBLICADA' },
    qr: qr('ESPERANDO').data,
    enlaces: { etiquetas: '/api/cli/envios/g-1/etiquetas', guia_electronica: '/api/cli/envios/g-1/guia-electronica', seguimiento: 'http://demo.test/?guia=90116' },
  },
};

/** La API de la pre-guía con todo lo necesario para el recorrido feliz. */
function rutasEnvio(extra: Record<string, Ruta> = {}): Record<string, Ruta> {
  return {
    'GET /api/cli/inicio': () => json(inicioVacio),
    'GET /api/cli/catalogos': () => json(catalogos),
    'GET /api/cli/direcciones': () => json({ data: [casa] }),
    'GET /api/cli/recojo/opciones': () => json(opcionesRecojo),
    'GET /api/cli/destinatarios': () => json({ data: [ana] }),
    'GET /api/cli/destinatarios/9': () => json({ data: { ...ana, direcciones: [oficinaAna] } }),
    'POST /api/cli/cotizar': () => json(cotizacion),
    'POST /api/cli/envios/validar': () => json(validacion),
    'GET /api/cli/saldo-a-favor': () => json({ data: { saldo_a_favor: 0, movimientos: [] } }),
    'POST /api/cli/envios': () => json(creado, 201),
    'GET /api/cli/envios/g-1/qr': () => json(qr('ESPERANDO')),
    ...extra,
  };
}

/** Pasos 1 a 3 con la dirección de la libreta, la franja de la mañana, Ana y su oficina, y Express. */
async function hastaElPago(u: ReturnType<typeof userEvent.setup>) {
  await u.click(await screen.findByRole('radio', { name: /Casa/ }));
  await u.click(await screen.findByRole('radio', { name: /Mañana 08:00–13:00/ }));
  await u.click(screen.getByRole('button', { name: 'Siguiente' }));

  await u.click(await screen.findByRole('button', { name: /Ana Flores/ }));
  await u.click(await screen.findByRole('radio', { name: /Oficina/ }));
  await u.click(screen.getByRole('button', { name: 'Siguiente' }));

  await u.selectOptions(await screen.findByLabelText('Embalaje'), 'SOBRE');
  await u.type(screen.getByLabelText('Peso (kg)'), '0,3');
  await u.click(await screen.findByRole('radio', { name: 'Elegir Express' }));
  await u.click(screen.getByRole('button', { name: 'Siguiente' }));
  await screen.findByRole('complementary', { name: 'Tu tarifa' });
}

describe('CLI-04 · cotizador', () => {
  it('cotiza por ciudad y piezas, muestra cada servicio y lleva al asistente con el elegido', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/cotizar', rutasEnvio());

    await screen.findAllByRole('option', { name: 'La Paz' });
    await u.selectOptions(screen.getByLabelText('Desde'), '1');
    await u.selectOptions(screen.getByLabelText('Hasta'), '3');
    await u.selectOptions(screen.getByLabelText('Embalaje'), 'CAJA');
    await u.type(screen.getByLabelText('Peso (kg)'), '2,5');
    await u.type(screen.getByLabelText('Largo (cm)'), '30');
    await u.clear(screen.getByLabelText('Cantidad'));
    await u.type(screen.getByLabelText('Cantidad'), '2');
    await u.click(screen.getByRole('button', { name: 'Cotizar' }));

    const express = await screen.findByRole('article', { name: 'Express' });
    expect(express).toHaveTextContent('Bs 45,00');
    expect(express).toHaveTextContent('Llega el jueves 10');
    await u.click(within(express).getByRole('button', { name: /Ver desglose/ }));
    expect(express).toHaveTextContent('Combustible');
    expect(screen.getByRole('article', { name: 'Estándar' })).toHaveTextContent('No hace esa ruta');
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/cotizar')?.cuerpo).toMatchObject({
      origen: { ciudad_id: 1 },
      destino: { ciudad_id: 3 },
      piezas: [{ tipo_embalaje: 'CAJA', peso_kg: 2.5, largo_cm: 30, cantidad: 2 }],
      seguro: null,
    });

    await u.click(within(express).getByRole('button', { name: 'Enviar con este servicio' }));
    expect(await screen.findByRole('heading', { name: 'Enviar un paquete' })).toBeInTheDocument();
  });

  it('con la cuenta pendiente se puede cotizar, pero no enviar', async () => {
    const u = userEvent.setup();
    montarLogueado('/', rutasEnvio(), perfil({ estado: 'PENDIENTE' }));
    await u.click(await screen.findByRole('link', { name: /Cotizar un envío/ }));
    await screen.findAllByRole('option', { name: 'La Paz' });
    await u.selectOptions(screen.getByLabelText('Desde'), '1');
    await u.selectOptions(screen.getByLabelText('Hasta'), '3');
    await u.type(screen.getByLabelText('Peso (kg)'), '1');
    await u.click(screen.getByRole('button', { name: 'Cotizar' }));
    expect(await screen.findByRole('article', { name: 'Express' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Enviar con este servicio' })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Enviar paquete' })).not.toBeInTheDocument();
  });
});

describe('CLI-05 a 09 · asistente de pre-guía', () => {
  it('recojo, destinatario de la libreta, piezas y QR: crea la guía una sola vez y espera el pago', async () => {
    const u = userEvent.setup();
    let pagado = false;
    const llamadas = montarLogueado('/enviar', rutasEnvio({ 'GET /api/cli/envios/g-1/qr': () => json(qr(pagado ? 'PAGADO' : 'ESPERANDO')) }));

    await hastaElPago(u);
    expect(screen.getByRole('complementary', { name: 'Tu tarifa' })).toHaveTextContent('Bs 45,00');
    await u.click(screen.getByRole('button', { name: 'Confirmar envío' }));

    expect(await screen.findByRole('heading', { name: 'Tu envío está listo' })).toBeInTheDocument();
    expect(screen.getByText('90116')).toBeInTheDocument();
    expect(screen.getByText(/Pasamos a recogerlo el 10-dic de 08:00 a 13:00/)).toBeInTheDocument();
    expect(screen.getByText(/Esperando pago/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Simular pago/ })).toBeInTheDocument();

    const envio = llamadas.find((l) => l.clave === 'POST /api/cli/envios')!;
    expect(envio.headers.get('Idempotency-Key')).toMatch(/^[0-9a-f-]{36}$/);
    expect(envio.cuerpo).toMatchObject({
      entrega_courier: 'RECOJO',
      recojo: { direccion_id: 11, fecha: '2026-12-10', desde: '08:00', hasta: '13:00' },
      destinatario: { contacto_id: 9, documento: '7845123' },
      entrega: { direccion_id: 21 },
      piezas: [{ tipo_embalaje: 'SOBRE', peso_kg: 0.3 }],
      servicio_id: 1,
      seguro: null,
      pago: { medio: 'QR', saldo_favor: false },
      // Sin NIT ni carnet en la cuenta, la factura sale con los datos de la cuenta (no se manda).
      factura: null,
    });

    pagado = true;
    expect(await screen.findByText('Pago recibido', {}, { timeout: 6000 })).toBeInTheDocument();
  });

  it('pide lo que falta antes de seguir y lleva al paso del error que devuelve la API', async () => {
    const u = userEvent.setup();
    montarLogueado('/enviar', rutasEnvio({ 'POST /api/cli/envios': () => json({ message: 'x', errors: { 'recojo.desde': ['Ese horario ya no está disponible.'] } }, 422) }));

    await u.click(await screen.findByRole('button', { name: 'Siguiente' }));
    expect(await screen.findByText('Elige dónde lo recogemos.')).toBeInTheDocument();

    await hastaElPago(u);
    await u.click(screen.getByRole('button', { name: 'Confirmar envío' }));
    expect(await screen.findByText('Ese horario ya no está disponible.')).toBeInTheDocument();
    expect(screen.getByRole('radio', { name: /Recójanlo en mi dirección/ })).toBeInTheDocument();
  });

  it('lo deja en sucursal, destinatario nuevo con su ubicación, y paga al llegar con un cupón', async () => {
    const u = userEvent.setup();
    vi.stubGlobal('navigator', { ...navigator, geolocation: { getCurrentPosition: (ok: PositionCallback) => ok({ coords: { latitude: -17.3935, longitude: -66.157 } } as GeolocationPosition) } });
    const llamadas = montarLogueado(
      '/enviar',
      rutasEnvio({
        'GET /api/cli/zonas/ubicar': () => json({ data: { cobertura: true, zona: { id: '4', codigo: 'Z04', nombre: 'Queru Queru', es_extendida: false } } }),
        'POST /api/cli/cupones/validar': () => json({ data: { codigo: 'BIENVENIDA10', tipo: 'PORCENTAJE', cubre: 4.5, resto: 40.5, saldo_despues: null, envios_restantes_despues: null } }),
        'POST /api/cli/envios/validar': (req) =>
          req.json().then((b: { pago?: { cupon?: string } }) => json({ data: { ...validacion.data, cupon: b.pago?.cupon ? { cubre: 4.5, resto: 40.5 } : null } })),
        'POST /api/cli/envios': () => json({ data: { ...creado.data, qr: null, recojo: null, guia: { ...creado.data.guia, medio_pago: 'SUCURSAL', por_pagar: 40.5, pagado_cupon: 4.5 } } }, 201),
      }),
    );

    await u.click(await screen.findByRole('radio', { name: /Lo llevo a una sucursal/ }));
    await u.selectOptions(screen.getByLabelText('Sucursal donde lo dejas'), '5');
    await u.click(screen.getByRole('button', { name: 'Siguiente' }));

    await u.type(await screen.findByLabelText('Nombre del destinatario'), 'Luis Rojas');
    await u.type(screen.getByLabelText('Celular del destinatario'), '70011122');
    await u.selectOptions(screen.getByLabelText('Ciudad'), '3');
    await u.type(screen.getByLabelText('Calle o avenida'), 'Av. América');
    await u.type(screen.getByLabelText('Referencia'), 'Portón negro');
    await u.click(screen.getByRole('button', { name: /Usar mi ubicación/ }));
    expect(await screen.findByText('Zona Z04 – Queru Queru')).toBeInTheDocument();
    await u.click(screen.getByRole('button', { name: 'Siguiente' }));

    await u.type(await screen.findByLabelText('Peso (kg)'), '1');
    await u.click(await screen.findByRole('radio', { name: 'Elegir Express' }));
    await u.click(screen.getByRole('button', { name: 'Siguiente' }));

    await u.click(await screen.findByRole('radio', { name: /Pagar en la sucursal/ }));
    await u.type(screen.getByLabelText('Cupón'), 'bienvenida10');
    await u.click(screen.getByRole('button', { name: 'Aplicar' }));
    expect(await screen.findByText('El cupón BIENVENIDA10 cubre Bs 4,50')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('complementary', { name: 'Tu tarifa' })).toHaveTextContent('Bs 40,50'));
    await u.click(screen.getByRole('button', { name: 'Confirmar envío' }));

    expect(await screen.findByText(/Pagas Bs 40,50 en la sucursal/)).toBeInTheDocument();
    expect(llamadas.findLast((l) => l.clave === 'POST /api/cli/envios')?.cuerpo).toMatchObject({
      entrega_courier: 'SUCURSAL',
      sucursal_origen_id: 5,
      destinatario: { nombre: 'Luis Rojas', celular: '70011122', guardar: true },
      entrega: { direccion: { ciudad_id: 3, calle: 'Av. América', referencia: 'Portón negro', lat: -17.3935, lng: -66.157 }, guardar_direccion: true },
      pago: { medio: 'MENSAJERO', cupon: 'BIENVENIDA10' },
    });
  });
});
