import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { inicioVacio, json, montar, montarLogueado, perfil } from './utiles';

const enviado = { message: 'ok', solicitud: '1b7c2f9e-0000-4000-8000-000000000001', enviado_a: '+591 7•••• 4521', reenviar_en: 45, vence_en: 300 };
const sesion = (me = perfil()) => ({ token: 'nuevo', expira_en: '2026-12-10T08:00:00-04:00', ...me });

describe('CLI-01 · ingreso con código', () => {
  it('una persona pide el código con su carnet y celular, lo ingresa y entra al inicio', async () => {
    const u = userEvent.setup();
    const llamadas = montar('/ingreso', {
      'POST /api/cli/acceso/codigo': () => json(enviado),
      'POST /api/cli/acceso': () => json(sesion()),
      'GET /api/cli/inicio': () => json(inicioVacio),
    });

    await u.type(await screen.findByLabelText('Carnet de identidad'), '6543210');
    await u.type(screen.getByLabelText('Celular'), '+59171234521');
    await u.click(screen.getByRole('button', { name: /Enviar código/ }));

    expect(await screen.findByText('+591 7•••• 4521')).toBeInTheDocument();
    expect(screen.getByText('Reenviar en 0:45')).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/acceso/codigo')?.cuerpo).toEqual({ tipo: 'PERSONA', carnet: '6543210', celular: '+59171234521' });

    await u.type(screen.getByLabelText('Código'), '123456');
    await u.click(screen.getByLabelText('Recordarme en este equipo'));
    await u.click(screen.getByRole('button', { name: 'Ingresar' }));

    expect(await screen.findByRole('heading', { name: 'Hola, Carla' })).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/acceso')?.cuerpo).toMatchObject({ solicitud: enviado.solicitud, codigo: '123456', recordar: true });
    expect(localStorage.getItem('stagecli.token')).toBe('nuevo');
  });

  it('una empresa ingresa con NIT y usuario; un código incorrecto se avisa y se puede volver a probar', async () => {
    const u = userEvent.setup();
    const llamadas = montar('/', {
      'POST /api/cli/acceso/codigo': () => json(enviado),
      'POST /api/cli/acceso': () => json({ message: 'Código incorrecto.', errors: { codigo: ['Código incorrecto. Te quedan 4 intentos.'] } }, 422),
    });

    await u.click(await screen.findByRole('radio', { name: /Empresa/ }));
    await u.type(screen.getByLabelText('NIT de la empresa'), '1020304050');
    await u.type(screen.getByLabelText('Usuario o correo'), 'compras@kantuta.bo');
    await u.type(screen.getByLabelText('Celular'), '71234521');
    await u.click(screen.getByRole('button', { name: /Enviar código/ }));
    await u.type(await screen.findByLabelText('Código'), '000000');
    await u.click(screen.getByRole('button', { name: 'Ingresar' }));

    expect(await screen.findByText('Código incorrecto. Te quedan 4 intentos.')).toBeInTheDocument();
    expect(screen.getByLabelText('Código')).toHaveValue('');
    expect(llamadas.find((l) => l.clave === 'POST /api/cli/acceso/codigo')?.cuerpo).toEqual({ tipo: 'CORPORATIVO', nit: '1020304050', usuario: 'compras@kantuta.bo', celular: '71234521' });
    expect(localStorage.getItem('stagecli.token')).toBeNull();
  });

  it('los errores de los datos quedan junto a cada campo', async () => {
    const u = userEvent.setup();
    montar('/ingreso', { 'POST /api/cli/acceso/codigo': () => json({ message: 'x', errors: { celular: ['El celular no es válido.'] } }, 422) });
    await u.type(await screen.findByLabelText('Carnet de identidad'), '1');
    await u.type(screen.getByLabelText('Celular'), '1');
    await u.click(screen.getByRole('button', { name: /Enviar código/ }));
    expect(await screen.findByText('El celular no es válido.')).toBeInTheDocument();
  });

  it('un usuario sin cuenta de cliente vuelve al ingreso con el motivo', async () => {
    montarLogueado('/', { 'GET /api/cli/me': () => json({ message: 'Tu usuario no tiene una cuenta de cliente activa.', codigo: 'SIN_CUENTA_CLIENTE' }, 403) });
    expect(await screen.findByText('Tu usuario no tiene una cuenta de cliente activa.')).toBeInTheDocument();
    await waitFor(() => expect(localStorage.getItem('stagecli.token')).toBeNull());
  });
});

