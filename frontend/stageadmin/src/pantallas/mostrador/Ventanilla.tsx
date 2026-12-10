import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, enviarFormulario } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { cambioDe, MEDIOS } from './comun';
import { Firma } from './Firma';

type Retiro = {
  id: string;
  numero: number;
  estado: string;
  disponible: boolean;
  destinatario: { nombre?: string; telefono?: string; documento?: string; direccion?: string };
  asegurado: boolean;
  piezas: string[];
  dias_en_custodia: number | null;
  custodia_vencida: boolean;
  por_cobrar: Record<string, number>;
};
type Retiros = { data: Retiro[]; meta: { sucursal: string; dias_custodia: number } };
type Entregado = {
  constancia: { guia: number; entregado_a: string; documento: string; parentesco: string | null; sucursal: string; atendido_por: string; fecha: string | null; piezas: string[] };
  cobros: { concepto: string; medio: string; importe: number }[];
  cambio: number | null;
  estado: string;
};

const CONCEPTOS: Record<string, string> = { FLETE: 'Flete', COD: 'Contra entrega', ALMACENAJE: 'Almacenaje' };
const totalPorCobrar = (r: Retiro) => Math.round(Object.values(r.por_cobrar).reduce((t, v) => t + v, 0) * 100) / 100;

/** ADM-21 Entrega en ventanilla: buscar la guía, leer las piezas, cobrar lo pendiente y registrar a quién se entrega. */
export function Ventanilla({ sucursal }: { sucursal: number }) {
  const [texto, setTexto] = useState('');
  const [q, setQ] = useState('');
  const [elegida, setElegida] = useState<Retiro | null>(null);
  const [constancia, setConstancia] = useState<Entregado | null>(null);
  const retiros = useQuery({
    queryKey: ['mostrador', 'retiros', sucursal, q],
    queryFn: async () => (await datos(api.GET('/mostrador/retiros', { params: { query: { sucursal_id: sucursal, q: q || undefined } as never } }))) as unknown as Retiros,
  });

  return (
    <div className="space-y-4">
      <Panel titulo="Buscar envío para entrega" subtitulo="Por número de guía, o CI o celular del destinatario.">
        <form
          className="flex gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            setQ(texto.trim());
          }}
        >
          <div className="flex-1">
            <Campo etiqueta="Guía, CI o celular" value={texto} onChange={(e) => setTexto(e.target.value)} placeholder="Ej. 90104 o 6543210" />
          </div>
          <Boton type="submit" icono="search" className="self-end">
            Buscar
          </Boton>
        </form>
      </Panel>
      <Panel titulo={q ? `Resultados para «${q}»` : 'Envíos para retirar en esta sucursal'} subtitulo={retiros.data ? `Custodia sin cargo: ${retiros.data.meta.dias_custodia} días.` : undefined}>
        {retiros.isLoading ? (
          <Cargando />
        ) : (
          <Tabla
            filas={retiros.data?.data ?? []}
            clave={(r) => r.id}
            onFila={(r) => setElegida(r)}
            vacio={q ? 'No hay envíos para retirar con ese dato.' : 'No hay envíos esperando retiro.'}
            columnas={[
              {
                titulo: 'Guía',
                celda: (r) => (
                  <div>
                    <b className="font-mono">{r.numero}</b>
                    <div className="text-xs text-tenue">{r.piezas.length} pieza(s)</div>
                  </div>
                ),
              },
              {
                titulo: 'Destinatario',
                celda: (r) => (
                  <div>
                    {r.destinatario.nombre ?? '—'}
                    <div className="text-xs text-tenue">
                      {[r.destinatario.documento && `CI ${r.destinatario.documento}`, r.destinatario.telefono].filter(Boolean).join(' · ')}
                    </div>
                  </div>
                ),
              },
              {
                titulo: 'Estado',
                celda: (r) => (
                  <div className="flex flex-wrap gap-1">
                    {r.disponible ? <Insignia tono="azul">En oficina</Insignia> : <Insignia>En camino ({r.estado})</Insignia>}
                    {r.asegurado && <Insignia tono="marca">Asegurado</Insignia>}
                    {r.custodia_vencida && <Insignia tono="rojo">Custodia vencida</Insignia>}
                  </div>
                ),
              },
              { titulo: 'En custodia', celda: (r) => (r.dias_en_custodia == null ? '—' : `${r.dias_en_custodia} día(s)`) },
              { titulo: 'Por cobrar', className: 'text-right', celda: (r) => (totalPorCobrar(r) ? <b>{bs(totalPorCobrar(r))}</b> : <span className="text-tenue">Nada</span>) },
            ]}
          />
        )}
      </Panel>
      {elegida && (
        <Entregar
          retiro={elegida}
          sucursal={sucursal}
          onCerrar={() => setElegida(null)}
          onListo={(r) => {
            setElegida(null);
            setConstancia(r);
          }}
        />
      )}
      {constancia && <Constancia datos={constancia} onCerrar={() => setConstancia(null)} />}
    </div>
  );
}

