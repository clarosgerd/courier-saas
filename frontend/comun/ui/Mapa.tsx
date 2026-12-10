import { useEffect, useRef } from 'react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

/** Centro por defecto: Bolivia. */
const BOLIVIA: L.LatLngTuple = [-16.5, -64.7];

function crearMapa(el: HTMLElement, centro: L.LatLngTuple = BOLIVIA, zoom = 5) {
  const mapa = L.map(el, { scrollWheelZoom: true }).setView(centro, zoom);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(mapa);
  // Dentro de un diálogo el contenedor cambia de tamaño al abrirse: sin esto Leaflet pinta a medias.
  if (typeof ResizeObserver !== 'undefined') {
    const obs = new ResizeObserver(() => mapa.invalidateSize());
    obs.observe(el);
    mapa.on('unload', () => obs.disconnect());
  }
  return mapa;
}

const icono = () =>
  L.divIcon({
    className: '',
    html: '<span style="display:block;width:18px;height:18px;border-radius:50%;background:var(--brand-primary);border:3px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4)"></span>',
    iconSize: [18, 18],
    iconAnchor: [9, 9],
  });

/** Un punto: click en el mapa lo mueve (ubicación de una sucursal). */
export function MapaPunto({ lat, lng, onCambiar, alto = 'h-64' }: { lat: number | null; lng: number | null; onCambiar?: (lat: number, lng: number) => void; alto?: string }) {
  const el = useRef<HTMLDivElement>(null);
  const mapa = useRef<L.Map | null>(null);
  const marcador = useRef<L.Marker | null>(null);
  const cb = useRef(onCambiar);
  useEffect(() => {
    cb.current = onCambiar;
  });

  useEffect(() => {
    if (!el.current) return;
    const m = crearMapa(el.current, lat != null && lng != null ? [lat, lng] : BOLIVIA, lat != null ? 15 : 5);
    m.on('click', (e: L.LeafletMouseEvent) => cb.current?.(Number(e.latlng.lat.toFixed(6)), Number(e.latlng.lng.toFixed(6))));
    mapa.current = m;
    return () => {
      m.remove();
      mapa.current = null;
      marcador.current = null;
    };
    // El mapa se crea una vez; el punto se actualiza en el efecto de abajo.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    const m = mapa.current;
    if (!m) return;
    if (lat == null || lng == null) {
      marcador.current?.remove();
      marcador.current = null;
      return;
    }
    if (marcador.current) marcador.current.setLatLng([lat, lng]);
    else marcador.current = L.marker([lat, lng], { icon: icono() }).addTo(m);
  }, [lat, lng]);

  return <div ref={el} className={`${alto} w-full overflow-hidden rounded-marca border border-borde`} />;
}

export type Poligono = { id: string | number; nombre: string; anillo: [number, number][]; resaltado?: boolean };

/** Anillo exterior [lng, lat] de un GeoJSON Polygon/MultiPolygon. */
export function anilloDe(area: unknown): [number, number][] {
  const a = area as { type?: string; coordinates?: unknown } | null;
  if (!a?.coordinates) return [];
  if (a.type === 'MultiPolygon') return ((a.coordinates as number[][][][])[0]?.[0] ?? []) as [number, number][];
  if (a.type === 'Polygon') return ((a.coordinates as number[][][])[0] ?? []) as [number, number][];
  return [];
}

/**
 * Zonas de reparto: muestra los polígonos y, con `editando`, cada click agrega un vértice al
 * polígono que se está dibujando (`dibujo`, en [lng, lat] como GeoJSON).
 */
export function MapaZonas({
  zonas,
  dibujo,
  onDibujo,
  editando,
  onElegir,
  alto = 'h-[520px]',
}: {
  zonas: Poligono[];
  dibujo?: [number, number][];
  onDibujo?: (anillo: [number, number][]) => void;
  editando?: boolean;
  onElegir?: (id: Poligono['id']) => void;
  alto?: string;
}) {
  const el = useRef<HTMLDivElement>(null);
  const mapa = useRef<L.Map | null>(null);
  const capa = useRef<L.LayerGroup | null>(null);
  const estado = useRef({ editando, dibujo, onDibujo, onElegir });
  useEffect(() => {
    estado.current = { editando, dibujo, onDibujo, onElegir };
  });
  const encuadrado = useRef(false);

  useEffect(() => {
    if (!el.current) return;
    const m = crearMapa(el.current);
    capa.current = L.layerGroup().addTo(m);
    m.on('click', (e: L.LeafletMouseEvent) => {
      const s = estado.current;
      if (s.editando && s.onDibujo) s.onDibujo([...(s.dibujo ?? []), [Number(e.latlng.lng.toFixed(6)), Number(e.latlng.lat.toFixed(6))]]);
    });
    mapa.current = m;
    return () => {
      m.remove();
      mapa.current = null;
    };
  }, []);

  useEffect(() => {
    const m = mapa.current;
    const g = capa.current;
    if (!m || !g) return;
    g.clearLayers();
    const limites = L.latLngBounds([]);
    zonas.forEach((z) => {
      if (z.anillo.length < 3) return;
      const pts = z.anillo.map(([x, y]) => [y, x] as L.LatLngTuple);
      const p = L.polygon(pts, {
        color: z.resaltado ? '#f28c28' : getComputedStyle(document.documentElement).getPropertyValue('--brand-primary') || '#0f4c81',
        weight: z.resaltado ? 3 : 2,
        fillOpacity: 0.15,
      })
        .bindTooltip(z.nombre, { sticky: true })
        .on('click', (e) => {
          if (estado.current.editando) return;
          L.DomEvent.stopPropagation(e);
          estado.current.onElegir?.(z.id);
        });
      p.addTo(g);
      limites.extend(p.getBounds());
    });
    if (dibujo?.length) {
      const pts = dibujo.map(([x, y]) => [y, x] as L.LatLngTuple);
      (dibujo.length >= 3 ? L.polygon(pts, { color: '#f28c28', dashArray: '6 4', fillOpacity: 0.2 }) : L.polyline(pts, { color: '#f28c28', dashArray: '6 4' })).addTo(g);
      pts.forEach((pt) => L.circleMarker(pt, { radius: 4, color: '#f28c28', fillOpacity: 1 }).addTo(g));
    }
    if (!encuadrado.current && limites.isValid()) {
      m.fitBounds(limites.pad(0.2));
      encuadrado.current = true;
    }
  }, [zonas, dibujo]);

  return <div ref={el} className={`${alto} w-full overflow-hidden rounded-marca border border-borde ${editando ? 'cursor-crosshair' : ''}`} />;
}
