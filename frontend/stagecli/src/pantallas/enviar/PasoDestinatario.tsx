import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { textoDireccion, useCatalogos, type Destinatario, type Direccion } from '@/api/catalogos';
import { FormDireccion } from '@/ui/FormDireccion';
import { Campo, Cargando, Icono } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { erroresDe, Opcion, type PropsPaso } from './comun';
import { mismoId } from './borrador';

/** CLI-06 · Paso 2: a quién va (de la libreta o nuevo) y dónde se entrega (domicilio o sucursal). */
export function PasoDestinatario({ b, cambiar, errores }: PropsPaso) {
  const catalogos = useCatalogos();
  const d = b.destinatario;
  const e = b.entrega;
  const [buscar, setBuscar] = useState('');
  const contactos = useQuery({
    queryKey: ['destinatarios', buscar],
    queryFn: async () => (await datos(api.GET('/cli/destinatarios', { params: { query: buscar ? { q: buscar } : {} } as never }))).data as Destinatario[],
    enabled: !d.contacto_id,
  });
  const ficha = useQuery({
    queryKey: ['destinatario', d.contacto_id],
    queryFn: async () => (await datos(api.GET('/cli/destinatarios/{destinatario}', { params: { path: { destinatario: d.contacto_id } } as never }))).data,
    enabled: !!d.contacto_id,
  });
  const direcciones = (ficha.data?.direcciones ?? []) as Direccion[];

  const elegir = (c: Destinatario) =>
    cambiar({
      destinatario: { ...d, contacto_id: c.id, nombre: c.nombre, celular: c.celular, documento: c.documento?.numero ?? '' },
      entrega: { ...e, modo: c.direcciones_count > 0 ? 'DIRECCION' : 'NUEVA', direccion_id: '' },
    });
  const otro = () => cambiar({ destinatario: { contacto_id: '', nombre: '', celular: '', documento: '', empresa: '', email: '', guardar: true }, entrega: { ...e, modo: 'NUEVA', direccion_id: '' } });
  const dato = (k: keyof typeof d) => (ev: { target: { value: string } }) => cambiar({ destinatario: { ...d, [k]: ev.target.value } });
  const domicilio = e.modo !== 'SUCURSAL';

  return (
    <div className="space-y-6">
      <section className="space-y-3">
        <h3 className="font-semibold">¿A quién se lo envías?</h3>
        {d.contacto_id ? (
          <div className="flex items-center justify-between gap-3 rounded-marca border border-marca bg-marca/5 p-3">
            <span className="flex items-center gap-3">
              <Icono nombre="person" className="text-marca-texto" />
              <span>
                <b className="block text-sm">{d.nombre}</b>
                <small className="text-tenue">{d.celular}</small>
              </span>
            </span>
            <button type="button" onClick={otro} className="text-sm font-semibold text-marca-texto hover:underline">
              Otro destinatario
            </button>
          </div>
        ) : (
          <>
            {(contactos.data?.length ?? 0) > 0 || buscar ? (
              <div className="space-y-2">
                <Campo etiqueta="Buscar en mis destinatarios" name="buscar_destinatario" value={buscar} onChange={(ev) => setBuscar(ev.target.value)} placeholder="Nombre o celular" />
                <ul className="divide-y divide-borde rounded-marca border border-borde">
                  {(contactos.data ?? []).slice(0, 5).map((c) => (
                    <li key={c.id}>
                      <button type="button" onClick={() => elegir(c)} className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-fondo">
                        <span>
                          <b>{c.nombre}</b> <small className="text-tenue">{c.empresa}</small>
                        </span>
                        <small className="text-tenue">{c.celular}</small>
                      </button>
                    </li>
                  ))}
                  {contactos.data?.length === 0 && <li className="px-3 py-2 text-sm text-tenue">Nadie con ese nombre en tu libreta.</li>}
                </ul>
                <p className="text-sm text-tenue">O completa los datos de alguien nuevo:</p>
              </div>
            ) : null}
            <div className="grid gap-3 sm:grid-cols-2">
              <Campo etiqueta="Nombre del destinatario" name="destinatario_nombre" value={d.nombre} onChange={dato('nombre')} error={errores['destinatario.nombre']} />
              <Campo etiqueta="Celular del destinatario" name="destinatario_celular" type="tel" value={d.celular} onChange={dato('celular')} error={errores['destinatario.celular']} />
              <Campo etiqueta="Empresa (opcional)" name="destinatario_empresa" value={d.empresa} onChange={dato('empresa')} error={errores['destinatario.empresa']} />
              <Campo etiqueta="Correo (opcional)" name="destinatario_email" type="email" value={d.email} onChange={dato('email')} error={errores['destinatario.email']} />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={d.guardar} onChange={(ev) => cambiar({ destinatario: { ...d, guardar: ev.target.checked } })} className="size-4 accent-[var(--brand-primary)]" />
              Guardar en mis destinatarios
            </label>
          </>
        )}
        <div className="max-w-xs">
          <Campo
            etiqueta="Carnet del destinatario"
            name="destinatario_documento"
            value={d.documento}
            onChange={dato('documento')}
            error={errores['destinatario.documento']}
            ayuda="Obligatorio si aseguras el envío: se entrega solo con el carnet."
          />
        </div>
      </section>

      <section className="space-y-3">
        <h3 className="font-semibold">¿Dónde se entrega?</h3>
        <div className="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Dónde se entrega">
          <Opcion nombre="entrega_modo" elegida={domicilio} onElegir={() => cambiar({ entrega: { ...e, modo: direcciones.length ? 'DIRECCION' : 'NUEVA' } })} icono="home" titulo="A domicilio" />
          <Opcion nombre="entrega_modo" elegida={!domicilio} onElegir={() => cambiar({ entrega: { ...e, modo: 'SUCURSAL' } })} icono="storefront" titulo="Retira en sucursal" />
        </div>
        {errores.entrega && <p className="text-xs text-peligro">{errores.entrega}</p>}

        {!domicilio ? (
          <Selector
            etiqueta="Sucursal donde retira"
            name="entrega_sucursal"
            value={e.sucursal_id}
            onChange={(ev) => cambiar({ entrega: { ...e, sucursal_id: ev.target.value } })}
            error={errores['entrega.sucursal_id']}
            vacio="Elige la sucursal"
            opciones={(catalogos.data?.sucursales ?? []).map((s) => ({ valor: s.id, texto: `${s.nombre} · ${s.direccion}` }))}
          />
        ) : (
          <>
            {d.contacto_id && ficha.isPending && <Cargando />}
            {direcciones.length > 0 && (
              <fieldset className="space-y-2">
                {direcciones.map((x) => (
                  <Opcion
                    key={x.id}
                    nombre="entrega_direccion"
                    elegida={e.modo === 'DIRECCION' && mismoId(e.direccion_id, x.id)}
                    onElegir={() => cambiar({ entrega: { ...e, modo: 'DIRECCION', direccion_id: x.id } })}
                    icono="location_on"
                    titulo={x.alias || x.calle}
                    detalle={textoDireccion(x)}
                  />
                ))}
                <Opcion nombre="entrega_direccion" elegida={e.modo === 'NUEVA'} onElegir={() => cambiar({ entrega: { ...e, modo: 'NUEVA' } })} icono="add_location_alt" titulo="Otra dirección" />
                {errores['entrega.direccion_id'] && <p className="text-xs text-peligro">{errores['entrega.direccion_id']}</p>}
              </fieldset>
            )}
            {e.modo === 'NUEVA' && (
              <>
                <FormDireccion valor={e.nueva} onChange={(nueva) => cambiar({ entrega: { ...e, nueva } })} errores={erroresDe(errores, 'entrega.direccion.')} />
                <label className="flex items-center gap-2 text-sm">
                  <input
                    type="checkbox"
                    checked={e.guardar_direccion}
                    onChange={(ev) => cambiar({ entrega: { ...e, guardar_direccion: ev.target.checked } })}
                    className="size-4 accent-[var(--brand-primary)]"
                  />
                  Guardar esta dirección
                </label>
              </>
            )}
          </>
        )}
      </section>
    </div>
  );
}
