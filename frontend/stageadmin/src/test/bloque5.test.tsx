import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const permisos = ['caja.gestionar', 'cuenta_corriente.gestionar', 'factura.gestionar', 'liquidacion.gestionar', 'cupones.gestionar'];
const sucursales = () => json({ data: [{ id: 3, abreviatura: 'LPZ', nombre: 'La Paz Central', tipo: 'OFICINA', activa: true }] });
const llamada = (ll: { clave: string; cuerpo: unknown }[], clave: string) => ll.find((l) => l.clave === clave)?.cuerpo;

describe('ADM-11 Caja y arqueos', () => {
  const dia = {
    sucursal: { id: 3, nombre: 'La Paz Central' },
    fecha: '2026-12-09',
    jornadas: [{ jornada_id: 8, mensajero: 'Juan Mamani', vehiculo: '1234ABC', estado_jornada: 'ABIERTA', esperado: 250, entregado: null, diferencia: null, arqueo: null }],
    cierres_mostrador: [],
    pagos_qr: [{ id: 40, referencia: 'QR-991', guia: '500', concepto: 'FLETE', importe: 35, hora: '2026-12-09T14:00:00Z', cobrado_por: 'Ana', estado: 'CONFIRMADO', conciliado: false, conciliado_por: null }],
    pendientes_de_confirmar: 0,
    totales: { efectivo_esperado: 250, efectivo_entregado: 0, diferencia: 0, qr: 35, qr_sin_conciliar: 1 },
  };
  const rutas = () => ({
    'GET /api/admin/sucursales': sucursales,
    'GET /api/caja/bandeja': () => json({ data: [] }),
    'GET /api/caja/dia': () => json({ data: dia }),
    'POST /api/caja/jornadas/8/arquear': () => json({ data: { id: 1 } }, 201),
    'POST /api/caja/pagos/40/conciliar': () => json({ data: { id: 40, estado: 'RECHAZADO', conciliado: true } }),
  });

  it('arquea contando billetes: el total sale del conteo', async () => {
    const ll = montarLogueado('/caja', rutas(), permisos);
    await userEvent.click(await screen.findByRole('button', { name: 'Arquear' }));
    const dlg = await screen.findByRole('dialog', { name: 'Arquear a Juan Mamani' });
    await userEvent.click(within(dlg).getByText('Contar por billete y moneda'));
    await userEvent.type(within(dlg).getByLabelText('Bs 200'), '1');
    await userEvent.type(within(dlg).getByLabelText('Bs 50'), '1');
    expect(within(dlg).getByText('Cuadra')).toBeInTheDocument();
    await userEvent.click(within(dlg).getByRole('button', { name: 'Registrar arqueo' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/caja/jornadas/8/arquear')).toEqual({ importe_entregado: 250, denominaciones: { '200': 1, '50': 1 }, observaciones: null }));
  }, 15_000);

  it('rechazar un pago QR pide el motivo', async () => {
    const ll = montarLogueado('/caja', rutas(), permisos);
    await userEvent.click(await screen.findByRole('button', { name: 'Rechazar' }));
    const dlg = await screen.findByRole('dialog');
    const boton = within(dlg).getByRole('button', { name: 'Rechazar pago' });
    expect(boton).toBeDisabled();
    await userEvent.type(within(dlg).getByLabelText('Por qué no se acreditó *'), 'No llegó al banco');
    await userEvent.click(boton);
    await waitFor(() => expect(llamada(ll, 'POST /api/caja/pagos/40/conciliar')).toEqual({ resultado: 'RECHAZADO', observaciones: 'No llegó al banco' }));
  });
});

describe('ADM-12 Cuentas corrientes', () => {
  it('un descuento se manda como ajuste negativo', async () => {
    const cuenta = { cliente: { id: 2, codigo: 'CLI-2', nombre: 'Tienda Kantuta', estado: 'ACTIVO' }, sucursal: null, modalidad_pago: 'CREDITO', limite_credito: 20000, dias_credito: 30, saldo: 300, vencido: 0, dias_mora: 0, ultimo_pago: null, disponible: 19700 };
    const ll = montarLogueado(
      '/cuentas-corrientes',
      {
        'GET /api/admin/sucursales': sucursales,
        'GET /api/cuentas-corrientes': () => json({ data: [cuenta], meta: { total_saldo: 300, total_vencido: 0, clientes_en_mora: 0 } }),
        'GET /api/cuentas-corrientes/2': () => json({ data: { cliente: { id: 2, codigo: 'CLI-2', nombre: 'Tienda Kantuta', modalidad_pago: 'CREDITO', limite_credito: 20000, dias_credito: 30 }, saldo: 300, vencido: 0, dias_mora: 0, ultimo_pago: null, saldo_inicial: 0, movimientos: [] } }),
        'POST /api/cuentas-corrientes/2/ajustes': () => json({ data: {} }, 201),
      },
      permisos,
    );
    await userEvent.click(await screen.findByText('Tienda Kantuta'));
    await userEvent.click(await screen.findByRole('button', { name: /Ajuste/ }));
    const dlg = await screen.findByRole('dialog', { name: 'Ajuste manual' });
    await userEvent.type(within(dlg).getByLabelText('Importe (Bs) *'), '50');
    await userEvent.type(within(dlg).getByLabelText('Motivo *'), 'Descuento por demora');
    await userEvent.click(within(dlg).getByRole('button', { name: 'Registrar ajuste' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/cuentas-corrientes/2/ajustes')).toEqual({ importe: -50, descripcion: 'Descuento por demora' }));
  });
});

describe('ADM-13 Facturación', () => {
  it('corrige el NIT de una rechazada y la reintenta', async () => {
    const factura = { id: 9, tipo: 'INDIVIDUAL', guias: ['500'], cliente: null, sucursal: null, nit_ci: '123', razon_social: 'Perez', importe: 35, estado: 'RECHAZADA', numero: null, cuf: null, tiene_pdf: false, intentos: 1, ultimo_error: 'NIT inexistente', error_tipo: 'RECHAZO', emitida_en: null, anulada_en: null, motivo_anulacion: null, codigo_motivo_anulacion: null, con_excepcion: false, nit_invalido: true, fecha: '2026-12-09T10:00:00Z' };
    const ll = montarLogueado(
      '/facturas',
      {
        'GET /api/admin/sucursales': sucursales,
        'GET /api/facturas': () => json({ data: [factura], meta: { current_page: 1, last_page: 1, total: 1, facturador: 'ERPbo', en_cola: 0, con_error: 0, rechazadas: 1, erp_con_problemas: false } }),
        'GET /api/facturas/9': () =>
          json({
            data: {
              ...factura,
              url_pdf: null,
              url_xml: null,
              erp_respuesta: { codigo: 'NIT_INVALIDO' },
              tipo_documento: null,
              complemento: null,
              correo: null,
              medio_pago: 'EFECTIVO',
              id_transaccion: '5f1c-uuid',
              detalle: [{ nro: 1, concepto: 'FLETE', descripcion: 'SERVICIO DE ENVIO GUIA 500', cantidad: 1, precio_unitario: 35, subtotal: 35 }],
              faltantes_sin: ['Falta la actividad económica (Flete).'],
              llamadas: [{ operacion: 'facturar', ok: false, http_status: 403, codigo: '994', descripcion: 'NIT inexistente', ms: 800, fecha: '2026-12-09T10:00:00Z' }],
            },
          }),
        'PATCH /api/facturas/9': () => json({ data: { ...factura, nit_ci: '1023456027' } }),
        'POST /api/facturas/9/reintentar': () => json({ data: { ...factura, estado: 'PENDIENTE' } }, 202),
        'POST /api/facturas/verificar-nit': () => json({ data: { estado: 'INVALIDO', mensaje: 'El NIT no es válido o no existe en el padrón del SIN.' } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByText('#9'));
    const panel = await screen.findByRole('dialog', { name: 'Factura #9' });
    expect(await within(panel).findAllByText('NIT inexistente')).not.toHaveLength(0);
    expect(within(panel).getByText('SERVICIO DE ENVIO GUIA 500')).toBeInTheDocument();
    expect(within(panel).getByText(/Para emitirla falta configurar/)).toBeInTheDocument();
    const nit = within(panel).getByLabelText('NIT / CI');
    await userEvent.clear(nit);
    await userEvent.type(nit, '1023456027');
    // Verificar el NIT en el padrón del SIN antes de guardarlo.
    await userEvent.click(within(panel).getByRole('button', { name: 'Verificar NIT en el SIN' }));
    expect(await within(panel).findByText('El NIT no es válido o no existe en el padrón del SIN.')).toBeInTheDocument();
    await waitFor(() => expect(llamada(ll, 'POST /api/facturas/verificar-nit')).toEqual({ nit: '1023456027' }));
    await userEvent.click(within(panel).getByRole('button', { name: 'Guardar corrección' }));
    await waitFor(() => expect(llamada(ll, 'PATCH /api/facturas/9')).toEqual({ nit_ci: '1023456027', razon_social: 'Perez', tipo_documento: null, complemento: null, correo: null }));
    await userEvent.click(within(panel).getByRole('button', { name: 'Reintentar envío' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/facturas/9/reintentar')).toEqual({}));
  });

  it('reenvía con excepción una rechazada por NIT, con confirmación', async () => {
    const factura = { id: 9, tipo: 'INDIVIDUAL', guias: ['500'], cliente: null, sucursal: null, nit_ci: '1020304050', razon_social: 'Perez', importe: 35, estado: 'RECHAZADA', numero: null, cuf: null, tiene_pdf: false, intentos: 1, ultimo_error: 'EL NIT ENVIADO NO ES VALIDO', error_tipo: 'RECHAZO', emitida_en: null, anulada_en: null, motivo_anulacion: null, codigo_motivo_anulacion: null, con_excepcion: false, nit_invalido: true, fecha: '2026-12-09T10:00:00Z' };
    const ll = montarLogueado(
      '/facturas',
      {
        'GET /api/admin/sucursales': sucursales,
        'GET /api/facturas': () => json({ data: [factura], meta: { current_page: 1, last_page: 1, total: 1, facturador: 'erpbo', en_cola: 0, con_error: 0, rechazadas: 1, erp_con_problemas: false } }),
        'GET /api/facturas/9': () =>
          json({ data: { ...factura, url_pdf: null, url_xml: null, erp_respuesta: null, tipo_documento: 'NIT', complemento: null, correo: null, medio_pago: 'EFECTIVO', id_transaccion: 'u', detalle: [], faltantes_sin: [], llamadas: [] } }),
        'POST /api/facturas/9/reintentar': () => json({ data: { ...factura, estado: 'PENDIENTE' } }, 202),
      },
      permisos,
    );
    await userEvent.click(await screen.findByText('#9'));
    const panel = await screen.findByRole('dialog', { name: 'Factura #9' });
    expect(await within(panel).findByText(/El SIN no reconoce el NIT 1020304050/)).toBeInTheDocument();
    await userEvent.click(within(panel).getByRole('button', { name: 'Reenviar con excepción' }));
    await userEvent.click(within(panel).getByRole('button', { name: 'Sí, el comprador confirmó el NIT' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/facturas/9/reintentar')).toEqual({ con_excepcion: true }));
  });

  it('anula con el motivo del SIN y revierte una anulación', async () => {
    const factura = { id: 7, tipo: 'INDIVIDUAL', guias: ['501'], cliente: null, sucursal: null, nit_ci: '4844775', razon_social: 'Perez', importe: 35, estado: 'EMITIDA', numero: '33520', cuf: 'CUF1', tiene_pdf: true, intentos: 1, ultimo_error: null, error_tipo: null, emitida_en: '2026-12-09T10:00:00Z', anulada_en: null, motivo_anulacion: null, codigo_motivo_anulacion: null, con_excepcion: false, nit_invalido: false, fecha: '2026-12-09T10:00:00Z' };
    let estado = 'EMITIDA';
    const ficha = () => ({ ...factura, estado, motivo_anulacion: estado === 'ANULADA' ? 'Monto mal cargado' : null, url_pdf: 'https://x/pdf', url_xml: 'https://x/xml', erp_respuesta: null, tipo_documento: 'CI', complemento: null, correo: null, medio_pago: 'EFECTIVO', id_transaccion: 'u', detalle: [], faltantes_sin: [], llamadas: [] });
    const ll = montarLogueado(
      '/facturas',
      {
        'GET /api/admin/sucursales': sucursales,
        'GET /api/facturas': () => json({ data: [factura], meta: { current_page: 1, last_page: 1, total: 1, facturador: 'erpbo', en_cola: 0, con_error: 0, rechazadas: 0, erp_con_problemas: false } }),
        'GET /api/facturas/7': () => json({ data: ficha() }),
        'GET /api/facturas/motivos-anulacion': () => json({ data: [{ codigo: 1, descripcion: 'FACTURA MAL EMITIDA' }, { codigo: 3, descripcion: 'DATOS DE EMISION INCORRECTOS' }] }),
        'POST /api/facturas/7/anular': () => {
          estado = 'ANULADA';
          return json({ data: ficha() });
        },
        'POST /api/facturas/7/revertir-anulacion': () => {
          estado = 'EMITIDA';
          return json({ data: ficha() });
        },
      },
      permisos,
    );
    await userEvent.click(await screen.findByText('33520'));
    const panel = await screen.findByRole('dialog', { name: 'Factura 33520' });
    await userEvent.click(await within(panel).findByRole('button', { name: 'Anular factura' }));
    const motivo = await screen.findByLabelText('Motivo ante el SIN');
    await waitFor(() => expect(within(motivo).getAllByRole('option')).toHaveLength(2));
    await userEvent.selectOptions(motivo, '3');
    await userEvent.type(screen.getByLabelText('Detalle del motivo *'), 'Monto mal cargado');
    await userEvent.click(screen.getByRole('button', { name: 'Anular en ERPbo' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/facturas/7/anular')).toEqual({ motivo: 'Monto mal cargado', codigo_motivo: 3 }));
    await userEvent.click(await within(panel).findByRole('button', { name: 'Revertir anulación' }));
    await userEvent.click(within(panel).getByRole('button', { name: 'Sí, revertir' }));
    await waitFor(() => expect(ll.some((l) => l.clave === 'POST /api/facturas/7/revertir-anulacion')).toBe(true));
  });

  it('con el SIN fuera de línea avisa y registra la factura manual (CAFC) de una pendiente', async () => {
    const factura = { id: 11, tipo: 'INDIVIDUAL', guias: ['502'], cliente: null, sucursal: null, nit_ci: '4844775', razon_social: 'Perez', importe: 35, estado: 'PENDIENTE', numero: null, cuf: null, tiene_pdf: false, intentos: 0, ultimo_error: 'No se puede facturar en línea ahora', error_tipo: 'CONEXION', emitida_en: null, anulada_en: null, motivo_anulacion: null, codigo_motivo_anulacion: null, con_excepcion: false, nit_invalido: false, contingencia: null, fecha: '2026-12-09T10:00:00Z' };
    let contingencia: unknown = null;
    const ficha = () => ({ ...factura, contingencia, url_pdf: null, url_xml: null, erp_respuesta: null, tipo_documento: 'CI', complemento: null, correo: null, medio_pago: 'EFECTIVO', id_transaccion: 'u', detalle: [], faltantes_sin: [], llamadas: [] });
    const ll = montarLogueado(
      '/facturas',
      {
        'GET /api/admin/sucursales': sucursales,
        'GET /api/facturas': () =>
          json({
            data: [factura],
            meta: { current_page: 1, last_page: 1, total: 1, facturador: 'erpbo', en_cola: 1, con_error: 1, rechazadas: 0, erp_con_problemas: true, sin_fuera_de_linea: true, sin_estado: { mensaje: '(!) SERVICIOS FUERA DE LINEA.', desde: '2026-12-09T14:00:00Z', consultado_en: '2026-12-09T14:05:00Z' } },
          }),
        'GET /api/facturas/11': () => json({ data: ficha() }),
        'GET /api/facturas/cafc': () => json({ data: [{ id: 2, codigo: '101BBC9CEC2E', descripcion: null, sucursal: null, numero_desde: 1, numero_hasta: 50, activo: true, usados: 3, siguiente: 4 }] }),
        'POST /api/facturas/11/contingencia': () => {
          contingencia = { cafc: '101BBC9CEC2E', numero: 4, fecha: '2026-12-09T13:30:00Z' };
          return json({ data: ficha() });
        },
      },
      permisos,
    );
    expect(await screen.findByText(/No se puede facturar en línea desde/)).toBeInTheDocument();
    await userEvent.click(await screen.findByText('#11'));
    const panel = await screen.findByRole('dialog', { name: 'Factura #11' });
    await userEvent.click(await within(panel).findByRole('button', { name: 'Factura manual (CAFC)' }));
    const dialogo = await screen.findByRole('dialog', { name: 'Factura manual para la #11' });
    expect(await within(dialogo).findByPlaceholderText('4')).toBeInTheDocument();
    const fecha = within(dialogo).getByLabelText('Fecha y hora en que se entregó');
    await userEvent.clear(fecha);
    await userEvent.type(fecha, '2026-12-09T09:30');
    await userEvent.click(within(dialogo).getByRole('button', { name: 'Registrar' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/facturas/11/contingencia')).toEqual({ cafc_id: 2, numero: 4, fecha: '2026-12-09T09:30' }));
    expect(await within(panel).findByText(/Factura manual de contingencia/)).toBeInTheDocument();
  });
});

describe('ADM-14 Liquidaciones COD', () => {
  it('genera la liquidación de un remitente pendiente y la abre', async () => {
    const detalle = { id: 15, cliente: { id: 2, codigo: 'CLI-2', nombre: 'Tienda Kantuta' }, sucursal: null, desde: '2026-12-01', hasta: '2026-12-09', guias: 2, total_cobrado: 400, comision: 12, neto: 388, estado: 'BORRADOR', created_at: null, detalle_guias: [], generada_por: 'Ana', aprobada_por: null, aprobada_en: null, pagada_por: null, pagada_en: null, medio_pago: null, comprobante: null, comprobante_url: null, observaciones: null };
    const ll = montarLogueado(
      '/liquidaciones',
      {
        'GET /api/admin/sucursales': sucursales,
        'GET /api/liquidaciones-cod/pendientes': () => json({ data: [{ cliente_id: 2, cliente: { id: 2, codigo: 'CLI-2', nombre: 'Tienda Kantuta' }, sucursal: null, guias: 2, total_cobrado: 400 }] }),
        'POST /api/liquidaciones-cod': () => json({ data: detalle }, 201),
        'GET /api/liquidaciones-cod': () => json({ data: [detalle], meta: { current_page: 1, last_page: 1, total: 1 } }),
        'GET /api/liquidaciones-cod/15': () => json({ data: detalle }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('button', { name: 'Generar' }));
    const dlg = await screen.findByRole('dialog', { name: 'Liquidar a Tienda Kantuta' });
    await userEvent.click(within(dlg).getByRole('button', { name: 'Generar borrador' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/liquidaciones-cod')).toMatchObject({ cliente_id: 2, desde: expect.stringMatching(/-01$/) }));
    expect(await screen.findByRole('dialog', { name: /Liquidación #15/ })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Aprobar' })).toBeInTheDocument();
  });
});

describe('ADM-24 Cupones', () => {
  it('un descuento por porcentaje manda porcentaje y no valor', async () => {
    const ll = montarLogueado(
      '/cupones',
      {
        'GET /api/admin/cupones': () => json({ data: [], meta: { activos: 0, monto_emitido: 0, monto_usado: 0, monto_usado_saldo: 0, saldo_pendiente: 0 } }),
        'GET /api/admin/servicios': () => json({ data: [] }),
        'POST /api/admin/cupones': () => json({ data: { id: 70, codigo: 'PROMO10' } }, 201),
        'GET /api/admin/cupones/70': () => json({ message: 'x' }, 404),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('button', { name: /Nuevo cupón/ }));
    const panel = await screen.findByRole('dialog', { name: 'Nuevo cupón' });
    await userEvent.selectOptions(within(panel).getByLabelText('Tipo *'), 'DESCUENTO');
    await userEvent.type(within(panel).getByLabelText(/^Código/), 'PROMO10');
    await userEvent.selectOptions(within(panel).getByLabelText('Descuento en'), 'porcentaje');
    await userEvent.type(within(panel).getByLabelText('Porcentaje *'), '10');
    await userEvent.click(within(panel).getByRole('button', { name: 'Crear cupón' }));
    await waitFor(() => expect(llamada(ll, 'POST /api/admin/cupones')).toMatchObject({ tipo: 'DESCUENTO', codigo: 'PROMO10', valor: null, porcentaje: 10, envios_incluidos: null }));
  });
});

describe('ADM-13 Códigos SIN', () => {
  it('elige actividad y producto de los catálogos de ERPbo y el código SIN de la sucursal', async () => {
    const config = {
      general: { actividad: null, codigo_producto_sin: null, unidad_medida: 58, sucursal_matriz: 0, punto_venta_matriz: 0 },
      conceptos_disponibles: [
        { concepto: 'FLETE', nombre: 'Flete (servicio de envío)', plantilla: 'SERVICIO DE ENVIO GUIA {referencia}' },
        { concepto: 'ALMACENAJE', nombre: 'Almacenaje', plantilla: 'ALMACENAJE GUIA {referencia}' },
      ],
      conceptos: [],
      sucursales: [{ id: 3, abreviatura: 'LPZ', nombre: 'La Paz Central', sin_codigo_sucursal: null, sin_punto_venta: null }],
      faltantes: ['Falta la actividad económica por defecto.', 'Sucursales sin su código de sucursal del SIN: La Paz Central.'],
      erpbo_configurado: true,
      driver: 'erpbo',
    };
    const catalogo = (data: unknown) => () => json({ data });
    const ll = montarLogueado(
      '/facturacion-sin',
      {
        'GET /api/admin/empresa/facturacion-sin': () => json({ data: config }),
        'GET /api/admin/servicios': () => json({ data: [{ id: 1, codigo: 'STD', nombre: 'Estándar' }] }),
        'GET /api/admin/empresa/facturacion-sin/catalogos/actividades': catalogo([{ codigo: '492300', descripcion: 'TRANSPORTE DE CARGA' }]),
        'GET /api/admin/empresa/facturacion-sin/catalogos/productos_sin': catalogo([
          { codigo: '99100', descripcion: 'OTROS SERVICIOS', actividad: '492300' },
          { codigo: '83141', descripcion: 'SOFTWARE', actividad: '620100' },
        ]),
        'GET /api/admin/empresa/facturacion-sin/catalogos/unidades_medida': catalogo([{ codigo: '58', descripcion: 'UNIDAD (SERVICIOS)' }]),
        'GET /api/admin/empresa/facturacion-sin/catalogos/sucursales': catalogo([{ codigo: '0', descripcion: 'CASA MATRIZ' }, { codigo: '1', descripcion: 'AV. ARCE' }]),
        'PUT /api/admin/empresa/facturacion-sin': () => json({ data: { ...config, faltantes: [] } }),
        'GET /api/admin/empresa/facturacion-sin/cafc': () => json({ data: [] }),
      },
      ['empresa.configurar'],
    );
    expect(await screen.findByText('Sucursales sin su código de sucursal del SIN: La Paz Central.')).toBeInTheDocument();
    const actividad = await screen.findByLabelText('Actividad económica');
    await waitFor(() => expect(within(actividad).getAllByRole('option')).toHaveLength(2));
    await userEvent.selectOptions(actividad, '492300');
    // Solo los productos de la actividad elegida.
    const producto = screen.getByLabelText('Producto o servicio del SIN');
    expect(within(producto).queryByText('83141 · SOFTWARE')).toBeNull();
    await userEvent.selectOptions(producto, '99100');
    await waitFor(() => expect(within(screen.getByLabelText('Sucursal del SIN de La Paz Central')).getAllByRole('option')).toHaveLength(3));
    await userEvent.selectOptions(screen.getByLabelText('Sucursal del SIN de La Paz Central'), '1');
    await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() =>
      expect(llamada(ll, 'PUT /api/admin/empresa/facturacion-sin')).toEqual({
        general: { actividad: '492300', codigo_producto_sin: 99100, unidad_medida: 58, sucursal_matriz: 0, punto_venta_matriz: 0 },
        conceptos: [],
        sucursales: [{ id: 3, abreviatura: 'LPZ', nombre: 'La Paz Central', sin_codigo_sucursal: 1, sin_punto_venta: null }],
      }),
    );
  });
});

describe('ADM-13 Contingencia (CAFC)', () => {
  it('agrega un talonario CAFC', async () => {
    const config = { general: { actividad: '492300', codigo_producto_sin: 99100, unidad_medida: 58, sucursal_matriz: 0, punto_venta_matriz: 0 }, conceptos_disponibles: [], conceptos: [], sucursales: [], faltantes: [], erpbo_configurado: false, driver: 'erpbo' };
    const ll = montarLogueado(
      '/facturacion-sin',
      {
        'GET /api/admin/empresa/facturacion-sin': () => json({ data: config }),
        'GET /api/admin/servicios': () => json({ data: [] }),
        'GET /api/admin/sucursales': sucursales,
        'GET /api/admin/empresa/facturacion-sin/cafc': () => json({ data: [] }),
        'POST /api/admin/empresa/facturacion-sin/cafc': () => json({ data: {} }, 201),
      },
      ['empresa.configurar'],
    );
    expect(await screen.findByText('La empresa no tiene talonarios CAFC cargados.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Agregar talonario CAFC' }));
    await userEvent.type(screen.getByLabelText(/^Código CAFC/), '101BBC9CEC2E');
    await userEvent.selectOptions(screen.getByLabelText('Sucursal'), '3');
    await userEvent.type(screen.getByLabelText('Hasta el número'), '50');
    await userEvent.click(screen.getByRole('button', { name: 'Guardar talonario' }));
    await waitFor(() =>
      expect(llamada(ll, 'POST /api/admin/empresa/facturacion-sin/cafc')).toEqual({ codigo: '101BBC9CEC2E', descripcion: null, sucursal_id: 3, numero_desde: 1, numero_hasta: 50 }),
    );
  });
});
