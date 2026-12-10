import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import { useMensajeros, useSucursalesParaElegir } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, entero } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type EstadoLote = 'BORRADOR' | 'EN_IMPRENTA' | 'RECIBIDO' | 'ANULADO';
type EstadoRollo = 'EN_ALMACEN' | 'ASIGNADO' | 'AGOTADO' | 'PERDIDO' | 'ANULADO';
type Rollo = {
  id: number;
  codigo: string;
  lote_id: number;
  desde: string;
  hasta: string;
  estado: EstadoRollo;
  usados: number;
  disponibles: number;
  total: number;
  asignado_a: { tipo: 'MENSAJERO' | 'SUCURSAL'; id: number; nombre: string } | null;
  asignado_en: string | null;
  observacion: string | null;
};
type Lote = {
  id: number;
  numero: number;
  formato: string;
  serie_desde: number;
  serie_hasta: number;
  cantidad: number;
  por_rollo: number;
  primer_codigo: string;
  ultimo_codigo: string;
  proveedor: string | null;
  costo_total: number | null;
  estado: EstadoLote;
  creado_en: string;
  enviado_en: string | null;
  recibido_en: string | null;
  observaciones: string | null;
  rollos: { total: number; en_almacen: number; asignados: number; agotados: number; perdidos: number };
  usados: number;
  disponibles: number;
  rollos_detalle?: Rollo[];
};
type Consumo = { lotes: Lote[]; rollos_en_almacen: number; rollos_minimos: number; alerta: string | null };
type Pestana = 'lotes' | 'rollos';

const ESTADOS_LOTE: Record<EstadoLote, { texto: string; tono: 'gris' | 'amarillo' | 'verde' | 'rojo' }> = {
  BORRADOR: { texto: 'Borrador', tono: 'gris' },
  EN_IMPRENTA: { texto: 'En imprenta', tono: 'amarillo' },
  RECIBIDO: { texto: 'Recibido', tono: 'verde' },
  ANULADO: { texto: 'Anulado', tono: 'rojo' },
};
const ESTADOS_ROLLO: Record<EstadoRollo, { texto: string; tono: 'azul' | 'verde' | 'gris' | 'rojo' }> = {
  EN_ALMACEN: { texto: 'En almacén', tono: 'azul' },
  ASIGNADO: { texto: 'Asignado', tono: 'verde' },
  AGOTADO: { texto: 'Agotado', tono: 'gris' },
  PERDIDO: { texto: 'Perdido', tono: 'rojo' },
  ANULADO: { texto: 'Anulado', tono: 'rojo' },
};
const FORMATOS = [
  { valor: '10X5', texto: '10 × 5 cm' },
  { valor: '10X10', texto: '10 × 10 cm' },
  { valor: '10X15', texto: '10 × 15 cm' },
];
const fechaHora = (iso: string | null) => (iso ? `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)} ${iso.slice(11, 16)}` : '—');
const opciones = <T extends string>(r: Record<T, { texto: string }>) => (Object.keys(r) as T[]).map((valor) => ({ valor, texto: r[valor].texto }));

/** ADM-27 Stickers prenumerados: pedidos a la imprenta por lote, rollos en almacén y su asignación a mensajeros o sucursales. */
export function Stickers() {
  const [pestana, setPestana] = useState<Pestana>('lotes');
  const consumo = useQuery({ queryKey: ['stickers', 'consumo'], queryFn: async () => (await datos(api.GET('/admin/stickers/consumo'))).data as unknown as Consumo });
  const c = consumo.data;
  const disponibles = c?.lotes.reduce((s, l) => s + l.disponibles, 0);
  return (
    <>
      <Encabezado titulo="Stickers prenumerados" subtitulo="Etiquetas con código propio que se pegan en el bulto y se vinculan a la guía al escanearlas." />
      {c?.alerta && (
        <div className="mb-4">
          <Aviso tono="alerta">{c.alerta}</Aviso>
        </div>
      )}
      <div className="mb-4 grid gap-4 sm:grid-cols-3">
        <Kpi
          etiqueta="Rollos en almacén"
          valor={c ? entero(c.rollos_en_almacen) : '—'}
          detalle={c ? `Mínimo: ${c.rollos_minimos}` : undefined}
          icono="inventory_2"
          tono={c?.alerta ? 'rojo' : 'verde'}
        />
        <Kpi etiqueta="Stickers disponibles" valor={disponibles != null ? entero(disponibles) : '—'} icono="label" tono="azul" />
        <Kpi etiqueta="Stickers usados" valor={c ? entero(c.lotes.reduce((s, l) => s + l.usados, 0)) : '—'} icono="qr_code_scanner" tono="naranja" />
      </div>
      <Pestanas<Pestana>
        actual={pestana}
        onCambiar={setPestana}
        pestanas={[
          { valor: 'lotes', texto: 'Pedidos a la imprenta' },
          { valor: 'rollos', texto: 'Rollos' },
        ]}
      />
      {pestana === 'lotes' ? <Lotes /> : <Rollos />}
    </>
  );
}

