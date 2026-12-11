import { useEffect, useState, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useParams } from 'react-router';
import { api, datos, urlArchivo } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import { useAbrirFactura } from '@/pantallas/pagos/util';
import { Encabezado } from '@/ui/Shell';
import { PagoQr, type CobroQr } from '@/ui/PagoQr';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { bs, momento } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';
import { ESTADO_PAQUETE, SE_MANDA_AL_INTERIOR, usd, type DetallePaquete as Detalle } from './tipos';

type Convenio = { empresa_id: string; empresa: string; ciudades: string[]; servicio: string | null };

/** CLI-21 · Un paquete del casillero: pesos, importes, rastreo en dos tramos, pagar con QR y mandarlo a otra ciudad. */
export function DetallePaquete() {
  const { paquete: id = '' } = useParams();
  const qc = useQueryClient();
  const factura = useAbrirFactura();
  const [cobro, setCobro] = useState<CobroQr | null>(null);
  const [interior, setInterior] = useState(false);
  const q = useQuery({
    queryKey: ['casillero', 'paquete', id],
    queryFn: async () => (await datos(api.GET('/cli/casillero/paquetes/{paquete}', { params: { path: { paquete: Number(id) } } }))).data as unknown as Detalle,
  });
  const emitir = async () => (await datos(api.POST('/cli/casillero/paquetes/{paquete}/pagar', { params: { path: { paquete: Number(id) } } }))).data as unknown as CobroQr;
  const pagar = useGuardar(emitir, { alTerminar: setCobro });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const p = q.data;
  const e = ESTADO_PAQUETE[p.estado];
  const yaAlInterior = p.rastreo.length > 1;
  const puedeInterior = p.pagado && SE_MANDA_AL_INTERIOR.includes(p.estado) && !yaAlInterior;

  return (
    <div className="space-y-5">
      <Link to="/casillero" className="inline-flex items-center gap-1 text-sm text-tenue hover:text-tinta">
        <Icono nombre="arrow_back" className="text-base" /> Mi casillero
      </Link>
      <Encabezado
        titulo={`${p.tienda || 'Paquete'} · ${p.contenido || p.codigo}`}
        subtitulo={`${p.codigo}${p.tracking ? ` · tracking ${p.tracking}` : ''}`}
        accion={<Insignia tono={e?.tono ?? 'gris'}>{e?.texto ?? p.estado_publico ?? p.estado}</Insignia>}
      />

      <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
        <div className="min-w-0 space-y-5">
          <Panel titulo="Rastreo">
            {p.rastreo.map((t, i) => (
              <section key={i} className="mb-4 last:mb-0">
                <h3 className="mb-2 text-sm font-semibold">
                  {i === 0 ? `Casillero · ${t.empresa}` : `Envío a otra ciudad · ${t.empresa}`}
                  {t.guia && <span className="font-normal text-tenue"> · guía {t.guia}</span>}
                </h3>
                {t.eventos.length === 0 ? (
                  <p className="text-sm text-tenue">Todavía sin novedades.</p>
                ) : (
                  <ol className="space-y-3 border-l-2 border-borde pl-4">
                    {[...t.eventos].reverse().map((ev, j) => (
                      <li key={`${ev.estado}-${ev.ocurrido_en}`} className="relative text-sm">
                        <span className={`absolute top-1 -left-[23px] size-3 rounded-full ${j === 0 ? 'bg-marca' : 'bg-borde'}`} />
                        <b className={j === 0 ? '' : 'font-medium text-tenue'}>{ev.nombre}</b>
                        <small className="block text-tenue">{momento(ev.ocurrido_en)}</small>
                      </li>
                    ))}
                  </ol>
                )}
              </section>
            ))}
          </Panel>
          {p.tiene_foto && <Foto id={p.id} />}
        </div>

        <aside className="min-w-0 space-y-5">
          <Panel titulo="Importe">
            <p className="text-2xl font-bold">{usd(p.importe_usd)}</p>
            {p.pagado ? (
              <Insignia tono="verde">Pagado</Insignia>
            ) : (
              <p className="text-sm text-tenue">{p.importe_bs_hoy != null ? `${bs(p.importe_bs_hoy)} con el dólar de hoy` : 'El importe en bolivianos sale con el dólar del día.'}</p>
            )}
            <dl className="mt-4 space-y-1 text-sm">
              <Fila titulo="Peso real" valor={`${p.peso_real_kg} kg`} />
              {p.peso_volumetrico_kg != null && <Fila titulo="Peso volumétrico" valor={`${p.peso_volumetrico_kg} kg`} />}
              <Fila titulo="Se cobra" valor={`${p.peso_cobrable_kg} kg`} />
              {p.embarque && <Fila titulo="Embarque" valor={`${p.embarque.codigo} · ${p.embarque.modalidad}`} />}
              <Fila titulo="Recibido en Miami" valor={momento(p.recibido_en)} />
            </dl>
            <div className="mt-4 space-y-2">
              {!p.pagado && (
                <Boton icono="qr_code_2" className="w-full" cargando={pagar.isPending} onClick={() => pagar.mutate(undefined)}>
                  Pagar con QR
                </Boton>
              )}
              {(pagar.errores.paquete || pagar.errores.tipo_cambio) && <Aviso>{pagar.errores.paquete ?? pagar.errores.tipo_cambio}</Aviso>}
              {p.factura_id && (
                <Boton variante="secundario" icono="receipt_long" className="w-full" cargando={factura.abriendo === String(p.factura_id)} onClick={() => factura.abrir(String(p.factura_id))}>
                  Descargar factura
                </Boton>
              )}
              {puedeInterior && (
                <Boton variante="secundario" icono="local_shipping" className="w-full" onClick={() => setInterior(true)}>
                  Enviar a otra ciudad
                </Boton>
              )}
              {!p.pagado && SE_MANDA_AL_INTERIOR.includes(p.estado) && <p className="text-xs text-tenue">Para mandarlo a otra ciudad, primero págalo.</p>}
            </div>
          </Panel>
        </aside>
      </div>

      <Modal abierto={!!cobro} titulo={`Pagar ${p.codigo}`} onCerrar={() => setCobro(null)}>
        {cobro && (
          <PagoQr
            clave={['qr-box', p.id, cobro.codigo]}
            inicial={cobro}
            consultar={async () => (await datos(api.GET('/cli/casillero/paquetes/{paquete}/qr', { params: { path: { paquete: p.id } } }))).data as unknown as CobroQr}
            regenerar={emitir}
            onPagado={() => {
              qc.invalidateQueries({ queryKey: ['casillero'] });
              qc.invalidateQueries({ queryKey: ['pagos'] });
            }}
          />
        )}
      </Modal>
      {interior && <EnviarInterior paqueteId={p.id} onCerrar={() => setInterior(false)} />}
    </div>
  );
}

