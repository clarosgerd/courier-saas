import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { vi } from 'vitest';
import { enviarFormulario } from '@/api/cliente';
import { json, montarLogueado, perfil } from './utiles';

// La subida (multipart) se simula: en jsdom, su `File` y el `FormData` de Node no se aceptan entre sí.
vi.mock('@/api/cliente', async (original) => ({ ...(await original<typeof import('@/api/cliente')>()), enviarFormulario: vi.fn() }));

const resumen = (extra: Record<string, number> = {}) => ({ filas: 3, validas: 1, advertencias: 1, errores: 1, a_crear: 2, total: 37, aseguradas: 0, qr_pendiente: 0, ...extra });
const columnas = [
  { clave: 'destinatario', titulo: 'Destinatario', obligatoria: true },
  { clave: 'celular', titulo: 'Celular', obligatoria: true },
  { clave: 'ciudad', titulo: 'Ciudad destino', obligatoria: true },
  { clave: 'peso_kg', titulo: 'Peso por pieza (kg)', obligatoria: true },
];
const fila = (id: number, datos: Record<string, string>, estado = 'VALIDA', mensajes: unknown[] = [], extra: Record<string, unknown> = {}) => ({
  id,
  fila: id + 1,
  datos: { destinatario: '', celular: '', ciudad: 'La Paz', peso_kg: '1', ...datos },
  estado,
  mensajes,
  total: estado === 'ERROR' ? null : 18.5,
  guia: null,
  error_creacion: null,
  ...extra,
});
const filas = [
  fila(1, { destinatario: 'Ana Mamani', celular: '70011122' }),
  fila(2, { destinatario: 'Luis Paz', celular: '12' }, 'ERROR', [{ campo: 'celular', tipo: 'ERROR', mensaje: 'Celular inválido.' }]),
  fila(3, { destinatario: 'Rosa Choque', celular: '70033344' }, 'ADVERTENCIA', [{ campo: 'lat', tipo: 'ADVERTENCIA', mensaje: 'Dirección sin punto en el mapa.' }]),
];
const carga = (extra: Record<string, unknown> = {}) => ({
  id: 9,
  archivo: 'pedidos.xlsx',
  estado: 'BORRADOR',
  origen: { direccion_recojo_id: 4, sucursal_origen_id: null },
  servicio_id: null,
  resumen: resumen(),
  progreso: { creadas: 0, fallidas: 0, total: 2 },
  tiene_etiquetas: false,
  creada_en: '2026-12-10T14:00:00+00:00',
  terminada_en: null,
  columnas,
  filas,
  ...extra,
});

const base = {
  'GET /api/cli/catalogos': () =>
    json({
      data: {
        ciudades: [{ id: 1, codigo: 'LPB', nombre: 'La Paz', departamento: 'La Paz' }],
        sucursales: [{ id: '5', nombre: 'La Paz Centro' }],
        tipos_embalaje: [],
        servicios: [{ id: 2, nombre: 'Estándar' }],
      },
    }),
  'GET /api/cli/direcciones': () => json({ data: [{ id: 4, alias: 'Casa', calle: 'Calle 1', numero: '', zona: '', ciudad: 'La Paz', sirve_recojo: true }] }),
  'GET /api/cli/recojo/opciones': () =>
    json({
      data: {
        fecha: '2026-12-11',
        primera_fecha: '2026-12-11',
        horarios: [
          { codigo: 'MANANA', tipo: 'FRANJA', desde: '08:00', hasta: '13:00' },
          { codigo: 'TARDE', tipo: 'FRANJA', desde: '14:00', hasta: '19:00' },
        ],
        recojo_programado: null,
        aviso_corte: null,
      },
    }),
};

