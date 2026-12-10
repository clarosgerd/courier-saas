import { useState, type FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import { textoDireccion, useCatalogos, useDirecciones } from '@/api/catalogos';
import { Opcion, erroresDe } from '@/pantallas/enviar/comun';
import { cuerpoDireccion, DIRECCION_VACIA, FormDireccion, type DireccionNueva } from '@/ui/FormDireccion';
import { PagoQr, type CobroQr } from '@/ui/PagoQr';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Selector } from '@comun/ui/campos';
import { bs, diaCorto, hoy } from '@comun/ui/formato';

type Datos = {
  puede: boolean;
  motivo: string | null;
  original: { id: string; numero: string; servicio: string | null; destinatario: string | null; destino: string | null; entregada_en: string | null };
  piezas: { codigo: string; tipo_embalaje: string | null; peso_kg: number; descripcion: string | null }[];
  devuelve: {
    nombre: string | null;
    celular: string | null;
    direccion: { ciudad_id: number; calle: string; numero: string | null; zona_barrio: string | null; referencia: string | null; lat: number; lng: number } | null;
  };
  destino_sugerido: { direccion_id: string; alias: string | null } | null;
  servicio_id: string | null;
};
type Creada = {
  guia: { id: string; numero: string; estado: string; total: number; medio_pago: string; guia_original: string };
  recojo: { solicitud_id: string; desde: string; hasta: string } | null;
  qr: CobroQr | null;
};

const FRANJAS = [
  { codigo: 'MANANA', texto: 'Mañana', desde: '09:00', hasta: '12:00' },
  { codigo: 'TARDE', texto: 'Tarde', desde: '14:00', hasta: '18:00' },
] as const;

/** Mañana (el recojo de una devolución se pide desde el día siguiente). */
const manana = () => {
  const d = new Date(`${hoy()}T12:00:00`);
  d.setDate(d.getDate() + 1);
  return d.toISOString().slice(0, 10);
};

/**
 * CLI-17 · Crear devolución de un envío entregado: qué piezas vuelven, quién paga, dónde se recoge
 * (la dirección de entrega, prellenada, o la deja en una sucursal) y a dónde vuelve. Al crearla: el
 * QR si la pago yo, y "Enviar enlace por WhatsApp" al que devuelve.
 */
export function Devolucion() {
  const { guia = '' } = useParams();
  const q = useQuery({
    queryKey: ['devolucion', guia],
    queryFn: async () => (await datos(api.GET('/cli/envios/{guia}/devolucion', { params: { path: { guia } } }))).data as unknown as Datos,
  });
  const [creada, setCreada] = useState<Creada | null>(null);

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  return (
    <div className="mx-auto max-w-3xl space-y-5">
      <Link to={`/envios/${guia}`} className="inline-flex items-center gap-1 text-sm font-semibold text-marca-texto hover:underline">
        <Icono nombre="arrow_back" /> Guía {q.data.original.numero}
      </Link>
      <div>
        <h1 className="text-2xl font-bold">Crear devolución</h1>
        <p className="text-sm text-tenue">
          De la guía {q.data.original.numero}
          {q.data.original.destinatario && ` · entregada a ${q.data.original.destinatario}`}
          {q.data.original.entregada_en && ` el ${diaCorto(q.data.original.entregada_en)}`}
        </p>
      </div>
      {!q.data.puede ? <Aviso tono="info">{q.data.motivo}</Aviso> : creada ? <Hecha c={creada} /> : <Formulario d={q.data} guia={guia} onCreada={setCreada} />}
    </div>
  );
}