function Fila({ titulo, valor }: { titulo: string; valor: string }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="text-tenue">{titulo}</dt>
      <dd className="text-right">{valor}</dd>
    </div>
  );
}

/** La foto que tomaron al recibirlo en Miami (archivo protegido: se baja con el token). */
function Foto({ id }: { id: number }) {
  const [url, setUrl] = useState<string | null>(null);
  const [error, setError] = useState(false);
  useEffect(() => {
    let actual: string | null = null;
    urlArchivo(`/cli/casillero/paquetes/${id}/foto`)
      .then((u) => setUrl((actual = u)))
      .catch(() => setError(true));
    return () => {
      if (actual) URL.revokeObjectURL(actual);
    };
  }, [id]);
  return (
    <Panel titulo="Foto de recepción">
      {error ? <p className="text-sm text-tenue">No pudimos cargar la foto.</p> : url ? <img src={url} alt="Foto del paquete en Miami" className="max-h-96 rounded-marca" /> : <Cargando />}
    </Panel>
  );
}

/** "Enviar a otra ciudad" con una courier que tiene convenio: ciudad y dirección de entrega. */
function EnviarInterior({ paqueteId, onCerrar }: { paqueteId: number; onCerrar: () => void }) {
  const catalogos = useCatalogos();
  const convenios = useQuery({ queryKey: ['casillero', 'interior'], queryFn: async () => (await datos(api.GET('/cli/casillero/interior'))).data as unknown as Convenio[] });
  const [f, setF] = useState({ empresa_id: '', ciudad_destino: '', direccion: '', referencia: '' });
  const enviar = useGuardar(
    async () => datos(api.POST('/cli/casillero/paquetes/{paquete}/interior', { params: { path: { paquete: paqueteId } }, body: { ...f, referencia: f.referencia || null } as never })),
    { invalidar: [['casillero']], exito: 'Pedimos el envío: te avisamos cuando la courier lo acepte', alTerminar: onCerrar },
  );
  const convenio = convenios.data?.find((c) => c.empresa_id === f.empresa_id);
  const nombreCiudad = (codigo: string) => catalogos.data?.ciudades.find((c) => c.codigo === codigo)?.nombre ?? codigo;
  const e = enviar.errores;
  const mandar = (ev: FormEvent) => {
    ev.preventDefault();
    enviar.mutate(undefined);
  };

  return (
    <Modal
      abierto
      titulo="Enviar a otra ciudad"
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="secundario" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton type="submit" form="form-interior" cargando={enviar.isPending} disabled={!f.empresa_id || !f.ciudad_destino || !f.direccion.trim()}>
            Pedir el envío
          </Boton>
        </>
      }
    >
      {convenios.isPending ? (
        <Cargando />
      ) : (convenios.data ?? []).length === 0 ? (
        <Aviso tono="info">Por ahora no hay couriers para mandar a otras ciudades. Puedes retirarlo en tu sucursal.</Aviso>
      ) : (
        <form id="form-interior" onSubmit={mandar} className="space-y-4">
          <p className="text-sm text-tenue">El envío lo hace una courier aliada; lo pagas al recibirlo.</p>
          <Selector
            etiqueta="Courier"
            name="empresa_id"
            value={f.empresa_id}
            onChange={(ev) => setF({ ...f, empresa_id: ev.target.value, ciudad_destino: '' })}
            vacio="Elige la courier"
            opciones={(convenios.data ?? []).map((c) => ({ valor: c.empresa_id, texto: c.servicio ? `${c.empresa} · ${c.servicio}` : c.empresa }))}
            error={e.empresa_id}
          />
          <Selector
            etiqueta="Ciudad"
            name="ciudad_destino"
            value={f.ciudad_destino}
            onChange={(ev) => setF({ ...f, ciudad_destino: ev.target.value })}
            vacio={convenio ? 'Elige la ciudad' : 'Primero elige la courier'}
            disabled={!convenio}
            opciones={(convenio?.ciudades ?? []).map((c) => ({ valor: c, texto: nombreCiudad(c) }))}
            error={e.ciudad_destino}
          />
          <Campo etiqueta="Dirección de entrega" name="direccion_interior" value={f.direccion} onChange={(ev) => setF({ ...f, direccion: ev.target.value })} error={e.direccion} />
          <Campo etiqueta="Referencia (opcional)" name="referencia_interior" value={f.referencia} onChange={(ev) => setF({ ...f, referencia: ev.target.value })} error={e.referencia} />
          {e.paquete_ids && <Aviso>{e.paquete_ids}</Aviso>}
        </form>
      )}
    </Modal>
  );
}
