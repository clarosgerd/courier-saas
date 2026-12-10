import { useQuery } from '@tanstack/react-query';
import { api, datos } from './cliente';
import type { paths } from './schema';

type Catalogos = paths['/cli/catalogos']['get']['responses']['200']['content']['application/json']['data'];
export type Ciudad = { id: number; codigo: string; nombre: string; departamento: string | null };
export type Sucursal = Catalogos['sucursales'][number];
export type Servicio = Catalogos['servicios'][number];
export type TipoEmbalaje = Catalogos['tipos_embalaje'][number];
export type Direccion = paths['/cli/direcciones']['get']['responses']['200']['content']['application/json']['data'][number];
export type Destinatario = paths['/cli/destinatarios']['get']['responses']['200']['content']['application/json']['data'][number];

/** Ciudades, sucursales, embalajes, servicios y seguros (CLI-00): cambian poco. */
export function useCatalogos() {
  return useQuery({
    queryKey: ['catalogos'],
    queryFn: async () => {
      const d = (await datos(api.GET('/cli/catalogos'))).data;
      return { ...d, ciudades: d.ciudades as unknown as Ciudad[] };
    },
    staleTime: 10 * 60_000,
  });
}

/** Mis direcciones (solo las que sirven para recojo con `recojo`). */
export function useDirecciones(recojo = false) {
  return useQuery({
    queryKey: ['direcciones', { recojo }],
    queryFn: async () => (await datos(api.GET('/cli/direcciones', { params: { query: recojo ? { recojo: 1 } : {} } as never }))).data as Direccion[],
  });
}

/** "Bolivia · Calle 123, Zona" para mostrar una dirección en una línea. */
export const textoDireccion = (d: Pick<Direccion, 'calle' | 'numero' | 'zona_barrio' | 'ciudad'>) =>
  [[d.calle, d.numero].filter(Boolean).join(' '), d.zona_barrio, d.ciudad?.nombre].filter(Boolean).join(', ');