function Formulario({ d, guia, onCreada }: { d: Datos; guia: string; onCreada: (c: Creada) => void }) {
  const catalogos = useCatalogos();
  const mias = useDirecciones();
  const [piezas, setPiezas] = useState<string[]>(d.piezas.map((p) => p.codigo));
  const [paga, setPaga] = useState<'REMITENTE' | 'DEVUELVE'>('REMITENTE');
  const [nombre, setNombre] = useState(d.devuelve.nombre ?? '');
  const [celular, setCelular] = useState(d.devuelve.celular ?? '');
  const [modo, setModo] = useState<'DIRECCION' | 'SUCURSAL'>('DIRECCION');
  const [direccion, setDireccion] = useState<DireccionNueva>(() =>
    d.devuelve.direccion
      ? {
          ...DIRECCION_VACIA,
          ciudad_id: String(d.devuelve.direccion.ciudad_id),
          calle: d.devuelve.direccion.calle ?? '',
          numero: d.devuelve.direccion.numero ?? '',
          zona_barrio: d.devuelve.direccion.zona_barrio ?? '',
          referencia: d.devuelve.direccion.referencia ?? '',
          lat: d.devuelve.direccion.lat,
          lng: d.devuelve.direccion.lng,
        }
      : DIRECCION_VACIA,
  );
  const [fecha, setFecha] = useState(manana());
  const [franja, setFranja] = useState<(typeof FRANJAS)[number]['codigo']>('MANANA');
  const [nota, setNota] = useState('');
  const [sucursalRecojo, setSucursalRecojo] = useState('');
  const [destino, setDestino] = useState<'DIRECCION' | 'SUCURSAL'>('DIRECCION');
  const [direccionDestino, setDireccionDestino] = useState(d.destino_sugerido?.direccion_id ? String(d.destino_sugerido.direccion_id) : '');
  const [sucursalDestino, setSucursalDestino] = useState('');
  const [motivo, setMotivo] = useState('');

  const crear = useGuardar(
    async () => {
      const f = FRANJAS.find((x) => x.codigo === franja)!;
      const cuerpo = {
        paga,
        piezas,
        devuelve: { nombre, celular, ...(modo === 'DIRECCION' ? { direccion: cuerpoDireccion(direccion) } : {}) },
        recojo: modo === 'DIRECCION' ? { modo, fecha, desde: f.desde, hasta: f.hasta, nota: nota || undefined } : { modo, sucursal_id: Number(sucursalRecojo) || undefined },
        destino: destino === 'DIRECCION' ? { direccion_id: Number(direccionDestino) || undefined } : { sucursal_id: Number(sucursalDestino) || undefined },
        motivo: motivo || undefined,
      };
      return (await datos(api.POST('/cli/envios/{guia}/devolucion', { params: { path: { guia } }, body: cuerpo as never }))) as unknown as { data: Creada };
    },
    { invalidar: [['envios'], ['envio', guia], ['recojos']], exito: (r) => `Creamos la devolución ${r.data.guia.numero}`, alTerminar: (r) => onCreada(r.data) },
  );
  const e = crear.errores;
  const enviar = (ev: FormEvent) => {
    ev.preventDefault();
    crear.mutate(undefined);
  };
  const sucursales = (catalogos.data?.sucursales ?? []).map((s) => ({ valor: s.id, texto: `${s.nombre} · ${s.direccion}` }));
  const errorGeneral = e.guia ?? e.recojo ?? e.servicio_id;

  return (
    <form onSubmit={enviar} className="space-y-5" noValidate>
      <Panel titulo="Qué vuelve">
        {d.piezas.length > 1 && <p className="mb-2 text-sm text-tenue">Marca las piezas que se devuelven.</p>}
        <ul className="space-y-2">
          {d.piezas.map((p) => (
            <li key={p.codigo}>
              <label className="flex items-center gap-3 text-sm">
                <input
                  type="checkbox"
                  checked={piezas.includes(p.codigo)}
                  disabled={d.piezas.length === 1}
                  onChange={(ev) => setPiezas(ev.target.checked ? [...piezas, p.codigo] : piezas.filter((c) => c !== p.codigo))}
                />
                <span>
                  <b>{p.codigo}</b> · {p.descripcion || p.tipo_embalaje || 'Pieza'} · {p.peso_kg} kg
                </span>
              </label>
            </li>
          ))}
        </ul>
        {e.piezas && <p className="mt-1 text-xs text-peligro">{e.piezas}</p>}
        <div className="mt-4" />
        <AreaTexto etiqueta="Motivo (opcional)" name="motivo" rows={2} value={motivo} onChange={(ev) => setMotivo(ev.target.value)} error={e.motivo} maxLength={300} />
      </Panel>

      <Panel titulo="Quién devuelve">
        <Grilla>
          <Campo etiqueta="Nombre" name="devuelve_nombre" value={nombre} onChange={(ev) => setNombre(ev.target.value)} error={e['devuelve.nombre']} />
          <Campo etiqueta="Celular" name="devuelve_celular" value={celular} onChange={(ev) => setCelular(ev.target.value)} error={e['devuelve.celular']} />
        </Grilla>
        <div className="mt-4 grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Quién paga">
          <Opcion nombre="paga" elegida={paga === 'REMITENTE'} onElegir={() => setPaga('REMITENTE')} icono="account_balance_wallet" titulo="La pago yo" detalle="A crédito si tienes, si no con QR" />
          <Opcion nombre="paga" elegida={paga === 'DEVUELVE'} onElegir={() => setPaga('DEVUELVE')} icono="payments" titulo="La paga quien devuelve" detalle="Al mensajero en el recojo" />
        </div>
      </Panel>

      <Panel titulo="Dónde lo recogemos">
        <div className="mb-4 grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Recojo">
          <Opcion
            nombre="recojo_modo"
            elegida={modo === 'DIRECCION'}
            onElegir={() => setModo('DIRECCION')}
            icono="local_shipping"
            titulo="Pasamos a buscarlo"
            detalle="En la dirección de quien devuelve"
          />
          <Opcion nombre="recojo_modo" elegida={modo === 'SUCURSAL'} onElegir={() => setModo('SUCURSAL')} icono="storefront" titulo="Lo deja en una sucursal" />
        </div>
        {modo === 'DIRECCION' ? (
          <div className="space-y-4">
            <FormDireccion valor={direccion} onChange={setDireccion} errores={erroresDe(e, 'devuelve.direccion.')} />
            <Grilla>
              <Campo etiqueta="Día del recojo" name="recojo_fecha" type="date" min={manana()} value={fecha} onChange={(ev) => setFecha(ev.target.value)} error={e['recojo.fecha']} />
              <Selector
                etiqueta="Horario"
                name="recojo_franja"
                value={franja}
                onChange={(ev) => setFranja(ev.target.value as typeof franja)}
                error={e['recojo.desde'] ?? e['recojo.hasta']}
                opciones={FRANJAS.map((f) => ({ valor: f.codigo, texto: `${f.texto} (${f.desde} a ${f.hasta})` }))}
              />
            </Grilla>
            <Campo etiqueta="Nota para el mensajero (opcional)" name="recojo_nota" value={nota} onChange={(ev) => setNota(ev.target.value)} error={e['recojo.nota']} />
          </div>
        ) : (
          <Selector
            etiqueta="Sucursal donde lo deja"
            name="recojo_sucursal"
            value={sucursalRecojo}
            onChange={(ev) => setSucursalRecojo(ev.target.value)}
            error={e['recojo.sucursal_id']}
            vacio="Elige la sucursal"
            opciones={sucursales}
          />
        )}
      </Panel>

      <Panel titulo="A dónde vuelve">
        <div className="mb-4 grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Destino">
          <Opcion nombre="destino" elegida={destino === 'DIRECCION'} onElegir={() => setDestino('DIRECCION')} icono="home_pin" titulo="A una de mis direcciones" />
          <Opcion nombre="destino" elegida={destino === 'SUCURSAL'} onElegir={() => setDestino('SUCURSAL')} icono="storefront" titulo="La retiro en una sucursal" />
        </div>
        {destino === 'DIRECCION' ? (
          <Selector
            etiqueta="Mi dirección"
            name="destino_direccion"
            value={direccionDestino}
            onChange={(ev) => setDireccionDestino(ev.target.value)}
            error={e['destino.direccion_id']}
            vacio="Elige la dirección"
            opciones={(mias.data ?? []).map((m) => ({ valor: String(m.id), texto: `${m.alias ? `${m.alias} · ` : ''}${textoDireccion(m)}` }))}
          />
        ) : (
          <Selector
            etiqueta="Sucursal donde la retiro"
            name="destino_sucursal"
            value={sucursalDestino}
            onChange={(ev) => setSucursalDestino(ev.target.value)}
            error={e['destino.sucursal_id']}
            vacio="Elige la sucursal"
            opciones={sucursales}
          />
        )}
      </Panel>

      {errorGeneral && <Aviso>{errorGeneral}</Aviso>}
      <div className="flex justify-end">
        <Boton type="submit" icono="assignment_return" cargando={crear.isPending}>
          Crear devolución
        </Boton>
      </div>
    </form>
  );
}