describe('CLI-02 · registro', () => {
  it('una empresa se registra, verifica el celular y, pendiente de aprobación, ve "Recibimos tu solicitud"', async () => {
    const u = userEvent.setup();
    const pendiente = perfil({ estado: 'PENDIENTE', tipo_persona: 'CORPORATIVO', razon_social: 'Kantuta SRL' });
    const llamadas = montar('/registro', {
      'POST /api/cli/registro': () => json(enviado),
      'POST /api/cli/registro/verificar': () => json(sesion(pendiente), 201),
    });

    await u.click(await screen.findByRole('radio', { name: /Empresa/ }));
    await u.type(screen.getByLabelText('Razón social'), 'Kantuta SRL');
    await u.type(screen.getByLabelText('NIT'), '1020304050');
    await u.type(screen.getByLabelText('Quién administra la cuenta'), 'Carla Rojas');
    await u.type(screen.getByLabelText('Celular (WhatsApp)'), '71234521');
    await u.type(screen.getByLabelText('Correo corporativo'), 'carla@kantuta.bo');
    await u.click(screen.getByRole('checkbox'));
    await u.click(screen.getByRole('button', { name: 'Crear cuenta' }));

    expect(llamadas.find((l) => l.clave === 'POST /api/cli/registro')?.cuerpo).toMatchObject({
      tipo: 'CORPORATIVO',
      razon_social: 'Kantuta SRL',
      nit: '1020304050',
      nombre_administrador: 'Carla Rojas',
      celular: '71234521',
      email: 'carla@kantuta.bo',
      acepta_terminos: true,
    });

    await u.type(await screen.findByLabelText('Código'), '654321');
    await u.click(screen.getByRole('button', { name: 'Crear cuenta' }));

    expect(await screen.findByRole('heading', { name: 'Recibimos tu solicitud' })).toBeInTheDocument();
    // Con la cuenta pendiente el menú no ofrece lo que todavía no puede usar.
    expect(screen.queryByRole('link', { name: 'Mis envíos' })).not.toBeInTheDocument();
  });

  it('si el carnet ya tiene cuenta, ofrece ingresar', async () => {
    const u = userEvent.setup();
    montar('/registro', { 'POST /api/cli/registro': () => json({ message: 'Ya tienes una cuenta. Ingresa', codigo: 'CUENTA_EXISTENTE' }, 409) });
    await u.type(await screen.findByLabelText('Nombre completo'), 'Carla Rojas');
    await u.type(screen.getByLabelText('Carnet de identidad'), '6543210');
    await u.type(screen.getByLabelText('Celular (WhatsApp)'), '71234521');
    await u.click(screen.getByRole('checkbox'));
    await u.click(screen.getByRole('button', { name: 'Crear cuenta' }));

    const aviso = await screen.findByRole('alert');
    expect(aviso).toHaveTextContent('Ya tienes una cuenta.');
    await u.click(within(aviso).getByRole('link', { name: 'Ingresa' }));
    expect(await screen.findByRole('heading', { name: 'Ingresa a tu cuenta' })).toBeInTheDocument();
  });
});

describe('cuenta no activa', () => {
  it('rechazada: muestra el motivo', async () => {
    montarLogueado('/', {}, perfil({ estado: 'RECHAZADO', motivo_rechazo: 'El NIT no corresponde.' }));
    expect(await screen.findByRole('heading', { name: 'Tu solicitud fue rechazada' })).toBeInTheDocument();
    expect(screen.getByText('El NIT no corresponde.')).toBeInTheDocument();
  });
});

describe('CLI-03 · inicio', () => {
  it('muestra los indicadores, el aviso de saldo vencido, lo que llega hoy y los envíos activos', async () => {
    const envio = {
      id: '41',
      numero: 'EMP-00000041',
      creada_en: '2026-12-08T10:00:00-04:00',
      estado: { codigo: 'RUT', nombre: 'En ruta de entrega' },
      destinatario: 'Luis Mamani',
      destino: 'Santa Cruz',
      servicio: 'Express',
      piezas: 1,
      total: 45,
      modalidad_pago: 'CREDITO',
      fecha_estimada: '2026-12-09',
      entregada_en: null,
      con_incidencia: false,
    };
    montarLogueado('/', {
      'GET /api/cli/inicio': () =>
        json({
          data: {
            saludo: 'Buenos días, Carla',
            kpis: { activos: 3, entregados_mes: 12, con_incidencia: 1, saldo_por_pagar: 850.5 },
            en_camino_hoy: [envio],
            activos: [envio, { ...envio, id: '42', numero: 'EMP-00000042', destinatario: 'Ana Quispe', estado: { codigo: 'HUB', nombre: 'En centro de distribución' }, con_incidencia: true }],
            credito: { linea: 2000, saldo: 850.5, disponible: 1149.5, vencido: 300, bloqueado: true },
          },
        }),
    });

    expect(await screen.findByRole('heading', { name: 'Buenos días, Carla' })).toBeInTheDocument();
    expect(screen.getByRole('alert')).toHaveTextContent('Tienes un saldo vencido de Bs 300,00');
    expect(screen.getByText('Entregados este mes').closest('article')).toHaveTextContent('12');
    expect(screen.getAllByText('Bs 850,50').length).toBeGreaterThan(0);
    expect(screen.getByRole('progressbar', { name: 'Crédito usado' })).toHaveAttribute('aria-valuenow', '43');
    expect(screen.getAllByText('Luis Mamani').length).toBe(2);
    expect(screen.getByText('EMP-00000042')).toBeInTheDocument();
  });

  it('sin envíos lo dice, y cerrar sesión vuelve al ingreso', async () => {
    const u = userEvent.setup();
    const llamadas = montarLogueado('/', { 'GET /api/cli/inicio': () => json(inicioVacio), 'POST /api/cli/logout': () => json({ message: 'Sesión cerrada.' }) });
    expect(await screen.findByText('Hoy no tienes entregas en camino.')).toBeInTheDocument();
    expect(screen.getByText('No tienes envíos en curso.')).toBeInTheDocument();

    await u.click(screen.getAllByRole('button', { name: /Cerrar sesión/ })[0]);
    expect(await screen.findByRole('heading', { name: 'Ingresa a tu cuenta' })).toBeInTheDocument();
    expect(llamadas.some((l) => l.clave === 'POST /api/cli/logout')).toBe(true);
    expect(localStorage.getItem('stagecli.token')).toBeNull();
  });
});
