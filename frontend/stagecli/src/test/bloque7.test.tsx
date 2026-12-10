import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { json, montarLogueado, perfil } from './utiles';

const datosPerfil = (usuario: Record<string, unknown> = {}, cuenta: Record<string, unknown> = {}) => ({
  usuario: { id: 7, nombre: 'Carla Rojas', usuario: 'carla', email: 'carla@demo.test', celular: '+59171234521', cargo: null, area: null, es_admin: true, puede_credito: false, ...usuario },
  cuenta: {
    codigo: 'CLI-0003',
    tipo_persona: 'NATURAL',
    nombre: 'Carla Rojas',
    email: 'carla@demo.test',
    celular: '+59171234521',
    documento: null,
    modalidad_pago: 'PREPAGO',
    estado: 'ACTIVO',
    ...cuenta,
  },
  factura: { nit_ci: '6543210', razon_social: 'Carla Rojas' },
});

const corporativo = perfil({ tipo_persona: 'CORPORATIVO', razon_social: 'Tienda Andina SRL' });

describe('Mi cuenta', () => {
  it('guarda mis datos y los de la factura', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/perfil', {
      'GET /api/cli/perfil': () => json({ data: datosPerfil() }),
      'PATCH /api/cli/perfil': () => json({ data: datosPerfil({ cargo: 'Gerente' }) }),
    });

    const cargo = await screen.findByLabelText('Cargo');
    expect(screen.getByLabelText('Nombre')).toHaveValue('Carla Rojas');
    await u.type(cargo, 'Gerente');
    await u.clear(screen.getByLabelText('Razón social'));
    await u.type(screen.getByLabelText('Razón social'), 'Rojas Import');
    await u.click(screen.getByRole('button', { name: /Guardar cambios/ }));

    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/perfil')).toBeDefined());
    expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/perfil')!.cuerpo).toEqual({
      nombre: 'Carla Rojas',
      email: 'carla@demo.test',
      cargo: 'Gerente',
      cuenta: { email: 'carla@demo.test', razon_social: 'Rojas Import', nit: '6543210' },
    });
    expect(await screen.findByText('Guardamos tus datos')).toBeInTheDocument();
  });

  it('quien no administra no toca los datos de la cuenta', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado(
      '/perfil',
      {
        'GET /api/cli/perfil': () => json({ data: datosPerfil({ es_admin: false }) }),
        'PATCH /api/cli/perfil': () => json({ data: datosPerfil({ es_admin: false }) }),
      },
      perfil({}, { es_admin: false }),
    );

    await screen.findByText('Datos para tu factura');
    expect(screen.queryByLabelText('Razón social')).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Integraciones/ })).not.toBeInTheDocument();
    await u.click(screen.getByRole('button', { name: /Guardar cambios/ }));
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/perfil')?.cuerpo).toEqual({ nombre: 'Carla Rojas', email: 'carla@demo.test', cargo: null }));
  });

  it('cambia el celular con el código que llega al nuevo', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/perfil', {
      'GET /api/cli/perfil': () => json({ data: datosPerfil() }),
      'POST /api/cli/perfil/celular': () => json({ solicitud: 'sol-1', enviado_a: '+591 7•••• 99', reenviar_en: 60, vence_en: 600 }),
      'POST /api/cli/perfil/celular/verificar': () => json({ data: datosPerfil({ celular: '+59177700099' }) }),
    });

    await u.click(await screen.findByRole('button', { name: 'Cambiar' }));
    const dialogo = screen.getByRole('dialog');
    await u.type(within(dialogo).getByLabelText('Celular nuevo'), '77700099');
    await u.click(within(dialogo).getByRole('button', { name: /Enviar código/ }));
    await u.type(await within(dialogo).findByLabelText('Código'), '123456');
    await u.click(within(dialogo).getByRole('button', { name: /Confirmar/ }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/perfil/celular')!.cuerpo).toEqual({ celular: '77700099' });
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/perfil/celular/verificar')!.cuerpo).toEqual({ solicitud: 'sol-1', codigo: '123456' });
    expect(screen.getByText('+59177700099')).toBeInTheDocument();
  });
});

