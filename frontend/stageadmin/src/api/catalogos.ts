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