describe('Subir la carga', () => {
  it('sube el archivo con el servicio por defecto y abre la revisión', async () => {
    const u = userEvent.setup();
    vi.mocked(enviarFormulario).mockResolvedValue({ data: carga() });
    montarLogueado('/carga-masiva', {
      ...base,
      'GET /api/cli/cargas-masivas': () => json({ data: [] }),
      'GET /api/cli/cargas-masivas/9': () => json({ data: carga() }),
    });

    expect(await screen.findByText('Todavía no subiste ninguna carga.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Subir y revisar/ })).toBeDisabled();
    await screen.findByRole('option', { name: 'Estándar' });
    await u.selectOptions(screen.getByLabelText('Servicio por defecto'), 'Estándar');
    fireEvent.change(screen.getByLabelText('Archivo de la carga'), { target: { files: [new File(['x'], 'pedidos.xlsx')] } });
    expect(screen.getByText('pedidos.xlsx')).toBeInTheDocument();
    await u.click(screen.getByRole('button', { name: /Subir y revisar/ }));

    expect(await screen.findByText('Crear las guías')).toBeInTheDocument();
    const [ruta, campos] = vi.mocked(enviarFormulario).mock.calls[0];
    expect(ruta).toBe('/cli/cargas-masivas');
    expect(campos).toMatchObject({ servicio_id: 2 });
    expect((campos.archivo as File).name).toBe('pedidos.xlsx');
  });

  it('muestra el error del archivo', async () => {
    const u = userEvent.setup();
    const { ErrorApi } = await import('@/api/cliente');
    vi.mocked(enviarFormulario).mockRejectedValue(new ErrorApi(422, 'Datos inválidos', { archivo: ['La primera fila tiene que ser la de títulos de la plantilla (falta "Destinatario").'] }));
    montarLogueado('/carga-masiva', { ...base, 'GET /api/cli/cargas-masivas': () => json({ data: [] }) });

    fireEvent.change(await screen.findByLabelText('Archivo de la carga'), { target: { files: [new File(['x'], 'otro.csv')] } });
    await u.click(screen.getByRole('button', { name: /Subir y revisar/ }));
    expect(await screen.findByText(/falta "Destinatario"/)).toBeInTheDocument();
  });

  it('lista mis cargas y abre una', async () => {
    const u = userEvent.setup();
    montarLogueado('/carga-masiva', {
      ...base,
      'GET /api/cli/cargas-masivas': () => json({ data: [carga({ estado: 'COMPLETADA', progreso: { creadas: 2, fallidas: 0, total: 2 } })] }),
      'GET /api/cli/cargas-masivas/9': () => json({ data: carga({ estado: 'COMPLETADA', progreso: { creadas: 2, fallidas: 0, total: 2 } }) }),
    });

    expect(await screen.findByText('2 creadas')).toBeInTheDocument();
    await u.click(screen.getByText('pedidos.xlsx'));
    expect(await screen.findByText('Imprime las etiquetas y pégalas en cada paquete')).toBeInTheDocument();
  });
});

describe('Revisar las filas', () => {
  it('corrige una celda en línea y quita una fila', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/carga-masiva/9', {
      ...base,
      'GET /api/cli/cargas-masivas/9': () => json({ data: carga() }),
      'PATCH /api/cli/cargas-masivas/9/filas/2': () =>
        json({ data: { fila: fila(2, { destinatario: 'Luis Paz', celular: '70022233' }), resumen: resumen({ validas: 2, errores: 0, a_crear: 3, total: 55.5 }) } }),
      'DELETE /api/cli/cargas-masivas/9/filas/3': () => json({ data: { resumen: resumen({ filas: 2, validas: 2, advertencias: 0, errores: 0, a_crear: 2 }) } }),
    });

    expect(await screen.findByText('Celular inválido.')).toBeInTheDocument();
    expect(screen.getByText(/2 guías válidas/)).toBeInTheDocument();
    expect(screen.getByText('La fila con error no se crea: corrígela o quítala.')).toBeInTheDocument();

    await u.click(screen.getByRole('button', { name: 'Corregir Celular de la fila 3' }));
    const celda = screen.getByLabelText('Celular de la fila 3');
    await u.clear(celda);
    await u.type(celda, '70022233{Enter}');

    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/cargas-masivas/9/filas/2')?.cuerpo).toEqual({ datos: { celular: '70022233' } }));
    expect(await screen.findByText(/3 guías válidas/)).toBeInTheDocument();
    expect(screen.queryByText('Celular inválido.')).not.toBeInTheDocument();
    expect(llamadas.filter((l) => l.clave.startsWith('PATCH'))).toHaveLength(1);

    await u.click(screen.getByRole('button', { name: 'Quitar la fila 4' }));
    await waitFor(() => expect(screen.queryByText('Rosa Choque')).not.toBeInTheDocument());
    expect(screen.getByText(/2 guías válidas/)).toBeInTheDocument();
  });

  it('Esc cancela la edición sin guardar', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/carga-masiva/9', { ...base, 'GET /api/cli/cargas-masivas/9': () => json({ data: carga() }) });

    await u.click(await screen.findByRole('button', { name: 'Corregir Destinatario de la fila 2' }));
    await u.type(screen.getByLabelText('Destinatario de la fila 2'), ' Rojas{Escape}');
    expect(screen.getByText('Ana Mamani')).toBeInTheDocument();
    expect(llamadas.some((l) => l.clave.startsWith('PATCH'))).toBe(false);
  });

  it('filtra solo las filas con error', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/carga-masiva/9', {
      ...base,
      'GET /api/cli/cargas-masivas/9': (req) => json({ data: carga(new URL(req.url).searchParams.get('solo_errores') ? { filas: [filas[1]] } : {}) }),
    });

    expect(await screen.findByText('Ana Mamani')).toBeInTheDocument();
    await u.click(screen.getByRole('checkbox', { name: /Solo errores/ }));
    await waitFor(() => expect(screen.queryByText('Ana Mamani')).not.toBeInTheDocument());
    expect(screen.getByText('Luis Paz')).toBeInTheDocument();
    expect(llamadas.some((l) => l.url.searchParams.get('solo_errores') === '1')).toBe(true);
  });

  it('cambiar el servicio vuelve a revisar la carga', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/carga-masiva/9', {
      ...base,
      'GET /api/cli/cargas-masivas/9': () => json({ data: carga() }),
      'PATCH /api/cli/cargas-masivas/9': () => json({ data: carga({ servicio_id: 2 }) }),
    });

    await screen.findByRole('option', { name: 'Estándar' });
    await u.selectOptions(screen.getByLabelText('Servicio por defecto'), 'Estándar');
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/cargas-masivas/9')?.cuerpo).toEqual({ servicio_id: 2 }));
    expect(await screen.findByText('Volvimos a revisar todas las filas')).toBeInTheDocument();
  });

  it('descarta la carga', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/carga-masiva/9', {
      ...base,
      'GET /api/cli/cargas-masivas/9': () => json({ data: carga() }),
      'DELETE /api/cli/cargas-masivas/9': () => json({ message: 'Carga descartada.' }),
      'GET /api/cli/cargas-masivas': () => json({ data: [] }),
    });

    await u.click(await screen.findByRole('button', { name: /Descartar la carga/ }));
    expect(await screen.findByText('Nueva carga')).toBeInTheDocument();
    expect(llamadas.some((l) => l.clave === 'DELETE /api/cli/cargas-masivas/9')).toBe(true);
  });
});