function Entregar({ retiro, sucursal, onCerrar, onListo }: { retiro: Retiro; sucursal: number; onCerrar: () => void; onListo: (r: Entregado) => void }) {
  const [leidas, setLeidas] = useState<string[]>([]);
  const [lectura, setLectura] = useState('');
  const [malLeida, setMalLeida] = useState<string | null>(null);
  const [nombre, setNombre] = useState(retiro.destinatario.nombre ?? '');
  const [doc, setDoc] = useState('');
  const [parentesco, setParentesco] = useState('');
  const [foto, setFoto] = useState<File | null>(null);
  const [firma, setFirma] = useState<File | null>(null);
  const [medio, setMedio] = useState('EFECTIVO');
  const [recibido, setRecibido] = useState('');
  const [referencia, setReferencia] = useState('');
  const [cupon, setCupon] = useState('');
  const [nit, setNit] = useState('');
  const [razon, setRazon] = useState('');
  const [obs, setObs] = useState('');
  const [constancia, setConstancia] = useState(true);
  const total = totalPorCobrar(retiro);
  const cambio = medio === 'EFECTIVO' ? cambioDe(recibido, total) : null;
  const faltan = retiro.piezas.filter((p) => !leidas.includes(p));

  const leer = () => {
    const codigo = lectura.trim().toUpperCase();
    if (!codigo) return;
    if (retiro.piezas.includes(codigo)) {
      setLeidas((l) => (l.includes(codigo) ? l : [...l, codigo]));
      setMalLeida(null);
    } else setMalLeida(codigo);
    setLectura('');
  };

  const g = useGuardar(
    async () => {
      const campos: Record<string, string | number | boolean | File | null> = {
        sucursal_id: sucursal,
        receptor_nombre: nombre,
        receptor_doc: doc,
        receptor_parentesco: parentesco || null,
        observaciones: obs || null,
        enviar_constancia: constancia,
        foto,
        firma,
        'factura[nit_ci]': nit || null,
        'factura[razon_social]': razon || null,
      };
      leidas.forEach((p, i) => (campos[`piezas[${i}]`] = p));
      if (total > 0) {
        campos['cobro[medio]'] = medio;
        if (medio === 'EFECTIVO') campos['cobro[recibido]'] = recibido || '0';
        else campos['cobro[referencia]'] = referencia;
        if (cupon.trim()) campos['cobro[cupon]'] = cupon.trim().toUpperCase();
      }
      return (await enviarFormulario<{ data: Entregado }>(`/mostrador/retiros/${retiro.id}/entregar`, campos)).data;
    },
    { invalidar: [['mostrador', 'retiros'], ['mostrador', 'caja']], exito: `Guía ${retiro.numero} entregada.`, alTerminar: onListo },
  );

  return (
    <Modal
      abierto
      lateral
      ancho="max-w-2xl"
      titulo={`Entregar guía ${retiro.numero}`}
      onCerrar={onCerrar}
      pie={
        <Boton icono="check" cargando={g.isPending} disabled={!retiro.disponible || faltan.length > 0 || !nombre.trim() || !doc.trim()} onClick={() => g.mutate(undefined)}>
          Confirmar entrega
        </Boton>
      }
    >
      <div className="space-y-5">
        {g.errores.guia && <Aviso>{g.errores.guia}</Aviso>}
        {!retiro.disponible && <Aviso tono="alerta">Todavía no llegó a la sucursal (estado {retiro.estado}): no se puede entregar.</Aviso>}
        {retiro.asegurado && (
          <Aviso tono="info">
            Envío asegurado: solo lo retira el destinatario{retiro.destinatario.documento ? ` (CI ${retiro.destinatario.documento})` : ''}. Verificá el carnet.
          </Aviso>
        )}
        <div className="grid grid-cols-2 gap-3 text-sm">
          <div>
            <span className="text-tenue">Destinatario</span>
            <p className="font-medium">{retiro.destinatario.nombre ?? '—'}</p>
          </div>
          <div>
            <span className="text-tenue">CI / celular</span>
            <p className="font-medium">{[retiro.destinatario.documento, retiro.destinatario.telefono].filter(Boolean).join(' · ') || '—'}</p>
          </div>
        </div>

        <section className="space-y-2">
          <h3 className="font-semibold">
            Piezas leídas ({leidas.length}/{retiro.piezas.length})
          </h3>
          <form
            className="flex gap-2"
            onSubmit={(e) => {
              e.preventDefault();
              leer();
            }}
          >
            <div className="flex-1">
              <Campo etiqueta="Escaneá o escribí el código de la pieza" value={lectura} onChange={(e) => setLectura(e.target.value)} error={malLeida ? `${malLeida} no es de esta guía.` : g.errores.piezas} />
            </div>
            <Boton type="submit" variante="secundario" icono="barcode_reader" className="self-end">
              Leer
            </Boton>
          </form>
          <ul className="space-y-1">
            {retiro.piezas.map((p) => (
              <li key={p} className="flex items-center gap-2 text-sm">
                <Icono nombre={leidas.includes(p) ? 'check_circle' : 'radio_button_unchecked'} className={leidas.includes(p) ? 'text-exito' : 'text-tenue'} />
                <span className="font-mono">{p}</span>
              </li>
            ))}
          </ul>
          {faltan.length > 0 && (
            <Boton type="button" variante="fantasma" icono="done_all" onClick={() => setLeidas(retiro.piezas)}>
              Marcar todas como leídas
            </Boton>
          )}
        </section>

        <section className="space-y-3">
          <h3 className="font-semibold">Quién retira</h3>
          <Grilla>
            <Campo etiqueta="Nombre de quien recibe *" value={nombre} onChange={(e) => setNombre(e.target.value)} error={g.errores.receptor_nombre} />
            <Campo etiqueta="CI presentado *" value={doc} onChange={(e) => setDoc(e.target.value)} error={g.errores.receptor_doc} />
          </Grilla>
          <Campo etiqueta="Parentesco" value={parentesco} onChange={(e) => setParentesco(e.target.value)} placeholder="Si no es el destinatario" />
          <label className="block space-y-1">
            <span className="text-sm font-medium">Foto de quien retira</span>
            <input type="file" accept="image/*" capture="user" className="block w-full text-sm" onChange={(e) => setFoto(e.target.files?.[0] ?? null)} />
            {g.errores.foto && <span className="text-xs text-peligro">{g.errores.foto}</span>}
          </label>
          <Firma onCambiar={setFirma} />
        </section>

        {total > 0 && (
          <section className="space-y-3">
            <h3 className="font-semibold">Cobro pendiente: {bs(total)}</h3>
            <ul className="text-sm">
              {Object.entries(retiro.por_cobrar).map(([c, v]) => (
                <li key={c} className="flex justify-between">
                  <span>{CONCEPTOS[c] ?? c}</span>
                  <span>{bs(v)}</span>
                </li>
              ))}
            </ul>
            <Grilla>
              <Selector etiqueta="Medio de pago" opciones={MEDIOS} value={medio} onChange={(e) => setMedio(e.target.value)} error={g.errores['cobro.medio']} />
              {medio === 'EFECTIVO' ? (
                <Campo etiqueta="Recibido (Bs)" type="number" min={0} step="0.01" value={recibido} onChange={(e) => setRecibido(e.target.value)} error={g.errores['cobro.recibido']} />
              ) : (
                <Campo etiqueta="Referencia del QR" value={referencia} onChange={(e) => setReferencia(e.target.value)} error={g.errores['cobro.referencia']} />
              )}
            </Grilla>
            {cambio != null && cambio >= 0 && (
              <p className="text-lg">
                Cambio: <b>{bs(cambio)}</b>
              </p>
            )}
            {'FLETE' in retiro.por_cobrar && <Campo etiqueta="Cupón (paga el flete)" value={cupon} onChange={(e) => setCupon(e.target.value)} error={g.errores['cobro.cupon']} />}
            <Grilla>
              <Campo etiqueta="NIT / CI para la factura" value={nit} onChange={(e) => setNit(e.target.value)} placeholder="Si no, los de quien retira" />
              <Campo etiqueta="Razón social" value={razon} onChange={(e) => setRazon(e.target.value)} />
            </Grilla>
          </section>
        )}

        <AreaTexto etiqueta="Observaciones" value={obs} onChange={(e) => setObs(e.target.value)} rows={2} />
        <Interruptor etiqueta="Enviar constancia por WhatsApp" checked={constancia} onChange={setConstancia} />
      </div>
    </Modal>
  );
}

