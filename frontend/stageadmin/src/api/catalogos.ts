import { useQuery } from '@tanstack/react-query';
import { api, datos } from './cliente';

export type Ciudad = { id: number; codigo: string; nombre: string; departamento: string };
export type SucursalBreve = { id: number; abreviatura: string; nombre: string; tipo: string; activa: boolean };

/** Ciudades del catálogo (para elegir la de una sucursal). */
export function useCiudades() {
  return useQuery({
    queryKey: ['catalogos'],
    queryFn: async () => (await datos(api.GET('/admin/catalogos'))).data as unknown as { ciudades: Ciudad[] },
    staleTime: 10 * 60_000,
    select: (d) => d.ciudades,
  });
}

/** Sucursales para los selectores (todas, activas primero). */
export function useSucursales() {
  return useQuery({
    queryKey: ['sucursales'],
    queryFn: async () => (await datos(api.GET('/admin/sucursales'))).data as unknown as Sucursal[],
  });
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
export function useRoles() {
  return useQuery({
    queryKey: ['roles'],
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
