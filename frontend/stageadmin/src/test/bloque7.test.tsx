import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const llamada = (ll: { clave: string; cuerpo: unknown }[], clave: string) => ll.find((l) => l.clave === clave)?.cuerpo;

describe('ADM-15 Plantillas de WhatsApp', () => {
  it('edita el texto, muestra la vista previa y guarda', async () => {
    const ll = montarLogueado(
      '/plantillas',
      {
        'GET /api/admin/plantillas': () =>
          json({
            data: [{ evento: 'en_camino', nombre: 'En camino', descripcion: 'Sale a reparto', se_dispara_automaticamente: true, plantilla: null, estadistica: null }],
            meta: { variables: [{ variable: '{nombre}', descripcion: 'Nombre' }, { variable: '{guia}', descripcion: 'Guía' }] },
          }),
        'POST /api/admin/plantillas/en_camino/vista-previa': () => json({ data: { texto: 'Hola Ana, tu envío va en camino.', variables_meta: [{ meta: '{{1}}', variable: '{nombre}', ejemplo: 'Ana' }] } }),
        'PUT /api/admin/plantillas/en_camino': () => json({ data: {} }, 201),
      },
      ['empresa.configurar'],
    );
    await userEvent.click(await screen.findByText('En camino'));
    const dlg = await screen.findByRole('dialog', { name: 'En camino' });
    await userEvent.type(within(dlg).getByLabelText('Texto del mensaje *'), 'Hola , tu envío va en camino.');
    expect(await within(dlg).findByText('Hola Ana, tu envío va en camino.', {}, { timeout: 2000 })).toBeInTheDocument();
    expect(within(dlg).getByText(/\{\{1\}\} = \{nombre\}/)).toBeInTheDocument();
    await userEvent.type(within(dlg).getByLabelText('Nombre en Meta'), 'guia_en_camino');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Guardar plantilla' }));
    await waitFor(() =>
      expect(llamada(ll, 'PUT /api/admin/plantillas/en_camino')).toEqual({
        cuerpo: 'Hola , tu envío va en camino.',
        plantilla_ext: 'guia_en_camino',
        idioma: 'es',
        estado_meta: 'BORRADOR',
        activa: true,
        botones: [],
      }),
    );
  });
});

describe('ADM-16 Reglas de excepción', () => {
  it('crea una regla sin lectura mandando solo los parámetros de su tipo', async () => {
    const ll = montarLogueado(
      '/excepciones',
      {
        'GET /api/admin/reglas-excepcion': () =>
          json({
            data: [],
            tipos: [
              { codigo: 'SIN_LECTURA', descripcion: 'Pieza sin lectura en N horas', evaluable: true, parametros: { horas: 24, estados: ['ALO', 'ALD'] } },
              { codigo: 'RIESGO_SLA', descripcion: 'Cerca de vencer', evaluable: true, parametros: { umbral_pct: 80 } },
            ],
          }),
        'POST /api/admin/reglas-excepcion': () => json({ data: {} }, 201),
      },
      ['excepcion.configurar'],
    );
    await userEvent.click(await screen.findByRole('button', { name: 'Nueva regla' }));
    const dlg = await screen.findByRole('dialog', { name: 'Nueva regla' });
    await userEvent.type(within(dlg).getByLabelText('Código *'), 'sin-lect-12');
    await userEvent.type(within(dlg).getByLabelText('Descripción *'), 'Sin lectura en 12 h');
    await userEvent.clear(within(dlg).getByLabelText('Horas'));
    await userEvent.type(within(dlg).getByLabelText('Horas'), '12');
    await userEvent.click(within(dlg).getByLabelText(/Almacén destino/));
    await userEvent.click(within(dlg).getByLabelText(/En hub/));
    expect(within(dlg).queryByLabelText('Alertar al % del plazo')).not.toBeInTheDocument();
    await userEvent.click(within(dlg).getByRole('button', { name: 'Crear regla' }));
    await waitFor(() =>
      expect(llamada(ll, 'POST /api/admin/reglas-excepcion')).toEqual({
        codigo: 'SIN-LECT-12',
        tipo: 'SIN_LECTURA',
        descripcion: 'Sin lectura en 12 h',
        severidad: 'MEDIA',
        rol_notificar: null,
        responsable_id: null,
        activa: true,
        parametros: { horas: 12, estados: ['ALO', 'HUB'] },
      }),
    );
  });
});

