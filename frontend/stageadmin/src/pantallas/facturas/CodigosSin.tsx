import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useServicios } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { Encabezado } from '@/ui/Shell';
import { TalonariosCafc } from './TalonariosCafc';

type Item = { codigo: string; descripcion: string; actividad?: string };
type General = { actividad: string | null; codigo_producto_sin: number | null; unidad_medida: number; sucursal_matriz: number; punto_venta_matriz: number };
type Concepto = {
  concepto: string;
  servicio_id: number | null;
  actividad: string | null;
  codigo_producto_sin: number | null;
  codigo_producto: string | null;
  unidad_medida: number | null;
  descripcion: string | null;
};
type SucursalSin = { id: number; abreviatura: string; nombre: string; sin_codigo_sucursal: number | null; sin_punto_venta: number | null };
type Config = {
  general: General;
  conceptos_disponibles: { concepto: string; nombre: string; plantilla: string }[];
  conceptos: (Omit<Concepto, 'servicio_id'> & { id: number; servicio: { id: number; nombre: string } | null })[];
  sucursales: SucursalSin[];
  faltantes: string[];
  erpbo_configurado: boolean;
  driver: string;
};
type Formulario = { general: General; conceptos: Concepto[]; sucursales: SucursalSin[] };

/** Catálogo de ERPbo (con las credenciales de la empresa); vacío si no está configurado. */
function useCatalogoErpbo(nombre: string, habilitado: boolean) {
  return useQuery({
    queryKey: ['erpbo-catalogo', nombre],
    enabled: habilitado,
    staleTime: 10 * 60_000,
    retry: false,
    queryFn: async () =>
      (await datos(api.GET('/admin/empresa/facturacion-sin/catalogos/{catalogo}', { params: { path: { catalogo: nombre } as never } }))).data as unknown as Item[],
  });
}

const num = (v: string) => (v === '' ? null : Number(v));

/**
 * ADM-13 Facturación → Códigos SIN: actividad económica, producto del SIN y sucursal/punto de venta
 * con los que se emite cada factura en ERPbo. Las listas salen de los catálogos de ERPbo de la empresa.
 */
