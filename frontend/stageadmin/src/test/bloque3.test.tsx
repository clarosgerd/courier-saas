import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, montarLogueado, perfil } from './utiles';

afterEach(() => vi.unstubAllGlobals());

const roles = [
  { id: 1, codigo: 'admin', nombre: 'Administrador', descripcion: null, es_sistema: true, editable: false, permisos: ['guia.ver', 'caja.gestionar'], usuarios: 1 },
  { id: 2, codigo: 'mensajero', nombre: 'Mensajero', descripcion: null, es_sistema: true, editable: true, permisos: ['guia.ver'], usuarios: 3 },
  { id: 3, codigo: 'cajero', nombre: 'Cajero', descripcion: null, es_sistema: true, editable: true, permisos: ['caja.gestionar'], usuarios: 1 },
];
const catalogo = [{ modulo: 'LOG', nombre: 'Operación', permisos: [{ codigo: 'guia.ver', descripcion: 'Ver guías' }, { codigo: 'caja.gestionar', descripcion: 'Caja' }] }];
const sucursales = [{ id: 3, abreviatura: 'LPZ', nombre: 'La Paz Central', tipo: 'OFICINA', activa: true }];
const permisos = ['usuario.gestionar', 'flota.gestionar', 'activos.gestionar'];

describe('ADM-04 Usuarios y roles', () => {
  it('invita un usuario con un rol adicional por sucursal y muestra la contraseña temporal', async () => {
    const llamadas = montarLogueado(
      '/usuarios',
      {
        'GET /api/admin/usuarios': () => json({ data: [], meta: { total: 0 } }),
        'GET /api/admin/roles': () => json({ data: roles }),
        'GET /api/admin/sucursales': () => json({ data: sucursales }),
        'POST /api/admin/usuarios': () => json({ data: { id: 9, name: 'Ana Quispe', email: 'ana@demo.test', roles_adicionales: [], sucursales: [], password_temporal: 'Kx7-pq92', correo_enviado: true } }, 201),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('button', { name: /Invitar usuario/ }));
    await userEvent.type(screen.getByLabelText('Nombre *'), 'Ana Quispe');
    await userEvent.type(screen.getByLabelText('Correo *'), 'ana@demo.test');
    await waitFor(() => expect(screen.getAllByRole('option', { name: 'Mensajero' }).length).toBeGreaterThan(0));
    await userEvent.selectOptions(screen.getByLabelText('Rol principal *'), 'mensajero');
    await userEvent.click(screen.getByRole('button', { name: 'Agregar rol' }));
    await userEvent.selectOptions(screen.getByLabelText('Rol adicional 1'), 'cajero');
    await userEvent.selectOptions(screen.getByLabelText('En'), '3');
    await userEvent.click(screen.getByRole('button', { name: 'Invitar' }));

    expect(await screen.findByText('Kx7-pq92')).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/admin/usuarios')?.cuerpo).toMatchObject({
      name: 'Ana Quispe',
      role: 'mensajero',
      phone: null,
      roles_adicionales: [{ codigo: 'cajero', sucursal_id: 3 }],
    });
  });

  it('un admin edita la matriz de un rol y manda la lista completa de permisos', async () => {
    const llamadas = montarLogueado(
      '/usuarios',
      {
        'GET /api/admin/usuarios': () => json({ data: [], meta: { total: 0 } }),
        'GET /api/admin/roles': () => json({ data: roles }),
        'GET /api/admin/permisos': () => json({ data: catalogo }),
        'PATCH /api/admin/roles/2': () => json({ data: roles[1] }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: /Roles y permisos/ }));
    await userEvent.click(await screen.findByRole('button', { name: /^Mensajero/ }));
    await userEvent.click(screen.getByRole('checkbox', { name: 'caja.gestionar' }));
    await userEvent.click(screen.getAllByRole('button', { name: 'Guardar' })[0]);

    await waitFor(() => expect(llamadas.some((l) => l.clave === 'PATCH /api/admin/roles/2')).toBe(true));
    expect((llamadas.find((l) => l.clave === 'PATCH /api/admin/roles/2')!.cuerpo as { permisos: string[] }).permisos.sort()).toEqual(['caja.gestionar', 'guia.ver']);
  });

  it('quien no es admin ve la matriz sin poder tocarla', async () => {
    montarLogueado(
      '/usuarios',
      {
        'GET /api/me': () => json(perfil(permisos, { role: 'jefe_operaciones', roles: ['jefe_operaciones'] })),
        'GET /api/admin/usuarios': () => json({ data: [], meta: { total: 0 } }),
        'GET /api/admin/roles': () => json({ data: roles }),
        'GET /api/admin/permisos': () => json({ data: catalogo }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: /Roles y permisos/ }));
    await userEvent.click(await screen.findByRole('button', { name: /^Mensajero/ }));
    expect(screen.getByText('Solo un administrador puede cambiar los permisos de los roles.')).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: 'guia.ver' })).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'Nuevo' })).not.toBeInTheDocument();
  });

  it('revocar un celular pide el motivo', async () => {
    const llamadas = montarLogueado(
      '/usuarios',
      {
        'GET /api/admin/usuarios': () => json({ data: [], meta: { total: 0 } }),
        'GET /api/admin/roles': () => json({ data: roles }),
        'GET /api/admin/dispositivos': () =>
          json({
            data: [{ id: 5, identificador: 'CEL-JUAN', modelo: 'Galaxy A15', plataforma: 'ANDROID', version_app: null, estado: 'ACTIVO', usuario: { id: 2, nombre: 'Juan Mamani', rol: 'mensajero' }, registrado_en: null, aprobado: null, revocado: null, ultima_sincronizacion_en: null, horas_sin_sincronizar: 3 }],
            meta: { pendientes: 0, exigir_dispositivo: true },
          }),
        'POST /api/admin/dispositivos/5/revocar': () => json({ data: { sesiones_cerradas: 1 } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByRole('tab', { name: /Dispositivos/ }));
    await userEvent.click(await screen.findByRole('button', { name: 'Revocar' }));
    const dialogo = screen.getByRole('dialog', { name: /Revocar Galaxy A15/ });
    const boton = within(dialogo).getByRole('button', { name: 'Revocar' });
    expect(boton).toBeDisabled();
    await userEvent.type(within(dialogo).getByLabelText('Motivo *'), 'Celular perdido');
    await userEvent.click(boton);
    expect(await screen.findByText('Celular revocado · 1 sesión(es) cerrada(s)')).toBeInTheDocument();
    expect(llamadas.find((l) => l.clave === 'POST /api/admin/dispositivos/5/revocar')?.cuerpo).toEqual({ motivo: 'Celular perdido' });
  });
});

const vehiculo = {
  id: 7, placa: '2345-KLM', tipo_transporte: { codigo: 'MOTO', descripcion: 'Motocicleta' }, descripcion: null, marca: null, modelo: null, anio: null,
  sucursal: { id: 3, abreviatura: 'LPZ', nombre: 'La Paz Central' }, es_propio: true, capacidad_kg: 40, caja_largo_cm: null, caja_ancho_cm: null, caja_alto_cm: null,
  capacidad_m3: 0.12, mensajero: null, km_actual: 1200, proximo_mantenimiento: null, estado: 'OPERATIVO', estado_motivo: null, activo: true,
};

describe('ADM-06 Flota', () => {
  const base = {
    'GET /api/admin/vehiculos': () => json({ data: [vehiculo], meta: { tipos_transporte: [{ codigo: 'MOTO', descripcion: 'Motocicleta', ambito: 'URBANO' }] } }),
    'GET /api/admin/flota/alertas': () => json({ data: [{ tipo: 'DOCUMENTO', nivel: 'ALTA', vehiculo: { id: 7, placa: '2345-KLM' }, detalle: 'SOAT vencido hace 3 día(s)' }], meta: { por_nivel: { ALTA: 1 } } }),
    'GET /api/admin/sucursales': () => json({ data: sucursales }),
  };

  it('calcula el volumen con las medidas de la caja al crear un vehículo', async () => {
    const llamadas = montarLogueado('/flota', { ...base, 'POST /api/admin/vehiculos': () => json({ data: { ...vehiculo, id: 8 } }, 201), 'GET /api/admin/vehiculos/8': () => json({ data: { ...vehiculo, id: 8, alertas: [] } }) }, permisos);
    expect(await screen.findByText('SOAT vencido hace 3 día(s)')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /Nuevo vehículo/ }));
    await userEvent.type(screen.getByLabelText('Placa *'), '1234-abc');
    await userEvent.selectOptions(screen.getByLabelText('Tipo *'), 'MOTO');
    await waitFor(() => expect(screen.getAllByRole('option', { name: 'LPZ · La Paz Central' }).length).toBeGreaterThan(0));
    await userEvent.selectOptions(screen.getByLabelText('Sucursal *'), '3');
    await userEvent.type(screen.getByLabelText('Peso máximo (kg) *'), '40');
    await userEvent.type(screen.getByLabelText('Largo útil (cm)'), '50');
    await userEvent.type(screen.getByLabelText('Ancho útil (cm)'), '40');
    await userEvent.type(screen.getByLabelText('Alto útil (cm)'), '45');
    expect(screen.getByText('0,09 m³')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /Crear vehículo/ }));

    await waitFor(() => expect(llamadas.some((l) => l.clave === 'POST /api/admin/vehiculos')).toBe(true));
    expect(llamadas.find((l) => l.clave === 'POST /api/admin/vehiculos')?.cuerpo).toMatchObject({ placa: '1234-abc', tipo_transporte: 'MOTO', sucursal_id: 3, capacidad_kg: 40, capacidad_m3: 0.09, caja_largo_cm: 50 });
  });

  it('si el mensajero ya tiene otro vehículo, ofrece cerrar la asignación anterior', async () => {
    let intento = 0;
    const llamadas = montarLogueado(
      '/flota',
      {
        ...base,
        'GET /api/admin/vehiculos/7': () => json({ data: { ...vehiculo, alertas: [], asignaciones: [], documentos: [], inspecciones: [] } }),
        'GET /api/admin/personal': () => json({ data: [{ id: 2, nombre: 'Juan Mamani', role: 'mensajero', codigo_interno: null, estado_personal: 'ACTIVO' }], meta: {} }),
        'POST /api/admin/vehiculos/7/asignaciones': () =>
          ++intento === 1 ? json({ message: 'x', errors: { user_id: ['Juan Mamani ya tiene asignado el vehículo 3456-PQR. Confirmá.'] } }, 422) : json({ data: vehiculo }, 201),
      },
      permisos,
    );
    await userEvent.click(await screen.findByText('2345-KLM', { selector: 'b' }));
    await userEvent.click(await screen.findByRole('tab', { name: 'Asignación' }));
    await waitFor(() => expect(screen.getByRole('option', { name: 'Juan Mamani' })).toBeInTheDocument());
    await userEvent.selectOptions(screen.getByLabelText('Mensajero *'), '2');
    await userEvent.click(screen.getByRole('button', { name: /^Asignar$/ }));
    await userEvent.click(await screen.findByLabelText('Cerrar la asignación anterior del mensajero'));
    await userEvent.click(screen.getByRole('button', { name: /^Asignar$/ }));

    await waitFor(() => expect(llamadas.filter((l) => l.clave === 'POST /api/admin/vehiculos/7/asignaciones')).toHaveLength(2));
    expect(llamadas.filter((l) => l.clave === 'POST /api/admin/vehiculos/7/asignaciones')[1].cuerpo).toMatchObject({ user_id: 2, cerrar_anterior: true, hasta: null });
  });
});