describe('Usuarios del NIT', () => {
  const usuarios = [
    {
      id: 7,
      nombre: 'Carla Rojas',
      carnet: null,
      usuario: 'carla',
      email: 'carla@demo.test',
      celular: '+59171234521',
      cargo: 'Gerente',
      area: null,
      rol: 'ADMINISTRADOR',
      puede_credito: true,
      activo: true,
      ultimo_ingreso: null,
    },
    {
      id: 9,
      nombre: 'Luis Paz',
      carnet: null,
      usuario: 'luis',
      email: null,
      celular: '+59170000009',
      cargo: null,
      area: 'Ventas',
      rol: 'USUARIO',
      puede_credito: false,
      activo: true,
      ultimo_ingreso: null,
    },
  ];

  it('solo aparece en cuentas corporativas', async () => {
    montarLogueado('/perfil/usuarios', { 'GET /api/cli/perfil': () => json({ data: datosPerfil() }) });
    expect(await screen.findByText('Mis datos')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Usuarios/ })).not.toBeInTheDocument();
  });

  it('invita un usuario', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado(
      '/perfil/usuarios',
      {
        'GET /api/cli/usuarios': () => json({ data: usuarios }),
        'POST /api/cli/usuarios': () => json({ data: { ...usuarios[1], id: 10, nombre: 'Ana Quispe' } }, 201),
      },
      corporativo,
    );

    await u.click(await screen.findByRole('button', { name: /Invitar usuario/ }));
    const dialogo = screen.getByRole('dialog');
    await u.type(within(dialogo).getByLabelText('Nombre'), 'Ana Quispe');
    await u.type(within(dialogo).getByLabelText(/^Celular/), '70011122');
    await u.type(within(dialogo).getByLabelText(/^Usuario/), 'ana');
    await u.click(within(dialogo).getByRole('checkbox', { name: /Puede enviar a crédito/ }));
    await u.click(within(dialogo).getByRole('button', { name: 'Invitar' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/usuarios')!.cuerpo).toEqual({
      nombre: 'Ana Quispe',
      carnet: null,
      usuario: 'ana',
      email: null,
      celular: '70011122',
      cargo: null,
      area: null,
      es_admin: false,
      puede_credito: false,
    });
    expect(screen.getByText('Invitamos a Ana Quispe: le llega un WhatsApp para ingresar')).toBeInTheDocument();
  });

  it('edita otro usuario; a mí mismo no me deja quitarme el rol ni desactivarme', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado(
      '/perfil/usuarios',
      {
        'GET /api/cli/usuarios': () => json({ data: usuarios }),
        'PATCH /api/cli/usuarios/9': () => json({ data: { ...usuarios[1], activo: false } }),
      },
      corporativo,
    );

    const tabla = await screen.findByRole('table');
    await u.click(within(tabla).getByText('Carla Rojas'));
    let dialogo = screen.getByRole('dialog');
    expect(within(dialogo).queryByRole('checkbox', { name: /Administrador/ })).not.toBeInTheDocument();
    expect(within(dialogo).queryByRole('checkbox', { name: /Activo/ })).not.toBeInTheDocument();
    await u.click(within(dialogo).getByRole('button', { name: 'Cancelar' }));

    await u.click(within(tabla).getByText('Luis Paz'));
    dialogo = screen.getByRole('dialog');
    await u.click(within(dialogo).getByRole('checkbox', { name: /Activo/ }));
    await u.click(within(dialogo).getByRole('button', { name: 'Guardar' }));

    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/usuarios/9')).toBeDefined());
    expect(llamadas.find((l) => l.clave === 'PATCH /api/cli/usuarios/9')!.cuerpo).toMatchObject({ nombre: 'Luis Paz', area: 'Ventas', es_admin: false, activo: false });
  });
});

describe('Notificaciones', () => {
  const matriz = (entregadoEmail = false) => ({
    data: {
      canales: [
        { codigo: 'WHATSAPP', nombre: 'WhatsApp' },
        { codigo: 'EMAIL', nombre: 'Correo' },
      ],
      eventos: [
        { codigo: 'RECOGIDO', nombre: 'Recogido', canales: { WHATSAPP: true, EMAIL: false } },
        { codigo: 'ENTREGADO', nombre: 'Entregado', canales: { WHATSAPP: true, EMAIL: entregadoEmail } },
      ],
    },
  });

  it('el administrador guarda la matriz evento × canal', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/perfil/notificaciones', {
      'GET /api/cli/notificaciones': () => json(matriz()),
      'PUT /api/cli/notificaciones': () => json(matriz(true)),
    });

    await u.click(await screen.findByRole('checkbox', { name: 'Entregado por Correo' }));
    await u.click(screen.getByRole('checkbox', { name: 'Recogido por WhatsApp' }));
    await u.click(screen.getByRole('button', { name: /Guardar/ }));

    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PUT /api/cli/notificaciones')).toBeDefined());
    expect(llamadas.find((l) => l.clave === 'PUT /api/cli/notificaciones')!.cuerpo).toEqual({ eventos: { RECOGIDO: [], ENTREGADO: ['WHATSAPP', 'EMAIL'] } });
    expect(await screen.findByText('Guardamos tus preferencias')).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: 'Entregado por Correo' })).toBeChecked();
  });

  it('quien no administra solo las ve', async () => {
    montarLogueado('/perfil/notificaciones', { 'GET /api/cli/notificaciones': () => json(matriz()) }, perfil({}, { es_admin: false }));
    expect(await screen.findByRole('checkbox', { name: 'Recogido por WhatsApp' })).toBeDisabled();
    expect(screen.getByText('Las define el administrador de tu cuenta.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Guardar/ })).not.toBeInTheDocument();
  });
});

