import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const llamada = (ll: { clave: string; cuerpo: unknown }[], clave: string) => ll.find((l) => l.clave === clave)?.cuerpo;

const color = (hex: string) => ({ hex, contraste: 8.1, legible: true, para_textos: hex });
const marca = (extra = {}) => ({
  nombre_comercial: 'Rápido Bolivia',
  eslogan: null,
  anio_fundacion: 2010,
  historia: null,
  logo_horizontal_url: null,
  isotipo_url: null,
  logo_monocromo_url: null,
  favicon_url: null,
  fondo_ingreso_url: null,
  colores: { primario: color('#0F4C81'), secundario: null, acento: color('#F28C28') },
  tipografia: 'INTER',
  estilo_bordes: 'SUAVE',
  ...extra,
});

describe('ADM-25 Identidad de marca', () => {
  it('revisa el contraste del color y guarda el borrador', async () => {
    const ll = montarLogueado(
      '/marca',
      {
        'GET /api/admin/marca': () => json({ data: { publicada: marca(), borrador: null, historial: [] } }),
        'GET /api/admin/marca/contraste': (req) => {
          const hex = new URL(req.url).searchParams.get('color');
          return json({ data: hex === '#FFD400' ? { hex, contraste: 1.4, legible: false, para_textos: '#7A6500' } : { hex, contraste: 8.1, legible: true, para_textos: hex } });
        },
        'PATCH /api/admin/marca': () => json({ data: {} }),
      },
      ['marca.gestionar'],
    );
    const primario = await screen.findByLabelText('Color primario');
    await userEvent.clear(primario);
    await userEvent.type(primario, '#ffd400');
    expect(await screen.findByText(/Poco contraste/, {}, { timeout: 2000 })).toBeInTheDocument();
    expect(screen.getByText('#7A6500')).toBeInTheDocument();
    await userEvent.clear(screen.getByLabelText('Nombre comercial'));
    await userEvent.type(screen.getByLabelText('Nombre comercial'), 'Rápido BO');
    await userEvent.selectOptions(screen.getByLabelText('Bordes'), 'REDONDEADO');
    expect(screen.getByTestId('vista-previa-marca')).toHaveTextContent('Rápido BO');
    await userEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }));
    await waitFor(() =>
      expect(llamada(ll, 'PATCH /api/admin/marca')).toEqual({
        nombre_comercial: 'Rápido BO',
        eslogan: null,
        anio_fundacion: 2010,
        historia: null,
        color_primario: '#FFD400',
        color_secundario: null,
        color_acento: '#F28C28',
        tipografia: 'INTER',
        estilo_bordes: 'REDONDEADO',
      }),
    );
  });

  it('publica el borrador y vuelve a aplicar la marca a la app', async () => {
    const ll = montarLogueado(
      '/marca',
      {
        'GET /api/admin/marca': () =>
          json({
            data: {
              publicada: marca(),
              borrador: marca({ nombre_comercial: 'Rápido BO' }),
              historial: [{ id: 4, vigente: true, publicada_por: 'María Salinas', publicada_en: '2026-12-01T10:30:00Z' }],
            },
          }),
        'GET /api/admin/marca/contraste': (req) => json({ data: color(new URL(req.url).searchParams.get('color') ?? '') }),
        'POST /api/admin/marca/publicar': () => json({ data: {} }),
      },
      ['marca.gestionar'],
    );
    expect(await screen.findByText(/Hay un borrador sin publicar/)).toBeInTheDocument();
    // 10:30 UTC = 06:30 en La Paz.
    expect(screen.getByText('01/12/2026 06:30')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Publicar marca' }));
    const dlg = await screen.findByRole('dialog', { name: 'Publicar marca' });
    await userEvent.click(within(dlg).getByRole('button', { name: 'Publicar' }));
    await waitFor(() => expect(ll.some((l) => l.clave === 'POST /api/admin/marca/publicar')).toBe(true));
    await waitFor(() => expect(ll.filter((l) => l.clave === 'GET /api/web/inicio').length).toBe(2));
  });
});

