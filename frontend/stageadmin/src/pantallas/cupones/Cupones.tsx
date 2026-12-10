import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import { useServicios } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, diaCorto, hoy } from '@comun/ui/formato';
import { Barras } from '@comun/ui/Graficos';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Tipo = 'SALDO' | 'ENVIO' | 'DESCUENTO';
type EstadoCupon = 'ACTIVO' | 'AGOTADO' | 'VENCIDO' | 'ANULADO';
type Cupon = {
  id: number;
  codigo: string;
  lote: string | null;
  tipo: Tipo;
  valor: number | null;
  porcentaje: number | null;
  envios_incluidos: number | null;
  valor_texto: string;
  cliente: { id: number; nombre: string } | null;
  nit: string | null;
  vigente_desde: string;
  vigente_hasta: string | null;
  usos: number;
  monto_usado: number;
  saldo: number | null;
  envios_restantes: number | null;
  avance: number | null;
  estado: EstadoCupon;
  modo_facturacion: 'VENTA' | 'USO' | 'DESCUENTO';
  restricciones: { servicio: string | null; peso_max_kg: number | null; monto_minimo: number; usos_max_por_cliente: number | null };
  descripcion: string | null;
};
type Detalle = Cupon & {
  precio_venta: number | null;
  factura_id: number | null;
  venta: { medio: string; importe: number; vendido_en: string; vendido_por: string | null } | null;
  motivo_anulacion: string | null;
  uso_por_dia: { fecha: string; monto: number; usos: number }[];
  usos_detalle: { id: number; fecha: string; guia: { id: number; numero: string }; cliente: string | null; monto: number; usuario: string | null; anulado: boolean; motivo_anulacion: string | null }[];
};
type Indicadores = { activos: number; monto_emitido: number; monto_usado: number; monto_usado_saldo: number; saldo_pendiente: number };

const TIPO: Record<Tipo, string> = { SALDO: 'Saldo en Bs', ENVIO: 'Envíos', DESCUENTO: 'Descuento' };
const ESTADO: Record<EstadoCupon, 'verde' | 'gris' | 'amarillo' | 'rojo'> = { ACTIVO: 'verde', AGOTADO: 'gris', VENCIDO: 'amarillo', ANULADO: 'rojo' };
const MODO: Record<string, string> = { VENTA: 'Se factura al venderlo', USO: 'Se factura cada envío', DESCUENTO: 'Rebaja la factura del envío' };

/** Barra de consumo (saldo o envíos). */
const Consumo = ({ c }: { c: Cupon }) =>
  c.avance == null ? (
    <span className="text-sm text-tenue">{c.usos} uso(s)</span>
  ) : (
    <div className="w-32">
      <div className="h-1.5 overflow-hidden rounded-full bg-fondo">
        <div className="h-full bg-marca" style={{ width: `${Math.min(100, c.avance * 100)}%` }} />
      </div>
      <small className="text-tenue">{c.tipo === 'SALDO' ? `quedan ${bs(c.saldo)}` : `quedan ${c.envios_restantes} de ${c.envios_incluidos}`}</small>
    </div>
  );