function Constancia({ datos: d, onCerrar }: { datos: Entregado; onCerrar: () => void }) {
  const c = d.constancia;
  return (
    <Modal
      abierto
      titulo="Entrega registrada"
      onCerrar={onCerrar}
      pie={
        <div className="flex gap-2">
          <Boton variante="secundario" icono="print" onClick={() => window.print()}>
            Imprimir constancia
          </Boton>
          <Boton onClick={onCerrar}>Nueva atención</Boton>
        </div>
      }
    >
      <div className="space-y-3 text-sm">
        <div className="flex items-center gap-3 text-exito">
          <Icono nombre="check_circle" className="text-4xl" />
          <p className="text-base font-semibold">
            Guía {c.guia} entregada a {c.entregado_a}
          </p>
        </div>
        <p>
          CI {c.documento}
          {c.parentesco ? ` · ${c.parentesco}` : ''} · {c.sucursal} · atendió {c.atendido_por}
        </p>
        <p className="font-mono text-xs">{c.piezas.join(', ')}</p>
        {d.cobros.length > 0 && (
          <ul>
            {d.cobros.map((p, i) => (
              <li key={i} className="flex justify-between">
                <span>
                  {CONCEPTOS[p.concepto] ?? p.concepto} ({p.medio === 'QR' ? 'QR' : p.medio === 'CUPON' ? 'cupón' : 'efectivo'})
                </span>
                <span>{bs(p.importe)}</span>
              </li>
            ))}
          </ul>
        )}
        {d.cambio != null && (
          <p className="text-lg">
            Cambio: <b>{bs(d.cambio)}</b>
          </p>
        )}
        {!d.cobros.length && <Vacio icono="money_off" texto="No había nada por cobrar." />}
      </div>
    </Modal>
  );
}
