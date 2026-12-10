import { textoDireccion, useCatalogos, useDirecciones } from '@/api/catalogos';
import { Selector } from '@comun/ui/campos';

/** Origen de la carga como valor de un selector: `d:{id}` (dirección de recojo) o `s:{id}` (sucursal). */
export const origenValor = (o: { direccion_recojo_id: number | string | null; sucursal_origen_id: number | string | null }) =>
  o.sucursal_origen_id ? `s:${o.sucursal_origen_id}` : o.direccion_recojo_id ? `d:${o.direccion_recojo_id}` : '';
export const origenCuerpo = (v: string) =>
  v.startsWith('s:') ? { sucursal_origen_id: Number(v.slice(2)), direccion_recojo_id: null } : { direccion_recojo_id: v ? Number(v.slice(2)) : null, sucursal_origen_id: null };

/** Selectores de origen (mis direcciones de recojo o una sucursal) y del servicio por defecto. */
export function OrigenYServicio({
  origen,
  servicio,
  onOrigen,
  onServicio,
  errores = {},
  deshabilitado,
}: {
  origen: string;
  servicio: string;
  onOrigen: (v: string) => void;
  onServicio: (v: string) => void;
  errores?: Record<string, string>;
  deshabilitado?: boolean;
}) {
  const catalogos = useCatalogos();
  const direcciones = useDirecciones(true);
  const opciones = [
    ...(direcciones.data ?? []).map((d) => ({ valor: `d:${d.id}`, texto: `Recojo en ${d.alias || textoDireccion(d)}` })),
    ...(catalogos.data?.sucursales ?? []).map((s) => ({ valor: `s:${s.id}`, texto: `Los dejo en la sucursal ${s.nombre}` })),
  ];
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      <Selector
        etiqueta="¿Cómo nos llegan los paquetes?"
        name="origen"
        value={origen}
        onChange={(e) => onOrigen(e.target.value)}
        opciones={opciones}
        vacio="Mi dirección de recojo predeterminada"
        error={errores.direccion_recojo_id ?? errores.sucursal_origen_id}
        disabled={deshabilitado}
      />
      <Selector
        etiqueta="Servicio por defecto"
        name="servicio"
        value={servicio}
        onChange={(e) => onServicio(e.target.value)}
        opciones={(catalogos.data?.servicios ?? []).map((s) => ({ valor: String(s.id), texto: s.nombre }))}
        vacio="El que diga cada fila"
        error={errores.servicio_id}
        disabled={deshabilitado}
      />
    </div>
  );
}