/** ADM-24 Cupones: saldo, envíos o descuento como forma de pago; emisión suelta o en lote. */
export function Cupones() {
  const [filtro, setFiltro] = useState({ q: '', tipo: '', estado: '', lote: '' });
  const [abierto, setAbierto] = useState<number | null>(null);
  const [nuevo, setNuevo] = useState<'uno' | 'lote' | null>(null);
  const q = useQuery({
    queryKey: ['cupones', filtro],
    queryFn: async () => {
      const query = Object.fromEntries(Object.entries(filtro).filter(([, v]) => v));
      return (await datos(api.GET('/admin/cupones', { params: { query: query as never } }))) as unknown as { data: Cupon[]; meta: Indicadores };
    },
  });
  const set = (k: keyof typeof filtro) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setFiltro({ ...filtro, [k]: e.target.value });
  const m = q.data?.meta;

  return (
    <>
      <Encabezado
        titulo="Cupones"
        subtitulo="Saldo prepagado, envíos incluidos o descuentos que el cliente usa como forma de pago."
        accion={
          <div className="flex gap-2">
            <Boton variante="secundario" icono="library_add" onClick={() => setNuevo('lote')}>
              Emitir lote
            </Boton>
            <Boton icono="add" onClick={() => setNuevo('uno')}>
              Nuevo cupón
            </Boton>
          </div>
        }
      />
      {m && (
        <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <Kpi icono="confirmation_number" etiqueta="Cupones activos" valor={String(m.activos)} />
          <Kpi icono="account_balance_wallet" etiqueta="Saldo emitido" valor={bs(m.monto_emitido)} />
          <Kpi icono="shopping_cart_checkout" etiqueta="Usado en envíos" valor={bs(m.monto_usado)} tono="verde" />
          <Kpi icono="hourglass_top" etiqueta="Saldo por usar" valor={bs(m.saldo_pendiente)} tono="naranja" />
        </div>
      )}
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_10rem_10rem_10rem]">
          <Campo etiqueta="Código" placeholder="Empieza con…" value={filtro.q} onChange={set('q')} />
          <Selector etiqueta="Tipo" value={filtro.tipo} vacio="Todos" onChange={set('tipo')} opciones={Object.entries(TIPO).map(([valor, texto]) => ({ valor, texto }))} />
          <Selector etiqueta="Estado" value={filtro.estado} vacio="Todos" onChange={set('estado')} opciones={Object.keys(ESTADO).map((v) => ({ valor: v, texto: v[0] + v.slice(1).toLowerCase() }))} />
          <Campo etiqueta="Lote" placeholder="NAV26" value={filtro.lote} onChange={set('lote')} />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <>
            {filtro.lote && q.data.data.length > 0 && <AccionesLote lote={filtro.lote.toUpperCase()} />}
            <Tabla
              filas={q.data.data}
              clave={(c) => c.id}
              onFila={(c) => setAbierto(c.id)}
              vacio="No hay cupones con esos filtros."
              columnas={[
                {
                  titulo: 'Código',
                  celda: (c) => (
                    <div>
                      <b className="font-mono">{c.codigo}</b>
                      <small className="block text-tenue">{[c.lote && `Lote ${c.lote}`, c.descripcion].filter(Boolean).join(' · ')}</small>
                    </div>
                  ),
                },
                {
                  titulo: 'Valor',
                  celda: (c) => (
                    <div>
                      {c.valor_texto}
                      <small className="block text-tenue">{TIPO[c.tipo]}</small>
                    </div>
                  ),
                },
                { titulo: 'Para', celda: (c) => c.cliente?.nombre ?? (c.nit ? `NIT/CI ${c.nit}` : <span className="text-tenue">Cualquiera</span>) },
                { titulo: 'Vigencia', celda: (c) => <span className="text-sm">{c.vigente_hasta ? `hasta ${diaCorto(c.vigente_hasta)}` : 'Sin vencimiento'}</span> },
                { titulo: 'Uso', celda: (c) => <Consumo c={c} /> },
                { titulo: 'Estado', celda: (c) => <Insignia tono={ESTADO[c.estado]}>{c.estado[0] + c.estado.slice(1).toLowerCase()}</Insignia> },
              ]}
            />
            {q.data.data.length === 500 && <p className="mt-3 text-xs text-tenue">Se muestran los 500 más recientes: filtrá para ver otros.</p>}
          </>
        )}
      </Panel>
      {nuevo && (
        <NuevoCupon
          lote={nuevo === 'lote'}
          onCerrar={() => setNuevo(null)}
          onCreado={(r) => {
            setNuevo(null);
            if (typeof r === 'number') setAbierto(r);
            else setFiltro({ q: '', tipo: '', estado: '', lote: r });
          }}
        />
      )}
      {abierto && <FichaCupon id={abierto} onCerrar={() => setAbierto(null)} />}
    </>
  );
}

