import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import { EditorPiezas } from '@/ui/Piezas';
import { TarjetaServicio, type Cotizacion } from '@/ui/Tarifa';
import { Aviso, Boton, Campo, Cargando, Icono } from '@comun/ui/basicos';
import { AreaTexto, Interruptor, Selector } from '@comun/ui/campos';
import { ARTICULO_VACIO, cuerpoCotizar, mismoId, type Articulo } from './borrador';
import type { PropsPaso } from './comun';

const SEGUROS = [
  { valor: 'GENERAL', texto: 'General' },
  { valor: 'ELECTRONICO', texto: 'Electrónico (con detalle de artículos)' },
  { valor: 'FRAGIL', texto: 'Frágil' },
];
const ESTADOS = [
  { valor: 'NUEVO', texto: 'Nuevo' },
  { valor: 'USADO', texto: 'Usado' },
  { valor: 'REACONDICIONADO', texto: 'Reacondicionado' },
];

/** CLI-07 · Paso 3: las piezas, el servicio (con su precio para este origen y destino) y las opciones. */
export function PasoPiezas({ b, cambiar, errores }: PropsPaso) {
  const catalogos = useCatalogos();
  const listas = b.piezas.every((p) => Number(p.peso_kg.replace(',', '.')) > 0);
  const cuerpo = cuerpoCotizar(b);
  const servicios = useQuery({
    queryKey: ['cotizar-envio', cuerpo],
    queryFn: async () => (await datos(api.POST('/cli/cotizar', { body: cuerpo as never }))).data as Cotizacion,
    enabled: listas,
    placeholderData: (previo) => previo,
  });
  const elegido = catalogos.data?.servicios.find((s) => mismoId(s.id, b.servicio_id));
  const s = b.seguro;
  const v = b.ventana;

  const articulo = (i: number, k: keyof Articulo, valor: string) => cambiar({ seguro: { ...s, items: s.items.map((x, j) => (j === i ? { ...x, [k]: valor } : x)) } });

  return (
    <div className="space-y-6">
      <section className="space-y-3">
        <h3 className="font-semibold">¿Qué envías?</h3>
        <EditorPiezas piezas={b.piezas} onChange={(piezas) => cambiar({ piezas })} errores={errores} conDescripcion />
      </section>

      <section className="space-y-3">
        <h3 className="font-semibold">Servicio</h3>
        {!listas && <Aviso tono="info">Indica el peso de cada pieza para ver los servicios y sus precios.</Aviso>}
        {listas && servicios.isPending && <Cargando texto="Calculando precios…" />}
        {servicios.isError && <Aviso>{servicios.error.message}</Aviso>}
        {servicios.data?.destino.cobertura === false && <Aviso>No llegamos a esa zona todavía.</Aviso>}
        <div className="grid gap-3 lg:grid-cols-2" role="radiogroup" aria-label="Servicio">
          {servicios.data?.servicios.map((o) => (
            <TarjetaServicio key={o.servicio.id} opcion={o} elegido={mismoId(b.servicio_id, o.servicio.id)} onElegir={() => cambiar({ servicio_id: o.servicio.id })} />
          ))}
        </div>
        {errores.servicio_id && <p className="text-xs text-peligro">{errores.servicio_id}</p>}
      </section>

      {elegido?.admite_seguro && (
        <section className="space-y-3">
          <Interruptor etiqueta="Asegurar el envío" ayuda="Cubre el valor declarado si se pierde o daña" checked={s.activo} onChange={(activo) => cambiar({ seguro: { ...s, activo } })} />
          {s.activo && (
            <div className="space-y-3 rounded-marca border border-borde p-4">
              <div className="grid gap-3 sm:grid-cols-2">
                <Selector etiqueta="Tipo de seguro" name="seguro_categoria" value={s.categoria} onChange={(e) => cambiar({ seguro: { ...s, categoria: e.target.value } })} opciones={SEGUROS} />
                <Campo
                  etiqueta="Valor declarado (Bs)"
                  name="seguro_valor"
                  inputMode="decimal"
                  value={s.valor_asegurado}
                  onChange={(e) => cambiar({ seguro: { ...s, valor_asegurado: e.target.value } })}
                  error={errores['seguro.valor_asegurado']}
                />
              </div>
              <AreaTexto
                etiqueta="Contenido"
                name="seguro_contenido"
                rows={2}
                value={s.contenido}
                onChange={(e) => cambiar({ seguro: { ...s, contenido: e.target.value } })}
                error={errores['seguro.contenido']}
              />
              {s.categoria === 'ELECTRONICO' && (
                <div className="space-y-2">
                  <b className="text-sm">Artículos</b>
                  {s.items.map((it, i) => (
                    <div key={i} className="grid gap-2 rounded-marca bg-fondo p-3 sm:grid-cols-4">
                      <Campo etiqueta="Artículo" name={`art-${i}`} value={it.articulo} onChange={(e) => articulo(i, 'articulo', e.target.value)} error={errores[`seguro.items.${i}.articulo`]} />
                      <Campo etiqueta="Marca" name={`marca-${i}`} value={it.marca} onChange={(e) => articulo(i, 'marca', e.target.value)} />
                      <Campo etiqueta="Modelo" name={`modelo-${i}`} value={it.modelo} onChange={(e) => articulo(i, 'modelo', e.target.value)} error={errores[`seguro.items.${i}.modelo`]} />
                      <Campo
                        etiqueta="Serie / IMEI"
                        name={`serie-${i}`}
                        value={it.serie_imei}
                        onChange={(e) => articulo(i, 'serie_imei', e.target.value)}
                        error={errores[`seguro.items.${i}.serie_imei`]}
                      />
                      <Selector etiqueta="Estado" name={`estado-${i}`} value={it.estado} onChange={(e) => articulo(i, 'estado', e.target.value)} opciones={ESTADOS} />
                      <Campo etiqueta="Cantidad" name={`cant-${i}`} inputMode="numeric" value={it.cantidad} onChange={(e) => articulo(i, 'cantidad', e.target.value)} />
                      <Campo
                        etiqueta="Valor unitario (Bs)"
                        name={`valor-${i}`}
                        inputMode="decimal"
                        value={it.valor_unitario}
                        onChange={(e) => articulo(i, 'valor_unitario', e.target.value)}
                        error={errores[`seguro.items.${i}.valor_unitario`]}
                      />
                      {s.items.length > 1 && (
                        <button type="button" className="self-end pb-2 text-sm text-tenue hover:text-peligro" onClick={() => cambiar({ seguro: { ...s, items: s.items.filter((_, j) => j !== i) } })}>
                          <Icono nombre="delete" /> Quitar
                        </button>
                      )}
                    </div>
                  ))}
                  <Boton type="button" variante="secundario" icono="add" onClick={() => cambiar({ seguro: { ...s, items: [...s.items, { ...ARTICULO_VACIO }] } })}>
                    Agregar artículo
                  </Boton>
                </div>
              )}
              <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" checked={s.declaracion} onChange={(e) => cambiar({ seguro: { ...s, declaracion: e.target.checked } })} className="mt-0.5 size-4 accent-[var(--brand-primary)]" />
                <span>
                  Declaro que el contenido es veraz
                  {errores['seguro.declaracion'] && <span className="block text-xs text-peligro">{errores['seguro.declaracion']}</span>}
                </span>
              </label>
              {errores.seguro && <p className="text-xs text-peligro">{errores.seguro}</p>}
            </div>
          )}
        </section>
      )}

      <section className="space-y-4">
        <h3 className="font-semibold">Opciones</h3>
        <div className="space-y-2">
          <Interruptor
            etiqueta="Cobrar contra entrega"
            ayuda="Cobramos al destinatario el valor de tu mercadería y te lo liquidamos"
            checked={b.monto_cod !== ''}
            onChange={(si) => cambiar({ monto_cod: si ? '0' : '' })}
          />
          {b.monto_cod !== '' && (
            <div className="max-w-xs">
              <Campo
                etiqueta="Monto a cobrar (Bs)"
                name="monto_cod"
                inputMode="decimal"
                value={b.monto_cod === '0' ? '' : b.monto_cod}
                onChange={(e) => cambiar({ monto_cod: e.target.value || '0' })}
                error={errores.monto_cod}
              />
            </div>
          )}
        </div>
        {elegido?.permite_ventana_entrega && (
          <div className="space-y-2">
            <Interruptor etiqueta="Elegir horario de entrega" ayuda="Mínimo una hora" checked={v.activa} onChange={(activa) => cambiar({ ventana: { ...v, activa } })} />
            {v.activa && (
              <div className="grid max-w-lg gap-3 sm:grid-cols-3">
                <Campo
                  etiqueta="Día"
                  name="ventana_fecha"
                  type="date"
                  value={v.fecha}
                  onChange={(e) => cambiar({ ventana: { ...v, fecha: e.target.value } })}
                  error={errores['entrega.ventana.fecha']}
                />
                <Campo
                  etiqueta="Desde"
                  name="ventana_desde"
                  type="time"
                  value={v.desde}
                  onChange={(e) => cambiar({ ventana: { ...v, desde: e.target.value } })}
                  error={errores['entrega.ventana.desde']}
                />
                <Campo
                  etiqueta="Hasta"
                  name="ventana_hasta"
                  type="time"
                  value={v.hasta}
                  onChange={(e) => cambiar({ ventana: { ...v, hasta: e.target.value } })}
                  error={errores['entrega.ventana.hasta']}
                />
              </div>
            )}
          </div>
        )}
        {!s.activo && (
          <Interruptor
            etiqueta="Permitir que el destinatario cambie fecha o lugar"
            ayuda="Le llega un enlace por WhatsApp para reprogramar"
            checked={b.permite_cambios}
            onChange={(permite_cambios) => cambiar({ permite_cambios })}
          />
        )}
      </section>
    </div>
  );
}
