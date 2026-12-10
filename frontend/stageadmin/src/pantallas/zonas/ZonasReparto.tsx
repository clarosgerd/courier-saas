import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { anilloDe, MapaZonas } from '@comun/ui/Mapa';
import { Encabezado } from '@/ui/Shell';
import { Insignia } from '@comun/ui/Tabla';

type Zona = { id: number; codigo: string; nombre: string; sucursal: { id: number; abreviatura: string; nombre: string }; es_extendida: boolean; activa: boolean; km2: number | null; direcciones: number; area: unknown };
type Edicion = { id?: number; codigo: string; nombre: string; sucursal_id: string; es_extendida: boolean; activa: boolean; anillo: [number, number][] };

/** Zonas de reparto: polígonos en el mapa que asignan cada dirección a una sucursal. */
export function ZonasReparto() {
  const q = useQuery({ queryKey: ['zonas-reparto'], queryFn: async () => (await datos(api.GET('/admin/zonas'))).data as unknown as Zona[] });
  const sucursales = useSucursales();
  const [ed, setEd] = useState<Edicion | null>(null);
  const [dibujando, setDibujando] = useState(false);

  const g = useGuardar(
    (e: Edicion) => {
      const anillo = e.anillo.length >= 3 ? [...e.anillo, e.anillo[0]] : [];
      const body = { codigo: e.codigo, nombre: e.nombre, sucursal_id: Number(e.sucursal_id), es_extendida: e.es_extendida, activa: e.activa, ...(anillo.length ? { area: { type: 'Polygon', coordinates: [anillo] } } : {}) };
      return e.id ? datos(api.PATCH('/admin/zonas/{zona}', { params: { path: { zona: e.id } as never }, body: body as never })) : datos(api.POST('/admin/zonas', { body: body as never }));
    },
    {
      invalidar: [['zonas-reparto']],
      exito: (r) => {
        const n = (r.data as { reasignadas?: number }).reasignadas;
        return n ? `Zona guardada: ${n} direcciones reasignadas` : 'Zona guardada';
      },
      alTerminar: () => {
        setEd(null);
        setDibujando(false);
      },
    },
  );

  const elegir = (id: string | number) => {
    const z = q.data?.find((x) => x.id === id);
    if (!z) return;
    const anillo = anilloDe(z.area);
    setEd({ id: z.id, codigo: z.codigo, nombre: z.nombre, sucursal_id: String(z.sucursal.id), es_extendida: z.es_extendida, activa: z.activa, anillo: anillo.slice(0, -1) });
    setDibujando(false);
  };

  const poligonos = (q.data ?? []).filter((z) => z.id !== ed?.id || !dibujando).map((z) => ({ id: z.id, nombre: `${z.codigo} · ${z.nombre}`, anillo: anilloDe(z.area), resaltado: z.id === ed?.id }));

  return (
    <>
      <Encabezado
        titulo="Zonas de reparto"
        subtitulo="Cada dirección cae en una zona y la zona dice qué sucursal la reparte."
        accion={
          <Boton
            icono="add"
            onClick={() => {
              setEd({ codigo: '', nombre: '', sucursal_id: '', es_extendida: false, activa: true, anillo: [] });
              setDibujando(true);
            }}
          >
            Nueva zona
          </Boton>
        }
      />
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      <div className="grid gap-5 xl:grid-cols-[1fr_380px]">
        <Panel>
          {q.isPending ? <Cargando /> : <MapaZonas zonas={poligonos} dibujo={dibujando ? ed?.anillo : undefined} editando={dibujando} onDibujo={(a) => ed && setEd({ ...ed, anillo: a })} onElegir={elegir} />}
          {dibujando && <p className="mt-2 text-sm text-tenue">Click en el mapa para agregar cada vértice del área ({ed?.anillo.length ?? 0} puntos; mínimo 3).</p>}
        </Panel>
        {ed ? (
          <Panel titulo={ed.id ? `Zona ${ed.codigo}` : 'Nueva zona'}>
            <div className="space-y-4">
              <Grilla>
                <Campo etiqueta="Código *" value={ed.codigo} onChange={(e) => setEd({ ...ed, codigo: e.target.value.toUpperCase() })} error={g.errores.codigo} />
                <Campo etiqueta="Nombre *" value={ed.nombre} onChange={(e) => setEd({ ...ed, nombre: e.target.value })} error={g.errores.nombre} />
              </Grilla>
              <Selector
                etiqueta="Sucursal que reparte *"
                value={ed.sucursal_id}
                vacio="Elegí"
                onChange={(e) => setEd({ ...ed, sucursal_id: e.target.value })}
                opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))}
                error={g.errores.sucursal_id}
              />
              <Interruptor etiqueta="Zona extendida" ayuda="Fuera del radio normal: puede llevar recargo." checked={ed.es_extendida} onChange={(v) => setEd({ ...ed, es_extendida: v })} />
              <Interruptor etiqueta="Activa" checked={ed.activa} onChange={(v) => setEd({ ...ed, activa: v })} />
              <div className="flex flex-wrap gap-2">
                {dibujando ? (
                  <>
                    <Boton variante="secundario" icono="undo" disabled={!ed.anillo.length} onClick={() => setEd({ ...ed, anillo: ed.anillo.slice(0, -1) })}>
                      Deshacer punto
                    </Boton>
                    <Boton variante="fantasma" onClick={() => setEd({ ...ed, anillo: [] })}>
                      Limpiar
                    </Boton>
                  </>
                ) : (
                  <Boton
                    variante="secundario"
                    icono="draw"
                    onClick={() => {
                      setEd({ ...ed, anillo: [] });
                      setDibujando(true);
                    }}
                  >
                    Dibujar el área de nuevo
                  </Boton>
                )}
              </div>
              {(g.errores.area || g.errores['area.type'] || g.errores['area.coordinates']) && <Aviso>{g.errores.area ?? g.errores['area.type'] ?? g.errores['area.coordinates']}</Aviso>}
              <div className="flex justify-end gap-2 border-t border-borde pt-4">
                <Boton
                  variante="fantasma"
                  onClick={() => {
                    setEd(null);
                    setDibujando(false);
                  }}
                >
                  Cancelar
                </Boton>
                <Boton icono="save" cargando={g.isPending} disabled={!ed.id && ed.anillo.length < 3} onClick={() => g.mutate(dibujando ? ed : { ...ed, anillo: [] })}>
                  Guardar
                </Boton>
              </div>
            </div>
          </Panel>
        ) : (
          <Panel titulo="Zonas" subtitulo="Click en una zona del mapa o de la lista para editarla.">
            <ul className="divide-y divide-borde">
              {(q.data ?? []).map((z) => (
                <li key={z.id}>
                  <button onClick={() => elegir(z.id)} className="flex w-full items-center gap-2 py-2 text-left text-sm hover:text-marca-texto">
                    <b className="w-12">{z.codigo}</b>
                    <span className="flex-1 truncate">{z.nombre}</span>
                    <small className="text-tenue">{z.sucursal.abreviatura}</small>
                    {z.es_extendida && <Insignia tono="amarillo">Ext.</Insignia>}
                    {!z.activa && <Insignia>Inactiva</Insignia>}
                    <small className="w-16 text-right text-tenue">{z.km2 != null ? `${z.km2.toLocaleString('es-BO', { maximumFractionDigits: 1 })} km²` : ''}</small>
                  </button>
                </li>
              ))}
            </ul>
          </Panel>
        )}
      </div>
    </>
  );
}
