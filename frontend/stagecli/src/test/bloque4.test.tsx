import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { vi } from 'vitest';
import { enviarFormulario } from '@/api/cliente';
import { json, montarLogueado } from './utiles';

// La subida (multipart) se simula: en jsdom, su `File` y el `FormData` de Node no se aceptan entre sí.
vi.mock('@/api/cliente', async (original) => ({ ...(await original<typeof import('@/api/cliente')>()), enviarFormulario: vi.fn() }));

const catalogos = {
  data: {
    ciudades: [{ id: 1, codigo: 'LPB', nombre: 'La Paz', departamento: 'La Paz' }],
    sucursales: [],
    tipos_embalaje: [],
    tipos_documento: [
      { codigo: 'CI', descripcion: 'Carnet de identidad' },
      { codigo: 'PAS', descripcion: 'Pasaporte' },
    ],
    tipos_envio: [],
    categorias: [],
    articulos_restringidos: [],
    servicios: [],
    seguros: [],
  },
};

const direccion = (extra: Record<string, unknown> = {}) => ({
  id: 11,
  alias: 'Casa',
  ciudad: { id: 1, nombre: 'La Paz' },
  calle: 'Av. 6 de Agosto',
  numero: '2100',
  piso_depto: null,
  zona_barrio: 'San Jorge',
  referencia: 'Edificio azul',
  lat: -16.5,
  lng: -68.12,
  zona: { id: 1, codigo: 'Z1', nombre: 'Centro', es_extendida: false },
  predeterminada: true,
  sirve_recojo: true,
  contacto_sitio: null,
  celular_sitio: null,
  horario_recepcion: null,
  tiene_foto: false,
  tiene_audio: false,
  ventanas_recojo: [{ id: 2, tipo: 'FIJO', dias_semana: [1, 3, 5], hora_desde: '16:00', hora_hasta: '17:00' }],
  ...extra,
});

const ana = {
  id: 7,
  nombre: 'Ana Mamani',
  empresa: null,
  celular: '70000001',
  email: null,
  documento: { tipo: 'CI', numero: '4455667' },
  nit: null,
  direcciones_count: 1,
  ultimo_envio: '2026-12-09',
};

const ficha = {
  data: {
    ...ana,
    direcciones: [
      direccion({ id: 21, alias: 'Trabajo', predeterminada: false, sirve_recojo: false, ventanas_recojo: undefined, horario_recepcion: [{ dias: [1, 2], desde: '09:00', hasta: '18:00' }] }),
    ],
  },
};

const base = {
  'GET /api/cli/catalogos': () => json(catalogos),
  'GET /api/cli/zonas/ubicar': () => json({ data: { cobertura: true, zona: { codigo: 'Z1', nombre: 'Centro', es_extendida: false } } }),
};