function AccionesLote({ lote }: { lote: string }) {
  const avisar = useAviso();
  const bajar = (que: 'excel' | 'vales') =>
    descargar(`/admin/cupones/lotes/${encodeURIComponent(lote)}/${que}`, que === 'excel' ? `cupones-${lote}.xlsx` : `vales-${lote}.pdf`).catch((e: Error) => avisar(e.message, 'peligro'));
  return (
    <div className="mb-4 flex flex-wrap items-center gap-2 rounded-marca bg-fondo p-3 text-sm">
      <Icono nombre="inventory_2" /> Lote <b>{lote}</b>
      <span className="ml-auto flex gap-2">
        <Boton variante="secundario" icono="table_view" onClick={() => bajar('excel')}>
          Excel
        </Boton>
        <Boton variante="secundario" icono="print" onClick={() => bajar('vales')}>
          Vales para imprimir
        </Boton>
      </span>
    </div>
  );
}

const num = (s: string) => (s.trim() === '' ? null : Number(s.replace(',', '.')));

function NuevoCupon({ lote, onCerrar, onCreado }: { lote: boolean; onCerrar: () => void; onCreado: (r: number | string) => void }) {
  const servicios = useServicios();
  const [f, setF] = useState({
    tipo: 'SALDO' as Tipo,
    codigo: '',
    cantidad: '50',
    prefijo: '',
    valor: '',
    descuento_en: 'monto',
    porcentaje: '',
    envios_incluidos: '1',
    servicio_id: '',
    peso_max_kg: '',
    monto_minimo: '',
    nit: '',
    usos_max_por_cliente: '',
    vigente_desde: hoy(),
    vigente_hasta: '',
    modo_facturacion: '',
    precio_venta: '',
    descripcion: '',
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const g = useGuardar(
    async () => {
      const descuentoPct = f.tipo === 'DESCUENTO' && f.descuento_en === 'porcentaje';
      const body = {
        tipo: f.tipo,
        valor: f.tipo === 'ENVIO' || descuentoPct ? null : num(f.valor),
        porcentaje: descuentoPct ? num(f.porcentaje) : null,
        envios_incluidos: f.tipo === 'ENVIO' ? num(f.envios_incluidos) : null,
        servicio_id: Number(f.servicio_id) || null,
        peso_max_kg: num(f.peso_max_kg),
        monto_minimo: num(f.monto_minimo),
        nit: f.nit.trim() || null,
        usos_max_por_cliente: num(f.usos_max_por_cliente),
        vigente_desde: f.vigente_desde,
        vigente_hasta: f.vigente_hasta || null,
        modo_facturacion: f.modo_facturacion || null,
        precio_venta: num(f.precio_venta),
        descripcion: f.descripcion.trim() || null,
        ...(lote ? { cantidad: num(f.cantidad), prefijo: f.prefijo } : { codigo: f.codigo.trim() || null }),
      };
      return lote
        ? ((await datos(api.POST('/admin/cupones/lotes', { body: body as never }))) as unknown as { data: { lote: string; cantidad: number } })
        : ((await datos(api.POST('/admin/cupones', { body: body as never }))) as unknown as { data: Cupon });
    },
    {
      invalidar: [['cupones']],
      exito: (r) => ('lote' in r.data && 'cantidad' in r.data ? `Lote ${r.data.lote}: ${r.data.cantidad} cupones emitidos` : `Cupón ${(r.data as Cupon).codigo} creado`),
      alTerminar: (r) => onCreado('cantidad' in r.data ? (r.data as { lote: string }).lote : (r.data as Cupon).id),
    },
  );
  const e = g.errores;

  return (
    <Modal
      abierto
      lateral
      titulo={lote ? 'Emitir lote de cupones' : 'Nuevo cupón'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="check" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {lote ? 'Emitir lote' : 'Crear cupón'}
        </Boton>
      }
    >
      <div className="space-y-4">
        <Selector etiqueta="Tipo *" value={f.tipo} onChange={set('tipo')} opciones={Object.entries(TIPO).map(([valor, texto]) => ({ valor, texto }))} error={e.tipo} />
        {lote ? (
          <Grilla>
            <Campo etiqueta="Cantidad *" inputMode="numeric" value={f.cantidad} onChange={set('cantidad')} error={e.cantidad} />
            <Campo etiqueta="Prefijo *" placeholder="NAV26-" value={f.prefijo} onChange={set('prefijo')} error={e.prefijo} ayuda={f.prefijo ? `${f.prefijo.toUpperCase()}0001 … ${f.prefijo.toUpperCase()}${String(num(f.cantidad) ?? 1).padStart(4, '0')}` : undefined} />
          </Grilla>
        ) : (
          <Campo etiqueta="Código" placeholder="Se genera solo" value={f.codigo} onChange={set('codigo')} error={e.codigo} ayuda="De 4 a 20 letras, números o guiones." />
        )}
        <Grilla>
          {f.tipo === 'SALDO' && <Campo etiqueta="Saldo (Bs) *" inputMode="decimal" value={f.valor} onChange={set('valor')} error={e.valor} />}
          {f.tipo === 'ENVIO' && <Campo etiqueta="Envíos incluidos *" inputMode="numeric" value={f.envios_incluidos} onChange={set('envios_incluidos')} error={e.envios_incluidos} />}
          {f.tipo === 'DESCUENTO' && (
            <>
              <Selector
                etiqueta="Descuento en"
                value={f.descuento_en}
                onChange={set('descuento_en')}
                opciones={[
                  { valor: 'monto', texto: 'Monto fijo (Bs)' },
                  { valor: 'porcentaje', texto: 'Porcentaje' },
                ]}
              />
              {f.descuento_en === 'monto' ? (
                <Campo etiqueta="Monto (Bs) *" inputMode="decimal" value={f.valor} onChange={set('valor')} error={e.valor} />
              ) : (
                <Campo etiqueta="Porcentaje *" inputMode="decimal" value={f.porcentaje} onChange={set('porcentaje')} error={e.porcentaje} />
              )}
            </>
          )}
          <Campo etiqueta="Vigente desde *" type="date" value={f.vigente_desde} onChange={set('vigente_desde')} error={e.vigente_desde} />
          <Campo etiqueta="Vigente hasta" type="date" value={f.vigente_hasta} onChange={set('vigente_hasta')} error={e.vigente_hasta} />
        </Grilla>
        <fieldset className="space-y-3 rounded-marca border border-borde p-4">
          <legend className="px-1 text-sm font-semibold">Restricciones (opcionales)</legend>
          <Grilla>
            <Selector etiqueta="Solo para el servicio" value={f.servicio_id} vacio="Cualquiera" onChange={set('servicio_id')} opciones={(servicios.data ?? []).map((s) => ({ valor: s.id, texto: s.nombre }))} error={e.servicio_id} />
            <Campo etiqueta="Peso máximo (kg)" inputMode="decimal" value={f.peso_max_kg} onChange={set('peso_max_kg')} error={e.peso_max_kg} />
            <Campo etiqueta="Monto mínimo del envío (Bs)" inputMode="decimal" value={f.monto_minimo} onChange={set('monto_minimo')} error={e.monto_minimo} />
            <Campo etiqueta="Usos por cliente" inputMode="numeric" value={f.usos_max_por_cliente} onChange={set('usos_max_por_cliente')} error={e.usos_max_por_cliente} />
            <Campo etiqueta="Solo para el NIT o CI" value={f.nit} onChange={set('nit')} error={e.nit} />
          </Grilla>
        </fieldset>
        <fieldset className="space-y-3 rounded-marca border border-borde p-4">
          <legend className="px-1 text-sm font-semibold">Facturación</legend>
          <Grilla>
            <Selector etiqueta="Cuándo se factura" value={f.modo_facturacion} vacio="El sugerido para el tipo" onChange={set('modo_facturacion')} opciones={Object.entries(MODO).map(([valor, texto]) => ({ valor, texto }))} error={e.modo_facturacion} />
            <Campo etiqueta="Precio de venta (Bs)" inputMode="decimal" value={f.precio_venta} onChange={set('precio_venta')} error={e.precio_venta} ayuda="Si se vende (ej. saldo de Bs 100 a Bs 90)." />
          </Grilla>
        </fieldset>
        <Campo etiqueta="Descripción" placeholder="Campaña navideña" value={f.descripcion} onChange={set('descripcion')} error={e.descripcion} />
      </div>
    </Modal>
  );
}

function FichaCupon({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const [anular, setAnular] = useState<'cupon' | number | null>(null);
  const [facturando, setFacturando] = useState(false);
  const q = useQuery({
    queryKey: ['cupones', 'ficha', id],
    queryFn: async () => (await datos(api.GET('/admin/cupones/{cupon}', { params: { path: { cupon: id } as never } }))).data as unknown as Detalle,
  });
  const invalidar = [['cupones']];
  const anulacion = useGuardar(
    ({ que, motivo }: { que: 'cupon' | number; motivo: string }) =>
      que === 'cupon'
        ? datos(api.POST('/admin/cupones/{cupon}/anular', { params: { path: { cupon: id } as never }, body: { motivo } as never }))
        : datos(api.POST('/admin/cupones/usos/{uso}/anular', { params: { path: { uso: que } as never }, body: { motivo } as never })),
    { invalidar, exito: 'Anulado', alTerminar: () => setAnular(null) },
  );
  const c = q.data;

  return (
    <Modal abierto lateral ancho="max-w-3xl" titulo={c ? `Cupón ${c.codigo}` : 'Cupón'} onCerrar={onCerrar}>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {c && (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <Insignia tono={ESTADO[c.estado]}>{c.estado[0] + c.estado.slice(1).toLowerCase()}</Insignia>
            <span className="text-sm text-tenue">
              {TIPO[c.tipo]} · {c.valor_texto} · {MODO[c.modo_facturacion]}
            </span>
            <span className="ml-auto flex gap-2">
              {c.modo_facturacion === 'VENTA' && c.precio_venta != null && !c.factura_id && c.estado !== 'ANULADO' && (
                <Boton variante="secundario" icono="receipt_long" onClick={() => setFacturando(true)}>
                  Facturar venta
                </Boton>
              )}
              {c.estado !== 'ANULADO' && (
                <Boton variante="fantasma" icono="block" onClick={() => setAnular('cupon')}>
                  Anular
                </Boton>
              )}
            </span>
          </div>
          {c.estado === 'ANULADO' && c.motivo_anulacion && <Aviso>Anulado: {c.motivo_anulacion}</Aviso>}
          <div className="grid gap-3 sm:grid-cols-3">
            <Kpi icono="repeat" etiqueta="Usos" valor={String(c.usos)} />
            <Kpi icono="shopping_cart_checkout" etiqueta="Usado" valor={bs(c.monto_usado)} tono="verde" />
            <Kpi
              icono="hourglass_top"
              etiqueta="Queda"
              valor={c.tipo === 'SALDO' ? bs(c.saldo) : c.tipo === 'ENVIO' ? `${c.envios_restantes} envío(s)` : '—'}
              tono="naranja"
              detalle={c.vigente_hasta ? `vence ${diaCorto(c.vigente_hasta)}` : 'sin vencimiento'}
            />
          </div>
          <dl className="grid grid-cols-2 gap-3 text-sm">
            <div>
              <dt className="text-tenue">Para</dt>
              <dd>{c.cliente?.nombre ?? (c.nit ? `NIT/CI ${c.nit}` : 'Cualquier cliente')}</dd>
            </div>
            <div>
              <dt className="text-tenue">Restricciones</dt>
              <dd>
                {[
                  c.restricciones.servicio && `solo ${c.restricciones.servicio}`,
                  c.restricciones.peso_max_kg != null && `hasta ${c.restricciones.peso_max_kg} kg`,
                  c.restricciones.monto_minimo > 0 && `envío desde ${bs(c.restricciones.monto_minimo)}`,
                  c.restricciones.usos_max_por_cliente != null && `${c.restricciones.usos_max_por_cliente} uso(s) por cliente`,
                ]
                  .filter(Boolean)
                  .join(' · ') || 'Ninguna'}
              </dd>
            </div>
            {c.venta && (
              <div className="col-span-2">
                <dt className="text-tenue">Venta</dt>
                <dd>
                  {bs(c.venta.importe)} por {c.venta.medio.toLowerCase()} el {diaCorto(c.venta.vendido_en)}
                  {c.venta.vendido_por && ` · ${c.venta.vendido_por}`}
                  {c.factura_id && ' · facturada'}
                </dd>
              </div>
            )}
          </dl>
          {c.uso_por_dia.length > 0 && (
            <Panel titulo="Uso por día">
              <Barras filas={c.uso_por_dia.map((d) => ({ etiqueta: diaCorto(d.fecha), valor: d.monto, texto: `${bs(d.monto)} · ${d.usos} uso(s)` }))} />
            </Panel>
          )}
          <Panel titulo="Usos">
            <Tabla
              filas={c.usos_detalle}
              clave={(u) => u.id}
              vacio="Todavía no se usó."
              columnas={[
                { titulo: 'Fecha', celda: (u) => diaCorto(u.fecha) },
                { titulo: 'Guía', celda: (u) => <b>{u.guia.numero}</b> },
                { titulo: 'Cliente', celda: (u) => u.cliente ?? '—' },
                { titulo: 'Monto', className: 'text-right', celda: (u) => <span className={u.anulado ? 'text-tenue line-through' : ''}>{bs(u.monto)}</span> },
                {
                  titulo: '',
                  className: 'text-right',
                  celda: (u) =>
                    u.anulado ? (
                      <span title={u.motivo_anulacion ?? undefined}>
                        <Insignia tono="gris">Anulado</Insignia>
                      </span>
                    ) : (
                      <Boton variante="fantasma" onClick={() => setAnular(u.id)}>
                        Anular uso
                      </Boton>
                    ),
                },
              ]}
            />
          </Panel>
          {anular != null && (
            <DialogoTexto
              titulo={anular === 'cupon' ? `Anular el cupón ${c.codigo}` : 'Anular este uso'}
              etiqueta="Motivo"
              textoBoton="Anular"
              obligatorio
              peligro
              cargando={anulacion.isPending}
              error={anulacion.errores.motivo ?? anulacion.errores.cupon ?? anulacion.errores.uso}
              onAceptar={(motivo) => anulacion.mutate({ que: anular, motivo })}
              onCerrar={() => setAnular(null)}
            >
              <p className="text-sm text-tenue">{anular === 'cupon' ? 'No se va a poder usar más.' : 'El pago con cupón queda anulado y el saldo vuelve al cupón.'}</p>
            </DialogoTexto>
          )}
          {facturando && <FacturarVenta c={c} onCerrar={() => setFacturando(false)} />}
        </>
      )}
    </Modal>
  );
}

function FacturarVenta({ c, onCerrar }: { c: Detalle; onCerrar: () => void }) {
  const [f, setF] = useState({ nit_ci: c.nit ?? '', razon_social: c.cliente?.nombre ?? '' });
  const g = useGuardar(() => datos(api.POST('/admin/cupones/{cupon}/factura-venta', { params: { path: { cupon: c.id } as never }, body: { nit_ci: f.nit_ci || null, razon_social: f.razon_social || null } as never })), {
    invalidar: [['cupones'], ['facturas']],
    exito: 'Factura de la venta enviada a ERPbo',
    alTerminar: onCerrar,
  });
  return (
    <Modal
      abierto
      titulo={`Facturar la venta (${bs(c.precio_venta)})`}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="receipt_long" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
            Facturar
          </Boton>
        </>
      }
    >
      {g.errores.cupon && <Aviso>{g.errores.cupon}</Aviso>}
      <Grilla>
        <Campo etiqueta="NIT / CI" placeholder="0 = sin nombre" value={f.nit_ci} onChange={(e) => setF({ ...f, nit_ci: e.target.value })} error={g.errores.nit_ci} />
        <Campo etiqueta="Razón social" value={f.razon_social} onChange={(e) => setF({ ...f, razon_social: e.target.value })} error={g.errores.razon_social} />
      </Grilla>
    </Modal>
  );
}