function Lotes() {
  const [estado, setEstado] = useState('');
  const [nuevo, setNuevo] = useState(false);
  const [abierto, setAbierto] = useState<number | null>(null);
  const lista = useQuery({
    queryKey: ['stickers', 'lotes', estado],
    queryFn: async () => (await datos(api.GET('/admin/stickers/lotes', { params: { query: (estado ? { estado } : {}) as never } }))).data as unknown as Lote[],
  });
  return (
    <Panel
      accion={
        <Boton icono="add" onClick={() => setNuevo(true)}>
          Nuevo pedido
        </Boton>
      }
    >
      <div className="mb-4 w-56">
        <Selector etiqueta="Estado" vacio="Todos" opciones={opciones(ESTADOS_LOTE)} value={estado} onChange={(e) => setEstado(e.target.value)} />
      </div>
      {lista.isLoading ? (
        <Cargando />
      ) : (
        <Tabla
          filas={lista.data ?? []}
          clave={(l) => l.id}
          onFila={(l) => setAbierto(l.id)}
          vacio="Todavía no se pidieron stickers."
          columnas={[
            {
              titulo: 'Lote',
              celda: (l) => (
                <div>
                  <b>N° {l.numero}</b> <span className="text-xs text-tenue">· {FORMATOS.find((f) => f.valor === l.formato)?.texto ?? l.formato}</span>
                  <div className="font-mono text-xs text-tenue">
                    {l.primer_codigo} a {l.ultimo_codigo}
                  </div>
                </div>
              ),
            },
            {
              titulo: 'Cantidad',
              celda: (l) => (
                <div>
                  {entero(l.cantidad)}
                  <div className="text-xs text-tenue">{entero(l.por_rollo)} por rollo</div>
                </div>
              ),
            },
            { titulo: 'Imprenta', celda: (l) => l.proveedor ?? '—' },
            { titulo: 'Rollos', celda: (l) => (l.rollos.total ? `${l.rollos.en_almacen} en almacén · ${l.rollos.asignados} asignados` : '—') },
            { titulo: 'Usados', celda: (l) => (l.estado === 'RECIBIDO' ? `${entero(l.usados)} de ${entero(l.cantidad)}` : '—') },
            { titulo: 'Estado', celda: (l) => <Insignia tono={ESTADOS_LOTE[l.estado].tono}>{ESTADOS_LOTE[l.estado].texto}</Insignia> },
          ]}
        />
      )}
      {nuevo && <NuevoLote onCerrar={() => setNuevo(false)} onCreado={(id) => setAbierto(id)} />}
      {abierto && <FichaLote id={abierto} onCerrar={() => setAbierto(null)} />}
    </Panel>
  );
}