describe('Bandeja de excepciones', () => {
  const exc = {
    id: 5,
    tipo: 'SIN_LECTURA',
    severidad: 'ALTA',
    estado: 'ABIERTA',
    resolucion: null,
    detalle: 'Sin lectura en 48 h',
    guia: { id: 'g1', numero: 90104, estado: 'ALD' },
    pieza: { id: 9, codigo: 'EMP-90104-1/1', estado: 'ALD' },
    ultimo_evento: { estado: 'ALD', ocurrido_en: '2026-12-07T10:00:00+00:00', hace_horas: 50 },
    sucursal: { id: 3, abreviatura: 'LPZ', nombre: 'La Paz' },
    responsable: null,
    regla_codigo: 'SIN-LECT-48',
    dispositivo: null,
    detectada_en: '2026-12-09T08:00:00+00:00',
    antiguedad_horas: 3,
    cerrada_en: null,
  };
  const detalle = {
    ...exc,
    regla: { id: 1, codigo: 'SIN-LECT-48', descripcion: 'Sin lectura 48 h', condicion_texto: 'Sin lectura en 48 h en ALD' },
    timeline: [{ tipo: 'EVENTO', cuando: '2026-12-07T10:00:00+00:00', estado: 'ALD', detalle: 'Desconsolidado', usuario: 'Luis' }],
    notas: [],
    reclamos: [],
    resoluciones: [
      { codigo: 'ENCONTRADA', descripcion: 'Apareció.' },
      { codigo: 'PERDIDA', descripcion: 'Se declara perdida.' },
    ],
  };

  it('se la asigna y al resolverla como perdida exige el comentario', async () => {
    const ll = montarLogueado(
      '/bandeja-excepciones',
      {
        'GET /api/excepciones': () => json({ data: [exc], meta: { pagina: 1, paginas: 1, total: 1, pendientes_por_severidad: { ALTA: 1 } } }),
        'GET /api/excepciones/5': () => json({ data: detalle }),
        'PATCH /api/excepciones/5': () => json({ data: detalle }),
        'POST /api/excepciones/5/resolver': () => json({ data: { ...detalle, estado: 'CERRADA' } }),
      },
      ['excepcion.gestionar'],
    );
    await userEvent.click(await screen.findByText('90104'));
    const dlg = await screen.findByRole('dialog', { name: 'Sin lectura · #5' });
    expect(await within(dlg).findByText('Desconsolidado')).toBeInTheDocument();
    await userEvent.click(within(dlg).getByRole('button', { name: 'Asignarme' }));
    await waitFor(() => expect(llamada(ll, 'PATCH /api/excepciones/5')).toEqual({ responsable_id: 1 }));

    await userEvent.click(within(dlg).getByRole('button', { name: 'Resolver' }));
    const res = await screen.findByRole('dialog', { name: 'Resolver excepción' });
    await userEvent.click(within(res).getByLabelText(/Perdida/));
    const cerrar = within(res).getByRole('button', { name: 'Cerrar excepción' });
    expect(cerrar).toBeDisabled();
    await userEvent.type(within(res).getByLabelText('Comentario *'), 'No apareció en el inventario');
    await userEvent.click(cerrar);
    await waitFor(() => expect(llamada(ll, 'POST /api/excepciones/5/resolver')).toEqual({ resolucion: 'PERDIDA', comentario: 'No apareció en el inventario', monto_reclamado: null }));
  });
});