describe('Sesiones', () => {
  it('cierra una sesión y todas las demás', async () => {
    const u = userEvent.setup();
    const sesiones = [
      { id: 1, equipo: 'Chrome en Windows', creada_en: '2026-12-10T13:00:00+00:00', ultimo_uso: '2026-12-10T14:30:00+00:00', actual: true },
      { id: 2, equipo: 'Android', creada_en: '2026-12-08T12:00:00+00:00', ultimo_uso: null, actual: false },
    ];
    const llamadas = montarLogueado('/perfil/sesiones', {
      'GET /api/cli/sesiones': () => json({ data: sesiones }),
      'DELETE /api/cli/sesiones/2': () => json({ message: 'Sesión cerrada.' }),
      'POST /api/cli/sesiones/cerrar-otras': () => json({ message: 'Cerramos 1 sesión.' }),
    });

    expect(await screen.findByText('Este equipo')).toBeInTheDocument();
    expect(screen.getByText(/Ingresó el 10 dic, 09:00/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Cerrar la sesión de Chrome en Windows' })).not.toBeInTheDocument();

    await u.click(screen.getByRole('button', { name: 'Cerrar la sesión de Android' }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'DELETE /api/cli/sesiones/2')).toBe(true));
    await u.click(screen.getByRole('button', { name: /Cerrar todas las demás/ }));
    expect(await screen.findByText('Cerramos 1 sesión.')).toBeInTheDocument();
  });
});

describe('Integraciones', () => {
  const datos = (extra: Record<string, unknown> = {}) => ({
    data: {
      api_keys: [{ id: 4, nombre: 'Shopify', prefijo: '4|abcd…', creada_en: '2026-12-01T12:00:00+00:00', ultimo_uso: null }],
      webhook_url: null,
      api_base: 'http://demo.test/api/merchant',
      ...extra,
    },
  });

  it('crea una API key y muestra el token una sola vez', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/perfil/integraciones', {
      'GET /api/cli/integraciones': () => json(datos()),
      'POST /api/cli/integraciones/api-keys': () => json({ data: { id: 5, nombre: 'ERP', prefijo: '5|wxyz…', creada_en: null, ultimo_uso: null, token: '5|wxyz-token-secreto' } }, 201),
    });

    await u.click(await screen.findByRole('button', { name: /Nueva API key/ }));
    await u.type(screen.getByLabelText('Nombre'), 'ERP');
    await u.click(screen.getByRole('button', { name: 'Crear' }));

    expect(await screen.findByText('5|wxyz-token-secreto')).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/integraciones/api-keys')!.cuerpo).toEqual({ nombre: 'ERP' });
    await u.click(screen.getByRole('button', { name: 'Ya la guardé' }));
    expect(screen.queryByText('5|wxyz-token-secreto')).not.toBeInTheDocument();
  });

  it('revoca una key con confirmación', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/perfil/integraciones', {
      'GET /api/cli/integraciones': () => json(datos()),
      'DELETE /api/cli/integraciones/api-keys/4': () => json({ message: 'Revocada.' }),
    });

    await u.click(await screen.findByRole('button', { name: 'Revocar Shopify' }));
    await u.click(within(screen.getByRole('dialog')).getByRole('button', { name: /Revocar/ }));
    await waitFor(() => expect(llamadas.some((l) => l.clave === 'DELETE /api/cli/integraciones/api-keys/4')).toBe(true));
    expect(await screen.findByText('API key revocada')).toBeInTheDocument();
  });

  it('guarda el webhook y lo prueba', async () => {
    const u = userEvent.setup();
    let url: string | null = null;
    const llamadas = montarLogueado('/perfil/integraciones', {
      'GET /api/cli/integraciones': () => json(datos({ webhook_url: url })),
      'PUT /api/cli/integraciones/webhook': () => {
        url = 'https://tienda.test/hook';
        return json(datos({ webhook_url: url }));
      },
      'POST /api/cli/integraciones/webhook/probar': () => json({ data: { ok: false, detalle: 'HTTP 500' } }),
    });

    expect(await screen.findByRole('button', { name: /^save Guardar$|Guardar/ })).toBeDisabled();
    expect(screen.queryByRole('button', { name: /Probar/ })).not.toBeInTheDocument();
    await u.type(screen.getByLabelText('URL del webhook'), 'https://tienda.test/hook');
    await u.click(screen.getByRole('button', { name: /Guardar/ }));

    await waitFor(() => expect(llamadas.find((l) => l.clave === 'PUT /api/cli/integraciones/webhook')?.cuerpo).toEqual({ url: 'https://tienda.test/hook' }));
    await u.click(await screen.findByRole('button', { name: /Probar/ }));
    expect(await screen.findByText(/Tu webhook no respondió bien/)).toHaveTextContent('HTTP 500');
    expect(screen.getByLabelText('URL del webhook')).toHaveValue('https://tienda.test/hook');
    // Probar no vuelve a guardar el webhook.
    expect(llamadas.filter((l) => l.clave === 'PUT /api/cli/integraciones/webhook')).toHaveLength(1);
  });
});