describe('ADM-28 Activos', () => {
  it('las acciones dependen del estado y la pérdida exige qué pasó', async () => {
    const activo = { id: 4, tipo: 'IMPRESORA', tipo_nombre: 'Impresora', marca: 'Zebra', modelo: 'ZQ220', serie: 'XX-1', estado: 'ASIGNADO', asignado_a: { id: 2, nombre: 'Juan Mamani' }, sucursal: null, es_repuesto: false };
    const llamadas = montarLogueado(
      '/activos',
      {
        'GET /api/admin/activos/solicitudes': () => json({ data: [] }),
        'GET /api/admin/sucursales': () => json({ data: sucursales }),
        'GET /api/admin/activos': () => json({ data: [activo] }),
        'GET /api/admin/activos/4': () => json({ data: { ...activo, costo: null, comprado_en: null, notas: null, historial: [{ tipo: 'ASIGNACION', fecha: '2026-12-01 10:00', mensajero: 'Juan Mamani', registrado_por: 'Admin', observacion: null }] } }),
        'POST /api/admin/activos/4/perdida': () => json({ data: { ...activo, estado: 'PERDIDO' } }),
      },
      permisos,
    );
    await userEvent.click(await screen.findByText('XX-1'));
    await screen.findByText('Historial');
    expect(screen.queryByRole('button', { name: /Asignar a un mensajero/ })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Recibir devolución/ })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /Registrar pérdida/ }));
    const dialogo = screen.getByRole('dialog', { name: 'Registrar pérdida' });
    await userEvent.type(within(dialogo).getByLabelText('Qué pasó *'), 'Se la robaron en la ruta');
    await userEvent.click(within(dialogo).getByRole('button', { name: 'Registrar pérdida' }));
    await waitFor(() => expect(llamadas.find((l) => l.clave === 'POST /api/admin/activos/4/perdida')?.cuerpo).toEqual({ observacion: 'Se la robaron en la ruta' }));
  });
});