function NuevoLote({ onCerrar, onCreado }: { onCerrar: () => void; onCreado: (id: number) => void }) {
  const [f, setF] = useState({ formato: '10X10', cantidad: '5000', por_rollo: '500', proveedor: '', costo_total: '', observaciones: '' });
  const [cantidad, setCantidad] = useState(5000);
  useEffect(() => {
    const t = setTimeout(() => setCantidad(Number(f.cantidad) || 0), 300);
    return () => clearTimeout(t);
  }, [f.cantidad]);
  const propuesta = useQuery({
    queryKey: ['stickers', 'propuesta', cantidad],
    enabled: cantidad >= 1,
    queryFn: async () => (await datos(api.GET('/admin/stickers/lotes/propuesta', { params: { query: { cantidad } as never } }))).data as unknown as { primer_codigo: string; ultimo_codigo: string },
  });
  const guardar = useGuardar(
    async () =>
      datos(
        api.POST('/admin/stickers/lotes', {
          body: {
            formato: f.formato,
            cantidad: Number(f.cantidad),
            por_rollo: Number(f.por_rollo),
            proveedor: f.proveedor.trim() || null,
            costo_total: f.costo_total === '' ? null : Number(f.costo_total),
            observaciones: f.observaciones.trim() || null,
          } as never,
        }),
      ),
    {
      invalidar: [['stickers']],
      exito: 'Pedido creado en borrador.',
      alTerminar: (r) => {
        onCerrar();
        onCreado((r as unknown as { data: Lote }).data.id);
      },
    },
  );
  const e = guardar.errores;
  const rollos = Number(f.por_rollo) > 0 ? Math.ceil(Number(f.cantidad) / Number(f.por_rollo)) : 0;
  return (
    <Modal
      abierto
      titulo="Nuevo pedido de stickers"
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
          Crear pedido
        </Boton>
      }
    >
      <div className="space-y-4">
        <Grilla columnas={3}>
          <Selector etiqueta="Formato" opciones={FORMATOS} value={f.formato} onChange={(ev) => setF({ ...f, formato: ev.target.value })} error={e.formato} />
          <Campo etiqueta="Cantidad *" type="number" min={1} value={f.cantidad} onChange={(ev) => setF({ ...f, cantidad: ev.target.value })} error={e.cantidad} />
          <Campo etiqueta="Por rollo *" type="number" min={1} value={f.por_rollo} onChange={(ev) => setF({ ...f, por_rollo: ev.target.value })} error={e.por_rollo} />
        </Grilla>
        {propuesta.data && Number(f.cantidad) > 0 && (
          <Aviso tono="info">
            Del <b className="font-mono">{propuesta.data.primer_codigo}</b> al <b className="font-mono">{propuesta.data.ultimo_codigo}</b>, en {entero(rollos)} rollos.
          </Aviso>
        )}
        <Grilla>
          <Campo etiqueta="Imprenta" value={f.proveedor} onChange={(ev) => setF({ ...f, proveedor: ev.target.value })} error={e.proveedor} />
          <Campo etiqueta="Costo total (Bs)" type="number" min={0} step="0.01" value={f.costo_total} onChange={(ev) => setF({ ...f, costo_total: ev.target.value })} error={e.costo_total} />
        </Grilla>
        <AreaTexto etiqueta="Observaciones" rows={2} value={f.observaciones} onChange={(ev) => setF({ ...f, observaciones: ev.target.value })} error={e.observaciones} />
      </div>
    </Modal>
  );
}