describe('Crear las guías', () => {
  it('confirma con recojo, muestra el avance y termina con las etiquetas', async () => {
    const u = userEvent.setup();
    let estado = 'BORRADOR';
    let consultas = 0;
    const llamadas = montarLogueado('/carga-masiva/9', {
      ...base,
      'GET /api/cli/cargas-masivas/9': () => {
        if (estado === 'PROCESANDO' && ++consultas > 1) estado = 'COMPLETADA';
        if (estado === 'BORRADOR') return json({ data: carga() });
        if (estado === 'PROCESANDO') return json({ data: carga({ estado, progreso: { creadas: 1, fallidas: 0, total: 2 } }) });
        return json({
          data: carga({
            estado,
            tiene_etiquetas: true,
            progreso: { creadas: 1, fallidas: 1, total: 2 },
            filas: [
              fila(1, { destinatario: 'Ana Mamani' }, 'VALIDA', [], { guia: { id: 'g-1', numero: '90117' } }),
              fila(3, { destinatario: 'Rosa Choque' }, 'ADVERTENCIA', [], { error_creacion: 'Fuera de cobertura.' }),
            ],
          }),
        });
      },
      'POST /api/cli/cargas-masivas/9/confirmar': () => {
        estado = 'PROCESANDO';
        return json({ data: carga({ estado: 'PROCESANDO' }) }, 202);
      },
    });

    const crear = await screen.findByRole('button', { name: /Crear 2 guías/ });
    expect(crear).toBeDisabled();
    await u.click(await screen.findByRole('radio', { name: /Tarde 14:00–19:00/ }));
    await u.click(screen.getByRole('radio', { name: /Al mensajero/ }));
    await u.type(screen.getByLabelText('Indicaciones para el mensajero (opcional)'), 'Tocar timbre');
    await u.click(screen.getByRole('checkbox', { name: /No tengo impresora/ }));
    expect(screen.queryByRole('radio', { name: /A la cuenta de la empresa/ })).not.toBeInTheDocument();
    await u.click(crear);

    expect(await screen.findByText('Creando las guías…')).toBeInTheDocument();
    expect(screen.getByRole('progressbar', { name: 'Avance' })).toHaveAttribute('aria-valuenow', '50');
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/cargas-masivas/9/confirmar')!.cuerpo).toEqual({
      pago: 'MENSAJERO',
      recojo: { fecha: '2026-12-11', desde: '14:00', hasta: '19:00', nota: 'Tocar timbre' },
      imprime_mensajero: true,
    });

    expect(await screen.findByRole('button', { name: /Descargar etiquetas/ }, { timeout: 4000 })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: '90117' })).toHaveAttribute('href', '/envios/g-1');
    expect(screen.getByText('Fuera de cobertura.')).toBeInTheDocument();
    expect(screen.getByText(/Una fila no se pudo crear/)).toBeInTheDocument();
  });

  it('desde una sucursal no pide horario; a crédito si el usuario puede', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado(
      '/carga-masiva/9',
      {
        ...base,
        'GET /api/cli/cargas-masivas/9': () => json({ data: carga({ origen: { direccion_recojo_id: null, sucursal_origen_id: 5 }, resumen: resumen({ aseguradas: 1 }) }) }),
        'POST /api/cli/cargas-masivas/9/confirmar': () =>
          json({ message: 'Datos inválidos', errors: { declaracion_seguro: ['Hay envíos asegurados: confirma "Declaro que el contenido es veraz".'] } }, 422),
      },
      perfil({}, { puede_credito: true }),
    );

    await u.click(await screen.findByRole('radio', { name: /A la cuenta de la empresa/ }));
    expect(screen.queryByLabelText('Día del recojo')).not.toBeInTheDocument();
    expect(screen.getByRole('radio', { name: /En la sucursal/ })).toBeInTheDocument();
    await u.click(screen.getByRole('button', { name: /Crear 2 guías/ }));
    expect(await screen.findByText(/Hay envíos asegurados: confirma/)).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/cargas-masivas/9/confirmar')!.cuerpo).toEqual({ pago: 'CREDITO', declaracion_seguro: false });
  });

  it('paga toda la carga con un QR', async () => {
    const u = userEvent.setup();
    const cobro = { codigo: 'QR-1', estado: 'ESPERANDO', monto: 37, qr: 'texto-qr', vence_en: '2026-12-10T15:00:00+00:00', segundos_restantes: 600, pagado_en: null };
    const llamadas = montarLogueado('/carga-masiva/9', {
      ...base,
      'GET /api/cli/cargas-masivas/9': () =>
        json({ data: carga({ estado: 'COMPLETADA', tiene_etiquetas: true, resumen: resumen({ qr_pendiente: 37 }), progreso: { creadas: 2, fallidas: 0, total: 2 } }) }),
      'POST /api/cli/cargas-masivas/9/qr': () => json({ data: { ...cobro, guias: 2 } }, 201),
      'GET /api/cli/cargas-masivas/9/qr': () => json({ data: { ...cobro, pendiente: 37 } }),
    });

    await u.click(await screen.findByRole('button', { name: /Pagar Bs 37,00 con QR/ }));
    const dialogo = await screen.findByRole('dialog');
    expect(within(dialogo).getByText('Pagar la carga con QR')).toBeInTheDocument();
    expect(llamadas.some((l) => l.clave === 'POST /api/cli/cargas-masivas/9/qr')).toBe(true);
  });
});