describe('ADM-17 Reportes', () => {
  it('muestra la vista previa con su resumen y programa el envío con los filtros', async () => {
    const ll = montarLogueado(
      '/reportes',
      {
        'GET /api/admin/reportes': () =>
          json({
            data: [
              {
                clave: 'cobros-por-medio',
                nombre: 'Cobros por medio',
                descripcion: 'Lo cobrado',
                columnas: [
                  { clave: 'medio', titulo: 'Medio' },
                  { clave: 'total', titulo: 'Total (Bs)' },
                ],
                filtros: ['desde', 'hasta', 'medio'],
              },
            ],
          }),
        'GET /api/admin/reportes/cobros-por-medio': () =>
          json({ data: { reporte: 'Cobros por medio', columnas: [{ clave: 'medio', titulo: 'Medio' }, { clave: 'total', titulo: 'Total (Bs)' }], filas: [{ medio: 'EFECTIVO', total: 227.5 }], hay_mas: false, resumen: { cobros: 4, total: 227.5 } } }),
        'POST /api/admin/reportes/programados': () => json({ data: {} }, 201),
        'GET /api/admin/reportes/programados': () => json({ data: [] }),
      },
      ['tablero.ver'],
    );
    expect(await screen.findByText('EFECTIVO')).toBeInTheDocument();
    expect(screen.getByTestId('resumen')).toHaveTextContent('227,50');
    await userEvent.selectOptions(screen.getByLabelText('Medio'), 'QR');
    await waitFor(() => expect(ll.some((l) => l.clave === 'GET /api/admin/reportes/cobros-por-medio' && (l as unknown as { url: URL }).url.searchParams.get('medio') === 'QR')).toBe(true));

    await userEvent.click(screen.getByRole('button', { name: 'Programar' }));
    const dlg = await screen.findByRole('dialog', { name: 'Programar envío' });
    await userEvent.type(within(dlg).getByLabelText('Destinatarios *'), 'gerencia@demo.test, ventas@demo.test');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Programar' }));
    await waitFor(() =>
      expect(llamada(ll, 'POST /api/admin/reportes/programados')).toEqual({
        reporte: 'cobros-por-medio',
        frecuencia: 'SEMANAL',
        dia: 1,
        formato: 'xlsx',
        destinatarios: ['gerencia@demo.test', 'ventas@demo.test'],
        activo: true,
        filtros: { medio: 'QR' },
      }),
    );
  });
});

describe('Reclamos', () => {
  const reclamo = {
    id: 3,
    numero: 12,
    guia: { id: 'g', numero: 90100 },
    tipo: { codigo: 'DANO', nombre: 'Daño' },
    estado: { codigo: 'EN_REVISION', nombre: 'En revisión' },
    monto_reclamado: 800,
    monto_aprobado: null,
    tope_asegurado: 500,
    plazo_respuesta: '2026-12-01',
    plazo_vencido: true,
    creado_en: '2026-11-21 10:00',
    cliente: { id: 2, codigo: 'CLI-2', nombre: 'Tienda Kantuta' },
  };

  it('no deja aprobar más de lo asegurado y el rechazo pide la resolución', async () => {
    const ll = montarLogueado(
      '/reclamos',
      {
        'GET /api/admin/reclamos': () => json({ data: [reclamo] }),
        'GET /api/admin/reclamos/3': () => json({ data: { ...reclamo, descripcion: 'Llegó roto', resolucion: null, datos_bancarios: null, pagado_en: null, timeline: [] } }),
        'POST /api/admin/reclamos/3/rechazar': () => json({ data: reclamo }),
      },
      ['reclamo.gestionar'],
    );
    await userEvent.click(await screen.findByText(/N° 12/));
    expect(screen.getByText(/· vencido/)).toBeInTheDocument();
    const dlg = await screen.findByRole('dialog', { name: 'Reclamo N° 12' });

    await userEvent.click(within(dlg).getByRole('button', { name: 'Aprobar' }));
    let accion = await screen.findByRole('dialog', { name: 'Aprobar reclamo' });
    const monto = within(accion).getByLabelText(/Monto aprobado/);
    expect(monto).toHaveValue(500);
    await userEvent.clear(monto);
    await userEvent.type(monto, '600');
    expect(within(accion).getByRole('button', { name: 'Aprobar reclamo' })).toBeDisabled();
    await userEvent.click(within(accion).getByRole('button', { name: 'Cerrar' }));

    await userEvent.click(within(dlg).getByRole('button', { name: 'Rechazar' }));
    accion = await screen.findByRole('dialog', { name: 'Rechazar reclamo' });
    await userEvent.type(within(accion).getByLabelText('Por qué se rechaza *'), 'El daño es previo al envío');
    await userEvent.click(within(accion).getByRole('button', { name: 'Rechazar reclamo' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/reclamos/3/rechazar')).toEqual({ resolucion: 'El daño es previo al envío' }));
  });
});
