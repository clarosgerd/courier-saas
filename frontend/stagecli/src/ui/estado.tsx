import { Insignia } from '@comun/ui/Tabla';

/** Tono de la insignia según el estado de la guía (códigos de `estado_guia`). */
const TONO: Record<string, 'verde' | 'gris' | 'rojo' | 'amarillo' | 'azul' | 'marca'> = {
  PRE: 'amarillo',
  RUT: 'marca',
  ENT: 'verde',
  NEN: 'rojo',
  DEV: 'gris',
  ANU: 'gris',
};

export function EstadoGuia({ estado, incidencia = false }: { estado: { codigo: string; nombre: string }; incidencia?: boolean }) {
  return <Insignia tono={incidencia ? 'rojo' : (TONO[estado.codigo] ?? 'azul')}>{estado.nombre}</Insignia>;
}
