import { useEffect, useState } from 'react';
import { api, datos } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import { Boton, Campo, Icono } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { MapaPunto } from '@comun/ui/Mapa';

/** Los campos de una dirección de la libreta (`LibretaCliente::reglas`). */
export type DireccionNueva = {
  alias: string;
  ciudad_id: string;
  calle: string;
  numero: string;
  piso_depto: string;
  zona_barrio: string;
  referencia: string;
  lat: number | null;
  lng: number | null;
};

export const DIRECCION_VACIA: DireccionNueva = { alias: '', ciudad_id: '', calle: '', numero: '', piso_depto: '', zona_barrio: '', referencia: '', lat: null, lng: null };

/** El cuerpo para la API (los vacíos no se mandan). */
export const cuerpoDireccion = (d: DireccionNueva) => ({
  ...Object.fromEntries(Object.entries(d).filter(([, v]) => v !== '' && v !== null)),
  ciudad_id: d.ciudad_id ? Number(d.ciudad_id) : undefined,
});

type Zona = { cobertura: boolean; zona: { codigo: string; nombre: string; es_extendida: boolean } | null };

/**
 * Dirección con su punto en el mapa: un click en el mapa (o "Usar mi ubicación") lo marca y se ve la
 * zona de reparto que le toca. `errores` usa las claves de la API sin prefijo (`calle`, `lat`…).
 */
export function FormDireccion({
  valor,
  onChange,
  errores = {},
  conAlias = false,
}: {
  valor: DireccionNueva;
  onChange: (d: DireccionNueva) => void;
  errores?: Record<string, string>;
  conAlias?: boolean;
}) {
  const catalogos = useCatalogos();
  const [zona, setZona] = useState<Zona | null>(null);
  const [ubicando, setUbicando] = useState(false);
  const cambiar = (k: keyof DireccionNueva) => (e: { target: { value: string } }) => onChange({ ...valor, [k]: e.target.value });
  const punto = (lat: number, lng: number) => onChange({ ...valor, lat, lng });

  useEffect(() => {
    if (valor.lat == null || valor.lng == null) return;
    let vigente = true;
    datos(api.GET('/cli/zonas/ubicar', { params: { query: { lat: valor.lat, lng: valor.lng } } as never }))
      .then((r) => vigente && setZona((r as { data: Zona }).data))
      .catch(() => vigente && setZona(null));
    return () => {
      vigente = false;
    };
  }, [valor.lat, valor.lng]);

  const miUbicacion = () => {
    if (!navigator.geolocation) return;
    setUbicando(true);
    navigator.geolocation.getCurrentPosition(
      (p) => {
        setUbicando(false);
        punto(Number(p.coords.latitude.toFixed(6)), Number(p.coords.longitude.toFixed(6)));
      },
      () => setUbicando(false),
      { enableHighAccuracy: true, timeout: 10_000 },
    );
  };

  return (
    <div className="space-y-3">
      {conAlias && <Campo etiqueta="Nombre de la dirección" name="alias" value={valor.alias} onChange={cambiar('alias')} error={errores.alias} placeholder="Casa, oficina, almacén…" />}
      <Selector
        etiqueta="Ciudad"
        name="ciudad_id"
        value={valor.ciudad_id}
        onChange={cambiar('ciudad_id')}
        error={errores.ciudad_id}
        vacio="Elige la ciudad"
        opciones={(catalogos.data?.ciudades ?? []).map((c) => ({ valor: c.id, texto: c.nombre }))}
      />
      <div className="grid grid-cols-[1fr_6rem] gap-3">
        <Campo etiqueta="Calle o avenida" name="calle" value={valor.calle} onChange={cambiar('calle')} error={errores.calle} />
        <Campo etiqueta="Número" name="numero" value={valor.numero} onChange={cambiar('numero')} error={errores.numero} />
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        <Campo etiqueta="Zona o barrio" name="zona_barrio" value={valor.zona_barrio} onChange={cambiar('zona_barrio')} error={errores.zona_barrio} />
        <Campo etiqueta="Piso / depto." name="piso_depto" value={valor.piso_depto} onChange={cambiar('piso_depto')} error={errores.piso_depto} />
      </div>
      <Campo etiqueta="Referencia" name="referencia" value={valor.referencia} onChange={cambiar('referencia')} error={errores.referencia} placeholder="Puerta verde, frente a la plaza…" />
      <div className="space-y-2">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <span className="text-sm font-medium">Punto en el mapa</span>
          <Boton type="button" variante="secundario" icono="my_location" cargando={ubicando} onClick={miUbicacion}>
            Usar mi ubicación
          </Boton>
        </div>
        <MapaPunto lat={valor.lat} lng={valor.lng} onCambiar={punto} />
        {(errores.lat || errores.lng) && <span className="text-xs text-peligro">{errores.lat ?? errores.lng}</span>}
        {valor.lat != null && zona && (
          <p className={`flex items-center gap-1 text-sm ${zona.cobertura ? 'text-tenue' : 'text-peligro'}`}>
            <Icono nombre={zona.cobertura ? 'location_on' : 'wrong_location'} />
            {zona.zona ? `Zona ${zona.zona.codigo} – ${zona.zona.nombre}${zona.zona.es_extendida ? ' (zona extendida, con recargo)' : ''}` : 'No llegamos a esa zona todavía'}
          </p>
        )}
        {valor.lat == null && <p className="text-xs text-tenue">Toca el mapa donde se entrega para ubicarlo.</p>}
      </div>
    </div>
  );
}