describe('CLI-14 Libreta · mis direcciones', () => {
  it('lista con zona y recojo fijo; crea, edita y elimina', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado('/libreta', {
      ...base,
      'GET /api/cli/direcciones': () => json({ data: [direccion(), direccion({ id: 12, alias: 'Almacén', predeterminada: false, zona: null, ventanas_recojo: [] })] }),
      'POST /api/cli/direcciones': () => json({ data: direccion({ id: 13, alias: 'Oficina' }) }, 201),
      'PATCH /api/cli/direcciones/11': () => json({ data: direccion() }),
      'DELETE /api/cli/direcciones/12': () => json({ message: 'Dirección eliminada.' }),
    });

    const casa = await screen.findByRole('article', { name: 'Casa' });
    expect(within(casa).getByText('Predeterminada')).toBeInTheDocument();
    expect(within(casa).getByText(/Zona Z1 – Centro/)).toBeInTheDocument();
    expect(within(casa).getByText(/Recojo fijo: lun, mié, vie 16:00–17:00/)).toBeInTheDocument();
    expect(within(screen.getByRole('article', { name: 'Almacén' })).getByText('Fuera de cobertura')).toBeInTheDocument();

    // Nueva.
    await user.click(screen.getByRole('button', { name: /Nueva dirección/ }));
    let dialogo = screen.getByRole('dialog');
    await user.type(within(dialogo).getByLabelText('Nombre de la dirección'), 'Oficina');
    await within(dialogo).findAllByRole('option', { name: 'La Paz' });
    await user.selectOptions(within(dialogo).getByLabelText('Ciudad'), 'La Paz');
    await user.type(within(dialogo).getByLabelText('Calle o avenida'), 'Av. Arce');
    await user.click(within(dialogo).getByRole('checkbox', { name: /Dirección predeterminada/ }));
    await user.click(within(dialogo).getByRole('button', { name: 'Guardar dirección' }));
    await waitFor(() =>
      expect(llamadas.find((l) => l.clave === 'POST /api/cli/direcciones')?.cuerpo).toMatchObject({ alias: 'Oficina', ciudad_id: 1, calle: 'Av. Arce', sirve_recojo: true, predeterminada: true }),
    );
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    // Editar: viene cargada.
    await user.click(within(casa).getByRole('button', { name: /Editar/ }));
    dialogo = screen.getByRole('dialog');
    const calle = within(dialogo).getByLabelText('Calle o avenida');
    expect(calle).toHaveValue('Av. 6 de Agosto');
    await user.clear(calle);
    await user.type(calle, 'Av. 16 de Julio');
    await user.click(within(dialogo).getByRole('button', { name: 'Guardar dirección' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/direcciones/11')?.cuerpo).toMatchObject({ calle: 'Av. 16 de Julio', lat: -16.5, referencia: 'Edificio azul' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    // Eliminar.
    await user.click(within(screen.getByRole('article', { name: 'Almacén' })).getByRole('button', { name: /Eliminar/ }));
    await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Eliminar' }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'DELETE /api/cli/direcciones/12')).toBe(true));
  });

  it('sube la foto de la fachada y la muestra', async () => {
    URL.createObjectURL = vi.fn(() => 'blob:foto');
    URL.revokeObjectURL = vi.fn();
    vi.mocked(enviarFormulario).mockResolvedValue({ data: direccion({ tiene_foto: true }) });
    const user = userEvent.setup();
    const llamadas = montarLogueado('/libreta', {
      ...base,
      'GET /api/cli/direcciones': () => json({ data: [direccion()] }),
      'GET /api/cli/direcciones/11/foto': () => new Response(new Blob(['img'], { type: 'image/png' })),
    });
    await user.click(await screen.findByRole('button', { name: /Foto y nota de voz/ }));
    const dialogo = screen.getByRole('dialog');
    const archivo = new File(['x'], 'fachada.png', { type: 'image/png' });
    fireEvent.change(within(dialogo).getByLabelText('Elegir foto'), { target: { files: [archivo] } });
    expect(await within(dialogo).findByRole('img', { name: 'Fachada' })).toHaveAttribute('src', 'blob:foto');
    expect(enviarFormulario).toHaveBeenCalledWith('/cli/direcciones/11/adjuntos', { foto: archivo });
    expect(llamadas.some((l) => l.clave === 'GET /api/cli/direcciones/11/foto')).toBe(true);
    expect(within(dialogo).getByRole('button', { name: /Cambiar foto/ })).toBeInTheDocument();
  });
});

describe('CLI-14 Libreta · mis destinatarios', () => {
  it('busca, crea uno nuevo y abre su ficha', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado('/libreta?ver=destinatarios', {
      ...base,
      'GET /api/cli/destinatarios': () => json({ data: [ana] }),
      'POST /api/cli/destinatarios': () => json({ data: { ...ana, id: 8, nombre: 'Luis Paz', direcciones: [] } }, 201),
      'GET /api/cli/destinatarios/8': () => json({ data: { ...ana, id: 8, nombre: 'Luis Paz', documento: null, direcciones_count: 0, ultimo_envio: null, direcciones: [] } }),
    });
    const tabla = await screen.findByRole('table');
    expect(within(tabla).getByText('Ana Mamani')).toBeInTheDocument();

    await user.type(screen.getByRole('textbox', { name: 'Buscar destinatario' }), 'ana');
    await user.click(screen.getByRole('button', { name: 'Buscar' }));
    await waitFor(() => expect(llamadas.at(-1)?.url.searchParams.get('q')).toBe('ana'));

    await user.click(screen.getByRole('button', { name: /Nuevo destinatario/ }));
    const dialogo = screen.getByRole('dialog');
    await user.type(within(dialogo).getByLabelText('Nombre'), 'Luis Paz');
    await user.type(within(dialogo).getByLabelText(/^Celular/), '71112233');
    await user.click(within(dialogo).getByRole('button', { name: 'Guardar' }));
    await waitFor(() =>
      expect(llamadas.find((l) => l.clave === 'POST /api/cli/destinatarios')?.cuerpo).toEqual({
        nombre: 'Luis Paz',
        celular: '71112233',
        empresa: null,
        email: null,
        tipo_documento_codigo: null,
        nro_documento: null,
        nit: null,
      }),
    );
    expect(await screen.findByRole('heading', { name: 'Luis Paz' })).toBeInTheDocument();
    expect(screen.getByText(/Sin direcciones/)).toBeInTheDocument();
  });

  it('ficha: agrega una dirección, edita datos y "Enviar aquí" abre el asistente con el destinatario y su dirección', async () => {
    const user = userEvent.setup();
    const llamadas = montarLogueado('/libreta/destinatarios/7', {
      ...base,
      'GET /api/cli/destinatarios/7': () => json(ficha),
      'POST /api/cli/destinatarios/7/direcciones': () => json({ data: direccion({ id: 22 }) }, 201),
      'PATCH /api/cli/destinatarios/7': () => json(ficha),
      'GET /api/cli/direcciones': () => json({ data: [direccion()] }),
      'GET /api/cli/recojo/opciones': () =>
        json({
          data: {
            fecha: '2026-12-11',
            primera_fecha: '2026-12-11',
            modo: 'FRANJAS',
            horarios: [{ codigo: 'MANANA', tipo: 'FRANJA', desde: '09:00', hasta: '13:00' }],
            recojo_programado: null,
            aviso_corte: null,
          },
        }),
    });

    expect(await screen.findByRole('heading', { name: 'Ana Mamani' })).toBeInTheDocument();
    expect(screen.getByText('CI 4455667')).toBeInTheDocument();
    expect(screen.getByText('Recibe: lun, mar 09:00–18:00')).toBeInTheDocument();

    // Agregar una dirección de entrega.
    await user.click(screen.getByRole('button', { name: /Agregar dirección/ }));
    let dialogo = screen.getByRole('dialog');
    expect(within(dialogo).queryByRole('checkbox', { name: /Sirve para recojo/ })).not.toBeInTheDocument();
    await within(dialogo).findAllByRole('option', { name: 'La Paz' });
    await user.selectOptions(within(dialogo).getByLabelText('Ciudad'), 'La Paz');
    await user.type(within(dialogo).getByLabelText('Calle o avenida'), 'Calle Sucre');
    await user.type(within(dialogo).getByLabelText('Referencia'), 'Portón negro');
    await user.click(within(dialogo).getByRole('button', { name: 'Guardar dirección' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'POST /api/cli/destinatarios/7/direcciones')?.cuerpo).toMatchObject({ calle: 'Calle Sucre', referencia: 'Portón negro' }));
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/destinatarios/7/direcciones')?.cuerpo).not.toHaveProperty('sirve_recojo');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    // Editar datos.
    await user.click(screen.getByRole('button', { name: /Editar datos/ }));
    dialogo = screen.getByRole('dialog');
    expect(within(dialogo).getByLabelText(/^Número \(opcional\)/)).toHaveValue('4455667');
    await user.type(within(dialogo).getByLabelText('Empresa (opcional)'), 'Kantuta');
    await user.click(within(dialogo).getByRole('button', { name: 'Guardar' }));
    await waitFor(() =>
      expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/destinatarios/7')?.cuerpo).toMatchObject({ empresa: 'Kantuta', tipo_documento_codigo: 'CI', nro_documento: '4455667' }),
    );
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    // Enviar a esa dirección: el asistente arranca con todo eso.
    await user.click(screen.getByRole('button', { name: 'Enviar a Trabajo' }));
    expect(await screen.findByText('Recójanlo en mi dirección')).toBeInTheDocument();
    await user.click(await screen.findByRole('radio', { name: /Casa/ }));
    await user.click(await screen.findByRole('radio', { name: /Mañana 09:00–13:00/ }));
    await user.click(screen.getByRole('button', { name: 'Siguiente' }));
    // Paso 2: Ana elegida de la libreta, con su dirección "Trabajo".
    expect(await screen.findByRole('radio', { name: /Trabajo/ })).toBeChecked();
    expect(screen.getByText('Ana Mamani')).toBeInTheDocument();
  });
});