const sitio = {
  subdominio: 'empresa-demo.stagecargo.com',
  dominio_propio: 'www.rapido.com.bo',
  dominio_estado: 'PENDIENTE',
  dominio_instrucciones: [
    { tipo: 'CNAME', nombre: 'www.rapido.com.bo', valor: 'empresa-demo.stagecargo.com' },
    { tipo: 'TXT', nombre: '_stagecargo.www.rapido.com.bo', valor: 'abc123' },
  ],
  titulo: 'Rápido',
  eslogan: null,
  telefono: '22445566',
  whatsapp: null,
  email_contacto: null,
  direccion: null,
  redes: { facebook: 'https://facebook.com/rapido' },
  seo: {},
  portada: { titulo: 'Envíos a toda Bolivia', subtitulo: null, imagen_url: null, accesos: ['enviar', 'cotizar'], secciones: ['rastreo', 'accesos', 'servicios'] },
  publicado: false,
};

describe('ADM-22 Sitio web', () => {
  it('guarda los datos de contacto y las redes vacías como null', async () => {
    const ll = montarLogueado('/sitio', { 'GET /api/admin/sitio': () => json({ data: sitio }), 'PATCH /api/admin/sitio': () => json({ data: sitio }) }, ['sitio.gestionar']);
    expect(await screen.findByText(/no está publicado/)).toBeInTheDocument();
    await userEvent.type(screen.getByLabelText('WhatsApp'), '70011223');
    await userEvent.clear(screen.getByLabelText('Facebook'));
    await userEvent.type(screen.getByLabelText('Instagram'), 'https://instagram.com/rapido');
    await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(llamada(ll, 'PATCH /api/admin/sitio')).toMatchObject({ telefono: '22445566', whatsapp: '70011223', eslogan: null }));
    expect((llamada(ll, 'PATCH /api/admin/sitio') as { redes: object }).redes).toEqual({
      facebook: null,
      instagram: 'https://instagram.com/rapido',
      tiktok: null,
      youtube: null,
      linkedin: null,
      x: null,
    });
  });

  it('ordena y oculta secciones de la portada', async () => {
    const ll = montarLogueado('/sitio', { 'GET /api/admin/sitio': () => json({ data: sitio }), 'PATCH /api/admin/sitio': () => json({ data: sitio }) }, ['sitio.gestionar']);
    await userEvent.click(await screen.findByRole('tab', { name: 'Portada' }));
    await userEvent.click(screen.getByRole('button', { name: 'Subir Servicios' }));
    await userEvent.click(screen.getByLabelText('Accesos rápidos'));
    await userEvent.click(screen.getByLabelText('Cobertura'));
    await userEvent.click(screen.getByLabelText('Pedir recojo'));
    await userEvent.click(screen.getByRole('button', { name: 'Guardar portada' }));
    await waitFor(() =>
      expect(llamada(ll, 'PATCH /api/admin/sitio')).toEqual({
        portada: { titulo: 'Envíos a toda Bolivia', subtitulo: null, accesos: ['enviar', 'cotizar', 'recojo'], secciones: ['rastreo', 'servicios', 'cobertura'] },
      }),
    );
  });

  it('muestra los registros DNS y avisa si todavía no se puede verificar', async () => {
    montarLogueado(
      '/sitio',
      {
        'GET /api/admin/sitio': () => json({ data: sitio }),
        'POST /api/admin/sitio/dominio/verificar': () => json({ message: 'x', errors: { dominio_propio: ['Todavía no vemos el registro TXT.'] } }, 422),
      },
      ['sitio.gestionar'],
    );
    await userEvent.click(await screen.findByRole('tab', { name: 'Dominio' }));
    expect(screen.getByText('abc123')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Verificar dominio' }));
    expect(await screen.findByText('Todavía no vemos el registro TXT.')).toBeInTheDocument();
  });

  it('crea una página con la dirección sacada del título', async () => {
    const ll = montarLogueado(
      '/sitio',
      { 'GET /api/admin/sitio': () => json({ data: sitio }), 'GET /api/admin/sitio/paginas': () => json({ data: [] }), 'POST /api/admin/sitio/paginas': () => json({ data: {} }, 201) },
      ['sitio.gestionar'],
    );
    await userEvent.click(await screen.findByRole('tab', { name: 'Páginas' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Nueva página' }));
    const dlg = await screen.findByRole('dialog', { name: 'Nueva página' });
    await userEvent.type(within(dlg).getByLabelText('Título'), 'Artículos prohibidos');
    await userEvent.selectOptions(within(dlg).getByLabelText('Tipo'), 'PROHIBIDOS');
    await userEvent.type(within(dlg).getByLabelText('Contenido (Markdown)'), '# No enviamos');
    await userEvent.click(within(dlg).getByLabelText('Publicada'));
    await userEvent.click(within(dlg).getByRole('button', { name: 'Guardar' }));
    await waitFor(() =>
      expect(llamada(ll, 'POST /api/admin/sitio/paginas')).toEqual({
        titulo: 'Artículos prohibidos',
        slug: 'articulos-prohibidos',
        tipo: 'PROHIBIDOS',
        contenido: '# No enviamos',
        en_menu: false,
        en_pie: true,
        publicada: true,
      }),
    );
  });
});

const mensaje = {
  id: 3,
  codigo: 'MSG-0003',
  asunto: 'CUENTA_CORPORATIVA',
  asunto_nombre: 'Cuenta corporativa',
  nombre: 'Lucía Mamani',
  email: 'lucia@ferreteria.bo',
  celular: '70012345',
  ciudad: 'La Paz',
  estado: 'NUEVO',
  primera_linea: 'Queremos abrir una cuenta',
  responsable: null,
  creado_en: '2026-12-08T09:15:00Z',
  hace_horas: 26,
};
const detalle = {
  ...mensaje,
  mensaje: 'Queremos abrir una cuenta para envíos semanales.',
  guia_numero: null,
  guia: null,
  cliente: null,
  tiene_adjunto: false,
  datos: null,
  alta_cliente: { tipo_persona: 'CORPORATIVO', nombre: 'Ferretería Andina', razon_social: 'Ferretería Andina SRL', nit: '1020304050', email: 'lucia@ferreteria.bo', celular: '70012345' },
  respuestas: [],
};

describe('ADM-23 Mensajes de contacto', () => {
  const rutas = () => ({
    'GET /api/admin/mensajes': () => json({ data: [mensaje], meta: { promedio_respuesta_horas: 3.5, sin_responder_24h: 1, nuevos: 1 } }),
    'GET /api/admin/mensajes/3': () => json({ data: detalle }),
    'POST /api/admin/mensajes/3/asignar': () => json({ data: detalle }),
    'POST /api/admin/mensajes/3/responder': () => json({ data: detalle }),
  });

  it('se asigna el mensaje y responde por WhatsApp', async () => {
    const ll = montarLogueado('/mensajes', rutas(), ['mensajes.gestionar']);
    expect(await screen.findByText('3.5 h')).toBeInTheDocument();
    await userEvent.click(await screen.findByText(/Lucía Mamani/));
    const dlg = await screen.findByRole('dialog', { name: 'Mensaje MSG-0003' });
    await userEvent.click(await within(dlg).findByRole('button', { name: 'Asignarme' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/mensajes/3/asignar')).toEqual({ user_id: 1 }));
    await userEvent.click(within(dlg).getByRole('radio', { name: /WhatsApp/ }));
    await userEvent.type(within(dlg).getByLabelText('Respuesta'), 'Hola Lucía, te llamamos hoy.');
    await userEvent.click(within(dlg).getByRole('button', { name: /Responder/ }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/mensajes/3/responder')).toEqual({ canal: 'WHATSAPP', texto: 'Hola Lucía, te llamamos hoy.' }));
  });

  it('da de alta al cliente corporativo con los datos del mensaje', async () => {
    montarLogueado(
      '/mensajes',
      {
        ...rutas(),
        'GET /api/admin/clientes': () => json({ data: [], meta: { current_page: 1, last_page: 1, total: 0, pendientes: 0, tipos_cliente: [] } }),
        'GET /api/admin/sucursales': () => json({ data: [] }),
        'GET /api/admin/tarifarios': () => json({ data: [] }),
      },
      ['mensajes.gestionar', 'cliente.gestionar'],
    );
    await userEvent.click(await screen.findByText(/Lucía Mamani/));
    const dlg = await screen.findByRole('dialog', { name: 'Mensaje MSG-0003' });
    await userEvent.click(await within(dlg).findByRole('button', { name: 'Dar de alta' }));
    const alta = await screen.findByRole('dialog', { name: 'Nuevo cliente' });
    expect(within(alta).getByLabelText('Nombre comercial *')).toHaveValue('Ferretería Andina');
    expect(within(alta).getByLabelText(/^Celular/)).toHaveValue('70012345');
    expect(within(alta).getByLabelText('Correo')).toHaveValue('lucia@ferreteria.bo');
  });
});