/** La devolución creada: recojo, pago (QR si corresponde), etiquetas y el enlace por WhatsApp. */
function Hecha({ c }: { c: Creada }) {
  const navigate = useNavigate();
  const avisar = useAviso();
  const [enviando, setEnviando] = useState(false);
  const g = c.guia;
  const enlace = async () => {
    setEnviando(true);
    try {
      const r = (await datos(api.POST('/cli/envios/{guia}/enviar-enlace', { params: { path: { guia: g.id } } }))) as unknown as { message: string };
      avisar(r.message);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setEnviando(false);
    }
  };
  const consultar = async () => (await datos(api.GET('/cli/envios/{guia}/qr', { params: { path: { guia: g.id } } }))).data as unknown as CobroQr;
  const regenerar = async () => (await datos(api.POST('/cli/envios/{guia}/qr', { params: { path: { guia: g.id } } }))).data as unknown as CobroQr;

  return (
    <div className="space-y-5">
      <Panel>
        <div className="flex flex-col items-center gap-2 py-2 text-center">
          <span className="grid size-14 place-items-center rounded-full bg-exito/10 text-exito">
            <Icono nombre="assignment_return" className="text-3xl" />
          </span>
          <b className="text-lg">Devolución {g.numero}</b>
          <p className="text-sm text-tenue">
            {c.recojo ? `Recojo el ${diaCorto(c.recojo.desde)} de ${c.recojo.desde.slice(11, 16)} a ${c.recojo.hasta.slice(11, 16)}` : 'Quien devuelve lo deja en la sucursal'} · {bs(g.total)}
            {g.medio_pago === 'CREDITO' && ' a tu crédito'}
            {g.medio_pago === 'MENSAJERO' && ' (lo paga quien devuelve)'}
          </p>
          <p className="max-w-md text-xs text-tenue">El mensajero lleva las etiquetas: quien devuelve no necesita imprimir nada.</p>
          <div className="mt-2 flex flex-wrap justify-center gap-2">
            <Boton icono="chat" cargando={enviando} onClick={enlace}>
              Enviar enlace por WhatsApp
            </Boton>
            <Boton variante="secundario" icono="print" onClick={() => descargar(`/cli/envios/${g.id}/etiquetas`, `etiquetas-${g.numero}.pdf`).catch((e: Error) => avisar(e.message, 'peligro'))}>
              Etiquetas
            </Boton>
            <Boton variante="secundario" icono="visibility" onClick={() => navigate(`/envios/${g.id}`)}>
              Ver la devolución
            </Boton>
          </div>
        </div>
      </Panel>
      {c.qr && (
        <Panel titulo="Paga con QR" subtitulo="Escanéalo desde la app de tu banco">
          <PagoQr clave={['qr-guia', g.id]} inicial={c.qr} consultar={consultar} regenerar={regenerar} />
        </Panel>
      )}
    </div>
  );
}