function FichaLote({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const avisar = useAviso();
  const [anulando, setAnulando] = useState(false);
  const [bajando, setBajando] = useState<string | null>(null);
  const q = useQuery({
    queryKey: ['stickers', 'lote', id],
    queryFn: async () => (await datos(api.GET('/admin/stickers/lotes/{lote}', { params: { path: { lote: id } as never } }))).data as unknown as Lote,
  });
  const ruta = { params: { path: { lote: id } as never } };
  const enviar = useGuardar(async () => datos(api.POST('/admin/stickers/lotes/{lote}/enviar', ruta)), { invalidar: [['stickers']], exito: 'Pedido enviado a la imprenta.' });
  const recibir = useGuardar(async () => datos(api.POST('/admin/stickers/lotes/{lote}/recibir', ruta)), { invalidar: [['stickers']], exito: 'Lote recibido: sus rollos quedaron en almacén.' });
  const anular = useGuardar(async (motivo: string) => datos(api.POST('/admin/stickers/lotes/{lote}/anular', { ...ruta, body: { motivo } as never })), {
    invalidar: [['stickers']],
    exito: 'Pedido anulado.',
    alTerminar: () => setAnulando(false),
  });
  const bajar = async (que: 'archivo' | 'vista-previa' | 'nucleos', nombre: string) => {
    setBajando(que);
    try {
      await descargar(`/admin/stickers/lotes/${id}/${que}`, nombre);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setBajando(null);
    }
  };
  const l = q.data;
  return (
    <Modal abierto lateral ancho="max-w-2xl" titulo={l ? `Lote N° ${l.numero}` : 'Lote'} onCerrar={onCerrar}>
      {!l ? (
        <Cargando />
      ) : (
        <div className="space-y-5">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <div className="font-mono text-sm">
                {l.primer_codigo} a {l.ultimo_codigo}
              </div>
              <div className="text-sm text-tenue">
                {entero(l.cantidad)} stickers de {FORMATOS.find((f) => f.valor === l.formato)?.texto} · {entero(l.por_rollo)} por rollo
                {l.proveedor && ` · ${l.proveedor}`}
                {l.costo_total != null && ` · ${bs(l.costo_total)}`}
              </div>
            </div>
            <Insignia tono={ESTADOS_LOTE[l.estado].tono}>{ESTADOS_LOTE[l.estado].texto}</Insignia>
          </div>
          <dl className="grid grid-cols-3 gap-2 text-sm">
            <div>
              <dt className="text-tenue">Pedido</dt>
              <dd>{fechaHora(l.creado_en)}</dd>
            </div>
            <div>
              <dt className="text-tenue">Enviado a imprenta</dt>
              <dd>{fechaHora(l.enviado_en)}</dd>
            </div>
            <div>
              <dt className="text-tenue">Recibido</dt>
              <dd>{fechaHora(l.recibido_en)}</dd>
            </div>
          </dl>
          {l.observaciones && <p className="whitespace-pre-wrap rounded-marca bg-fondo p-3 text-sm">{l.observaciones}</p>}

          <div className="flex flex-wrap gap-2">
            {l.estado !== 'ANULADO' && (
              <>
                <Boton variante="secundario" icono="visibility" cargando={bajando === 'vista-previa'} onClick={() => bajar('vista-previa', `sticker-lote-${l.numero}.pdf`)}>
                  Vista previa
                </Boton>
                <Boton variante="secundario" icono="download" cargando={bajando === 'archivo'} onClick={() => bajar('archivo', `stickers-lote-${l.numero}.xlsx`)}>
                  Archivo para la imprenta
                </Boton>
              </>
            )}
            {l.estado === 'RECIBIDO' && (
              <Boton variante="secundario" icono="print" cargando={bajando === 'nucleos'} onClick={() => bajar('nucleos', `nucleos-lote-${l.numero}.pdf`)}>
                Etiquetas de núcleo
              </Boton>
            )}
          </div>
          {(l.estado === 'BORRADOR' || l.estado === 'EN_IMPRENTA') && (
            <div className="flex flex-wrap justify-between gap-2 border-t border-borde pt-4">
              <Boton variante="fantasma" icono="block" onClick={() => setAnulando(true)}>
                Anular pedido
              </Boton>
              {l.estado === 'BORRADOR' ? (
                <Boton icono="send" cargando={enviar.isPending} onClick={() => enviar.mutate(undefined)}>
                  Enviar a la imprenta
                </Boton>
              ) : (
                <Boton icono="inventory" cargando={recibir.isPending} onClick={() => recibir.mutate(undefined)}>
                  Recibir lote
                </Boton>
              )}
            </div>
          )}

          {l.rollos_detalle && l.rollos_detalle.length > 0 && (
            <div>
              <h3 className="mb-2 text-sm font-bold">
                Rollos ({l.rollos.total}) · {entero(l.usados)} usados, {entero(l.disponibles)} disponibles
              </h3>
              <Tabla
                filas={l.rollos_detalle}
                clave={(r) => r.id}
                columnas={[
                  { titulo: 'Rollo', celda: (r) => <b>{r.codigo}</b> },
                  { titulo: 'Usados', celda: (r) => `${r.usados} de ${r.total}` },
                  { titulo: 'Asignado a', celda: (r) => r.asignado_a?.nombre ?? '—' },
                  { titulo: 'Estado', celda: (r) => <Insignia tono={ESTADOS_ROLLO[r.estado].tono}>{ESTADOS_ROLLO[r.estado].texto}</Insignia> },
                ]}
              />
            </div>
          )}
        </div>
      )}
      {anulando && l && (
        <DialogoTexto
          titulo={`Anular pedido N° ${l.numero}`}
          etiqueta="Motivo"
          textoBoton="Anular pedido"
          obligatorio
          peligro
          cargando={anular.isPending}
          error={anular.errores.motivo}
          onCerrar={() => setAnulando(false)}
          onAceptar={(m) => anular.mutate(m)}
        />
      )}
    </Modal>
  );
}

function Rollos() {
  const { puede } = useSesion();
  const mensajeros = useMensajeros(puede('usuario.gestionar'));
  const [f, setF] = useState({ estado: '', user_id: '' });
  const [asignando, setAsignando] = useState<Rollo | null>(null);
  const [perdiendo, setPerdiendo] = useState<Rollo | null>(null);
  const lista = useQuery({
    queryKey: ['stickers', 'rollos', f],
    queryFn: async () => (await datos(api.GET('/admin/stickers/rollos', { params: { query: Object.fromEntries(Object.entries(f).filter(([, v]) => v)) as never } }))).data as unknown as Rollo[],
  });
  const devolver = useGuardar(async (id: number) => datos(api.POST('/admin/stickers/rollos/{rollo}/devolver', { params: { path: { rollo: id } as never } })), {
    invalidar: [['stickers']],
    exito: 'Rollo devuelto al almacén.',
  });
  const perdido = useGuardar(
    async ({ id, observacion }: { id: number; observacion: string }) =>
      datos(api.POST('/admin/stickers/rollos/{rollo}/perdido', { params: { path: { rollo: id } as never }, body: { observacion: observacion || null } as never })),
    { invalidar: [['stickers']], exito: 'Rollo marcado como perdido: sus stickers sin usar quedaron anulados.', alTerminar: () => setPerdiendo(null) },
  );
  return (
    <Panel>
      <div className="mb-4 grid gap-3 sm:grid-cols-3">
        <Selector etiqueta="Estado" vacio="Todos" opciones={opciones(ESTADOS_ROLLO)} value={f.estado} onChange={(e) => setF({ ...f, estado: e.target.value })} />
        {mensajeros.data && (
          <Selector
            etiqueta="Mensajero"
            vacio="Todos"
            opciones={mensajeros.data.map((m) => ({ valor: String(m.id), texto: m.nombre }))}
            value={f.user_id}
            onChange={(e) => setF({ ...f, user_id: e.target.value })}
          />
        )}
      </div>
      {lista.isLoading ? (
        <Cargando />
      ) : (
        <Tabla
          filas={lista.data ?? []}
          clave={(r) => r.id}
          vacio="No hay rollos. Se crean al recibir un lote."
          columnas={[
            {
              titulo: 'Rollo',
              celda: (r) => (
                <div>
                  <b>{r.codigo}</b>
                  <div className="font-mono text-xs text-tenue">
                    {r.desde} a {r.hasta}
                  </div>
                </div>
              ),
            },
            { titulo: 'Usados', celda: (r) => `${r.usados} de ${r.total}` },
            {
              titulo: 'Asignado a',
              celda: (r) =>
                r.asignado_a ? (
                  <div>
                    {r.asignado_a.nombre}
                    <div className="text-xs text-tenue">
                      {r.asignado_a.tipo === 'MENSAJERO' ? 'Mensajero' : 'Sucursal'} · {fechaHora(r.asignado_en)}
                    </div>
                  </div>
                ) : (
                  '—'
                ),
            },
            { titulo: 'Estado', celda: (r) => <Insignia tono={ESTADOS_ROLLO[r.estado].tono}>{ESTADOS_ROLLO[r.estado].texto}</Insignia> },
            {
              titulo: '',
              celda: (r) =>
                (r.estado === 'EN_ALMACEN' || r.estado === 'ASIGNADO') && (
                  <span className="inline-flex">
                    <Boton variante="fantasma" icono="person_add" aria-label={`Asignar ${r.codigo}`} onClick={() => setAsignando(r)} />
                    {r.estado === 'ASIGNADO' && (
                      <Boton variante="fantasma" icono="undo" aria-label={`Devolver ${r.codigo}`} cargando={devolver.isPending && devolver.variables === r.id} onClick={() => devolver.mutate(r.id)} />
                    )}
                    <Boton variante="fantasma" icono="report" aria-label={`Marcar ${r.codigo} como perdido`} onClick={() => setPerdiendo(r)} />
                  </span>
                ),
            },
          ]}
        />
      )}
      {asignando && <AsignarRollo rollo={asignando} mensajeros={mensajeros.data} onCerrar={() => setAsignando(null)} />}
      {perdiendo && (
        <DialogoTexto
          titulo={`Rollo ${perdiendo.codigo} perdido`}
          etiqueta="Observación"
          textoBoton="Marcar perdido"
          peligro
          cargando={perdido.isPending}
          error={perdido.errores.observacion}
          onCerrar={() => setPerdiendo(null)}
          onAceptar={(observacion) => perdido.mutate({ id: perdiendo.id, observacion })}
        >
          <p className="mb-3 text-sm">Los {perdiendo.disponibles} stickers que no se usaron quedan anulados: si alguien intenta usarlos, el sistema los rechaza.</p>
        </DialogoTexto>
      )}
    </Panel>
  );
}

function AsignarRollo({ rollo, mensajeros, onCerrar }: { rollo: Rollo; mensajeros?: { id: number; nombre: string }[]; onCerrar: () => void }) {
  const sucursales = useSucursalesParaElegir();
  const [a, setA] = useState<'MENSAJERO' | 'SUCURSAL'>(mensajeros ? 'MENSAJERO' : 'SUCURSAL');
  const [valor, setValor] = useState('');
  const guardar = useGuardar(
    async () =>
      datos(
        api.POST('/admin/stickers/rollos/{rollo}/asignar', {
          params: { path: { rollo: rollo.id } as never },
          body: (a === 'MENSAJERO' ? { user_id: Number(valor) } : { sucursal_id: Number(valor) }) as never,
        }),
      ),
    { invalidar: [['stickers']], exito: `Rollo ${rollo.codigo} asignado.`, alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo={`Asignar rollo ${rollo.codigo}`}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} disabled={!valor} onClick={() => guardar.mutate(undefined)}>
          Asignar
        </Boton>
      }
    >
      <div className="space-y-4">
        <Selector
          etiqueta="Asignar a"
          opciones={[...(mensajeros ? [{ valor: 'MENSAJERO', texto: 'Un mensajero' }] : []), { valor: 'SUCURSAL', texto: 'Una sucursal (mostrador)' }]}
          value={a}
          onChange={(e) => {
            setA(e.target.value as 'MENSAJERO' | 'SUCURSAL');
            setValor('');
          }}
        />
        {a === 'MENSAJERO' ? (
          <Selector
            etiqueta="Mensajero"
            vacio="Elegí…"
            opciones={(mensajeros ?? []).map((m) => ({ valor: String(m.id), texto: m.nombre }))}
            value={valor}
            onChange={(e) => setValor(e.target.value)}
            error={guardar.errores.user_id}
          />
        ) : (
          <Selector
            etiqueta="Sucursal"
            vacio="Elegí…"
            opciones={sucursales.map((s) => ({ valor: String(s.id), texto: `${s.abreviatura} · ${s.nombre}` }))}
            value={valor}
            onChange={(e) => setValor(e.target.value)}
            error={guardar.errores.sucursal_id}
          />
        )}
        {rollo.asignado_a && <p className="text-sm text-tenue">Hoy lo tiene {rollo.asignado_a.nombre}: pasa al nuevo responsable.</p>}
      </div>
    </Modal>
  );
}
