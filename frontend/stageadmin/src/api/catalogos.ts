import { useQuery } from '@tanstack/react-query';
import { useSesion } from '@/auth/sesion';
import { api, datos } from './cliente';

export type Ciudad = { id: number; codigo: string; nombre: string; departamento: string };
export type SucursalBreve = { id: number; abreviatura: string; nombre: string; tipo: string; activa: boolean };

export type TipoCarga = { codigo: string; descripcion: string; restringida: boolean; prohibida_aerea: boolean };
export type TipoCliente = { id: number; codigo: string; descripcion: string };
export type Catalogos = { ambitos: string[]; metodos_tarifario: string[]; tipos_carga: TipoCarga[]; tipos_cliente: TipoCliente[]; ciudades: Ciudad[] };

/** Catálogos de los formularios (ciudades, tipos de carga y de cliente). */
export function useCatalogos() {
  return useQuery({
    queryKey: ['catalogos'],
    queryFn: async () => (await datos(api.GET('/admin/catalogos'))).data as unknown as Catalogos,
    staleTime: 10 * 60_000,
  });
}

/** Ciudades del catálogo (para elegir la de una sucursal). */
export function useCiudades() {
  const q = useCatalogos();
  return { ...q, data: q.data?.ciudades };
}

/** Sucursales para los selectores (todas, activas primero). */
export function useSucursales(habilitado = true) {
  return useQuery({
    queryKey: ['sucursales'],
    enabled: habilitado,
    queryFn: async () => (await datos(api.GET('/admin/sucursales'))).data as unknown as Sucursal[],
  });
}

/**
 * Sucursales para elegir en un formulario: todas las activas si puede configurar la empresa (la
 * lista completa pide `empresa.configurar`); si no, las suyas (`/api/me`).
 */
export function useSucursalesParaElegir(): { id: number; abreviatura: string; nombre: string }[] {
  const { perfil, puede } = useSesion();
  const todas = useSucursales(puede('empresa.configurar'));
  if (puede('empresa.configurar')) return (todas.data ?? []).filter((s) => s.activa);
  return (perfil?.sucursales ?? []) as unknown as { id: number; abreviatura: string; nombre: string }[];
}

export type Sucursal = SucursalBreve & {
  ciudad: { id: number; nombre: string } | null;
  direccion: string;
  telefono: string | null;
  email: string | null;
  lat: number | null;
  lng: number | null;
  es_hub_transito: boolean;
  modo_operacion: 'COMPLETO' | 'SIMPLIFICADO' | string;
  horarios: { dia_semana: number; desde: string; hasta: string }[];
  horario_hoy: string | null;
  usuarios_count: number;
};

export type RolBreve = { id: number; codigo: string; nombre: string; descripcion: string | null; es_sistema: boolean; editable: boolean; permisos: string[]; usuarios: number };

/** Roles del personal (para asignar en Usuarios y editar en la matriz). */
export function useRoles(habilitado = true) {
  return useQuery({
    queryKey: ['roles'],
    enabled: habilitado,
    queryFn: async () => (await datos(api.GET('/admin/roles'))).data as unknown as RolBreve[],
  });
}

export type PersonaBreve = { id: number; nombre: string; role: string; codigo_interno: string | null; estado_personal: string };

/** Mensajeros activos, para asignarles vehículo o equipos (pide `usuario.gestionar`). */
export function useMensajeros(habilitado = true) {
  return useQuery({
    queryKey: ['personal', 'mensajeros'],
    enabled: habilitado,
    queryFn: async () => (await datos(api.GET('/admin/personal', { params: { query: { role: 'mensajero' } as never } }))).data as unknown as PersonaBreve[],
    select: (l) => l.filter((p) => p.estado_personal !== 'BAJA'),
    staleTime: 60_000,
  });
}

export type ZonaBreve = { id: number; codigo: string; nombre: string; sucursal: { id: number; abreviatura: string } };

export function useZonasReparto() {
  return useQuery({
    queryKey: ['zonas-reparto'],
    queryFn: async () => (await datos(api.GET('/admin/zonas'))).data as unknown as ZonaBreve[],
  });
}

export type ServicioBreve = { id: number; codigo: string; nombre: string; ambito: string; activo: boolean };

/** Servicios (para tarifarios y filtros). */
export function useServicios(habilitado = true) {
  return useQuery({
    queryKey: ['servicios', {}],
    enabled: habilitado,
    queryFn: async () => (await datos(api.GET('/admin/servicios'))).data as unknown as ServicioBreve[],
  });
}

export type TarifarioBreve = { id: number; nombre: string; servicio: { id: number; codigo: string; nombre: string } | null; activo: boolean; vigente: boolean };

/** Tarifarios (para la tarifa especial de un cliente; pide `tarifa.editar`). */
export function useTarifarios(habilitado = true) {
  return useQuery({
    queryKey: ['tarifarios', {}],
    enabled: habilitado,
    queryFn: async () => (await datos(api.GET('/admin/tarifarios'))).data as unknown as TarifarioBreve[],
  });
}

export type UsuarioBreve = { id: number; name: string; role: string };

/** Usuarios activos del personal (para asignar responsables; pide `usuario.gestionar`). */
export function useUsuariosActivos(habilitado = true) {
  return useQuery({
    queryKey: ['usuarios', 'activos'],
    enabled: habilitado,
    queryFn: async () => (await datos(api.GET('/admin/usuarios', { params: { query: { activo: '1' } as never } }))).data as unknown as UsuarioBreve[],
    staleTime: 60_000,
  });
}

/** Estados de tracking (catálogo fijo del sistema). */
export const ESTADOS_TRACKING: { codigo: string; nombre: string }[] = [
  { codigo: 'REC', nombre: 'Recogido' },
  { codigo: 'ALO', nombre: 'Almacén origen' },
  { codigo: 'CON', nombre: 'Consolidado' },
  { codigo: 'DES', nombre: 'Despachado' },
  { codigo: 'VUE', nombre: 'En vuelo / troncal' },
  { codigo: 'HUB', nombre: 'En hub' },
  { codigo: 'ARR', nombre: 'Arribado a destino' },
  { codigo: 'ALD', nombre: 'Almacén destino' },
  { codigo: 'RUT', nombre: 'En ruta de entrega' },
  { codigo: 'NEN', nombre: 'Intento fallido' },
  { codigo: 'CUS', nombre: 'En custodia' },
  { codigo: 'DEV', nombre: 'En devolución' },
  { codigo: 'ENT', nombre: 'Entregado' },
  { codigo: 'ANU', nombre: 'Anulado' },
];