describe('Alta de servicio', () => {
  const servicios = [
    { id: 1, codigo: 'EXP', nombre: 'Express', ambito: 'NACIONAL', horas_compromiso: 24, requiere_habilitacion: false, habilitacion: null, estado: 'DISPONIBLE', motivo_rechazo: null },
    { id: 2, codigo: 'CRG', nombre: 'Carga pesada', ambito: 'NACIONAL', horas_compromiso: null, requiere_habilitacion: true, habilitacion: 'MANUAL', estado: 'SOLICITABLE', motivo_rechazo: null },
    {
      id: 3,
      codigo: 'MIS',
      nombre: 'Mismo día',
      ambito: 'URBANO',
      horas_compromiso: 6,
      requiere_habilitacion: true,
      habilitacion: 'AUTOMATICA',
      estado: 'RECHAZADO',
      motivo_rechazo: 'Sin cobertura en tu zona.',
    },
  ];
  const rutas = (estado: string, servicio: { id: number; nombre: string }) => ({
    'GET /api/cli/servicios': () => json({ data: servicios }),
    'GET /api/cli/servicios/solicitudes': () => json({ data: [] }),
    'GET /api/cli/catalogos': () => json({ data: { ciudades: [{ id: 1, codigo: 'LPB', nombre: 'La Paz', departamento: 'La Paz' }], sucursales: [], tipos_embalaje: [], servicios: [] } }),
    'POST /api/cli/servicios/solicitudes': () =>
      json(
        { data: { id: 8, codigo: 'SOL-SRV-00008', servicio: { ...servicio, codigo: 'X' }, estado, ciudad_origen: 'La Paz', destinos: null, descripcion: null, creado_en: null, motivo_rechazo: null } },
        201,
      ),
  });

  it('pide un servicio con revisión manual', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/servicios', rutas('PENDIENTE', { id: 2, nombre: 'Carga pesada' }));

    expect(await screen.findByText('Disponible')).toBeInTheDocument();
    expect(screen.getByText('Sin cobertura en tu zona.')).toBeInTheDocument();
    expect(screen.queryByRole('radio', { name: 'Express' })).not.toBeInTheDocument();
    await u.click(screen.getByRole('radio', { name: 'Carga pesada' }));
    await u.selectOptions(await screen.findByLabelText('Ciudad de origen principal'), 'La Paz');
    await u.type(screen.getByLabelText('Destinos frecuentes'), 'Santa Cruz');
    await u.click(screen.getByRole('button', { name: /Enviar solicitud/ }));

    expect(await screen.findByText('SOL-SRV-00008')).toBeInTheDocument();
    expect(screen.getByText('Solicitud enviada', { selector: 'b' })).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/servicios/solicitudes')!.cuerpo).toEqual({ servicio_id: 2, ciudad_origen_id: 1, destinos: 'Santa Cruz', descripcion: '' });
  });

  it('con habilitación automática queda habilitado al instante', async () => {
    const u = userEvent.setup();
    montarLogueado('/servicios', rutas('ACTIVO', { id: 3, nombre: 'Mismo día' }));

    await u.click(await screen.findByRole('radio', { name: 'Mismo día' }));
    expect(screen.getByText('Se habilita al confirmar')).toBeInTheDocument();
    await u.click(screen.getByRole('button', { name: /Enviar solicitud/ }));
    expect(await screen.findByText('Mismo día ya está habilitado')).toBeInTheDocument();
  });

  it('quien no administra no puede pedir', async () => {
    montarLogueado('/servicios', rutas('PENDIENTE', { id: 2, nombre: 'Carga pesada' }), perfil({}, { es_admin: false }));
    expect(await screen.findByText('Para pedir un servicio, habla con el administrador de tu cuenta.')).toBeInTheDocument();
    expect(screen.queryByRole('radio')).not.toBeInTheDocument();
  });
});