export function CodigosSin() {
  const q = useQuery({ queryKey: ['facturacion-sin'], queryFn: async () => (await datos(api.GET('/admin/empresa/facturacion-sin'))).data as unknown as Config });
  const [f, setF] = useState<Formulario | null>(null);
  const servicios = useServicios();
  const con = !!q.data?.erpbo_configurado;
  const actividades = useCatalogoErpbo('actividades', con);
  const productos = useCatalogoErpbo('productos_sin', con);
  const unidades = useCatalogoErpbo('unidades_medida', con);
  const sucursalesSin = useCatalogoErpbo('sucursales', con);
  const guardar = useGuardar((body: Formulario) => datos(api.PUT('/admin/empresa/facturacion-sin', { body: body as never })), {
    invalidar: [['facturacion-sin']],
    exito: 'Códigos SIN guardados',
    alTerminar: () => setF(null),
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const c = q.data;
  const v: Formulario = f ?? {
    general: c.general,
    conceptos: c.conceptos.map(({ servicio, ...resto }) => ({ ...resto, servicio_id: servicio?.id ?? null })),
    sucursales: c.sucursales,
  };
  const setGeneral = (k: keyof General, valor: string | number | null) => setF({ ...v, general: { ...v.general, [k]: valor } });
  const setConcepto = (i: number, k: keyof Concepto, valor: string | number | null) =>
    setF({ ...v, conceptos: v.conceptos.map((x, j) => (j === i ? { ...x, [k]: valor } : x)) });
  const setSucursal = (i: number, k: 'sin_codigo_sucursal' | 'sin_punto_venta', valor: number | null) =>
    setF({ ...v, sucursales: v.sucursales.map((x, j) => (j === i ? { ...x, [k]: valor } : x)) });

  const opcionesActividad = (actividades.data ?? []).map((a) => ({ valor: a.codigo, texto: `${a.codigo} · ${a.descripcion}` }));
  const opcionesProducto = (actividad: string | null) =>
    (productos.data ?? []).filter((p) => !actividad || p.actividad === actividad).map((p) => ({ valor: p.codigo, texto: `${p.codigo} · ${p.descripcion}` }));
  const opcionesUnidad = (unidades.data ?? []).map((u) => ({ valor: Number(u.codigo), texto: `${u.codigo} · ${u.descripcion}` }));
  const opcionesSucursal = (sucursalesSin.data ?? []).map((s) => ({ valor: Number(s.codigo), texto: `${s.codigo} · ${s.descripcion}` }));
  const errorCatalogo = actividades.error ?? productos.error;

  return (
    <div className="space-y-5">
      <Encabezado titulo="Códigos SIN" subtitulo="Con qué actividad, producto y sucursal del SIN se emite cada factura en ERPbo." />
      {c.driver !== 'erpbo' && <Aviso tono="info">La plataforma emite facturas simuladas: esta configuración se usa cuando se active ERPbo.</Aviso>}
      {!con && <Aviso tono="alerta">Cargá las credenciales de ERPbo en Empresa → Integraciones para elegir los códigos de sus catálogos.</Aviso>}
      {errorCatalogo && <Aviso tono="alerta">No se pudieron traer los catálogos de ERPbo: {errorCatalogo.message}</Aviso>}
      {c.faltantes.length > 0 ? (
        <Aviso tono="alerta">
          <b>Falta para poder facturar:</b>
          <ul className="mt-1 list-disc pl-5">
            {c.faltantes.map((x) => (
              <li key={x}>{x}</li>
            ))}
          </ul>
        </Aviso>
      ) : (
        <Aviso tono="exito">Todo listo: las facturas tienen los códigos que pide el SIN.</Aviso>
      )}

      <Panel titulo="Valores por defecto" subtitulo="Se usan en todas las líneas, salvo que un concepto o un servicio tenga otros.">
        <Grilla>
          {con ? (
            <Selector etiqueta="Actividad económica" name="actividad" vacio="Elegí la actividad" opciones={opcionesActividad} value={v.general.actividad ?? ''} onChange={(e) => setGeneral('actividad', e.target.value || null)} error={guardar.errores['general.actividad']} />
          ) : (
            <Campo etiqueta="Actividad económica" name="actividad" inputMode="numeric" value={v.general.actividad ?? ''} onChange={(e) => setGeneral('actividad', e.target.value || null)} error={guardar.errores['general.actividad']} />
          )}
          {con ? (
            <Selector
              etiqueta="Producto o servicio del SIN"
              name="codigo_producto_sin"
              vacio="Elegí el producto"
              opciones={opcionesProducto(v.general.actividad)}
              value={v.general.codigo_producto_sin ?? ''}
              onChange={(e) => setGeneral('codigo_producto_sin', num(e.target.value))}
              error={guardar.errores['general.codigo_producto_sin']}
            />
          ) : (
            <Campo etiqueta="Producto o servicio del SIN" name="codigo_producto_sin" inputMode="numeric" value={v.general.codigo_producto_sin ?? ''} onChange={(e) => setGeneral('codigo_producto_sin', num(e.target.value))} error={guardar.errores['general.codigo_producto_sin']} />
          )}
          {con && opcionesUnidad.length > 0 ? (
            <Selector etiqueta="Unidad de medida" name="unidad_medida" opciones={opcionesUnidad} value={v.general.unidad_medida} onChange={(e) => setGeneral('unidad_medida', Number(e.target.value))} />
          ) : (
            <Campo etiqueta="Unidad de medida" name="unidad_medida" inputMode="numeric" value={v.general.unidad_medida} onChange={(e) => setGeneral('unidad_medida', num(e.target.value) ?? 58)} ayuda="58 = unidad de servicios." />
          )}
          {opcionesSucursal.length > 0 ? (
            <div>
              <Selector etiqueta="Sucursal del SIN sin sucursal propia" name="sucursal_matriz" opciones={opcionesSucursal} value={v.general.sucursal_matriz} onChange={(e) => setGeneral('sucursal_matriz', Number(e.target.value))} />
              <p className="mt-1 text-xs text-tenue">Para lo que no se cobra en una sucursal: corte mensual y venta de cupones.</p>
            </div>
          ) : (
            <Campo
              etiqueta="Sucursal del SIN sin sucursal propia"
              name="sucursal_matriz"
              inputMode="numeric"
              value={v.general.sucursal_matriz}
              onChange={(e) => setGeneral('sucursal_matriz', num(e.target.value) ?? 0)}
              ayuda="Para lo que no se cobra en una sucursal: corte mensual y venta de cupones (0 = casa matriz)."
            />
          )}
          <Campo etiqueta="Punto de venta de esa sucursal" name="punto_venta_matriz" inputMode="numeric" value={v.general.punto_venta_matriz} onChange={(e) => setGeneral('punto_venta_matriz', num(e.target.value) ?? 0)} />
        </Grilla>
      </Panel>

      <Panel titulo="Sucursales" subtitulo="El código de sucursal y el punto de venta que el SIN asignó a cada una.">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="text-left text-tenue">
              <tr>
                <th className="py-2 pr-3">Sucursal</th>
                <th className="py-2 pr-3">Sucursal del SIN</th>
                <th className="py-2">Punto de venta</th>
              </tr>
            </thead>
            <tbody>
              {v.sucursales.map((s, i) => (
                <tr key={s.id} className="border-t border-borde">
                  <td className="py-2 pr-3">
                    <b>{s.abreviatura}</b> {s.nombre}
                  </td>
                  <td className="py-2 pr-3">
                    {opcionesSucursal.length > 0 ? (
                      <Selector etiqueta={`Sucursal del SIN de ${s.nombre}`} vacio="Sin configurar" opciones={opcionesSucursal} value={s.sin_codigo_sucursal ?? ''} onChange={(e) => setSucursal(i, 'sin_codigo_sucursal', num(e.target.value))} />
                    ) : (
                      <Campo etiqueta={`Sucursal del SIN de ${s.nombre}`} inputMode="numeric" value={s.sin_codigo_sucursal ?? ''} onChange={(e) => setSucursal(i, 'sin_codigo_sucursal', num(e.target.value))} />
                    )}
                  </td>
                  <td className="py-2">
                    <Campo etiqueta={`Punto de venta de ${s.nombre}`} inputMode="numeric" value={s.sin_punto_venta ?? ''} placeholder="0" onChange={(e) => setSucursal(i, 'sin_punto_venta', num(e.target.value))} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Panel>

      <Panel titulo="Por concepto o servicio" subtitulo="Opcional: otra actividad, producto o descripción para un concepto, en todos los servicios o en uno solo. Lo que quede vacío toma el valor por defecto.">
        <div className="space-y-4">
          {v.conceptos.map((x, i) => (
            <div key={i} className="rounded-marca border border-borde p-3">
              <Grilla>
                <Selector etiqueta="Concepto" opciones={c.conceptos_disponibles.map((d) => ({ valor: d.concepto, texto: d.nombre }))} value={x.concepto} onChange={(e) => setConcepto(i, 'concepto', e.target.value)} />
                <Selector etiqueta="Servicio" vacio="Todos los servicios" opciones={(servicios.data ?? []).map((s) => ({ valor: s.id, texto: s.nombre }))} value={x.servicio_id ?? ''} onChange={(e) => setConcepto(i, 'servicio_id', num(e.target.value))} />
                {con ? (
                  <Selector etiqueta="Actividad económica" vacio="La de por defecto" opciones={opcionesActividad} value={x.actividad ?? ''} onChange={(e) => setConcepto(i, 'actividad', e.target.value || null)} />
                ) : (
                  <Campo etiqueta="Actividad económica" inputMode="numeric" value={x.actividad ?? ''} onChange={(e) => setConcepto(i, 'actividad', e.target.value || null)} />
                )}
                {con ? (
                  <Selector etiqueta="Producto del SIN" vacio="El de por defecto" opciones={opcionesProducto(x.actividad ?? v.general.actividad)} value={x.codigo_producto_sin ?? ''} onChange={(e) => setConcepto(i, 'codigo_producto_sin', num(e.target.value))} />
                ) : (
                  <Campo etiqueta="Producto del SIN" inputMode="numeric" value={x.codigo_producto_sin ?? ''} onChange={(e) => setConcepto(i, 'codigo_producto_sin', num(e.target.value))} />
                )}
                <Campo etiqueta="Código de producto propio" value={x.codigo_producto ?? ''} placeholder={x.concepto} onChange={(e) => setConcepto(i, 'codigo_producto', e.target.value || null)} />
                <Campo
                  etiqueta="Descripción en la factura"
                  value={x.descripcion ?? ''}
                  placeholder={c.conceptos_disponibles.find((d) => d.concepto === x.concepto)?.plantilla}
                  onChange={(e) => setConcepto(i, 'descripcion', e.target.value || null)}
                  ayuda="{referencia} se reemplaza por el número de guía o el código del cupón."
                />
              </Grilla>
              <div className="mt-2 flex justify-end">
                <Boton type="button" variante="fantasma" icono="delete" onClick={() => setF({ ...v, conceptos: v.conceptos.filter((_, j) => j !== i) })}>
                  Quitar
                </Boton>
              </div>
            </div>
          ))}
          {guardar.errores.conceptos && <Aviso>{guardar.errores.conceptos}</Aviso>}
          <Boton
            type="button"
            variante="secundario"
            icono="add"
            onClick={() =>
              setF({ ...v, conceptos: [...v.conceptos, { concepto: 'FLETE', servicio_id: null, actividad: null, codigo_producto_sin: null, codigo_producto: null, unidad_medida: null, descripcion: null }] })
            }
          >
            Agregar concepto
          </Boton>
        </div>
      </Panel>

      <div className="flex items-center justify-end gap-3">
        {f && <span className="text-sm text-tenue">Hay cambios sin guardar.</span>}
        {con && (
          <span className="mr-auto inline-flex items-center gap-1 text-xs text-tenue">
            <Icono nombre="sync" className="text-base" /> Catálogos de ERPbo de la empresa
          </span>
        )}
        <Boton icono="save" cargando={guardar.isPending} disabled={!f} onClick={() => guardar.mutate(v)}>
          Guardar
        </Boton>
      </div>

      <TalonariosCafc />
    </div>
  );
}
