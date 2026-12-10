import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs, diaCorto, hoy } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type Estado = { saldo: number; vencido: number; dias_mora: number; ultimo_pago: string | null };
type Cuenta = Estado & {
  cliente: { id: number; codigo: string | null; nombre: string; estado: string };
  sucursal: { id: number; abreviatura: string } | null;
  modalidad_pago: string;
  limite_credito: number;
  dias_credito: number | null;
  disponible: number | null;
};
type Movimiento = { id: number; fecha: string | null; tipo: string; descripcion: string | null; guia: string | null; factura: { id: number; numero: string | null; estado: string } | null; cargo: number | null; abono: number | null; vence_en: string | null; saldo: number };
type Detalle = Estado & { cliente: { id: number; codigo: string | null; nombre: string; modalidad_pago: string; limite_credito: number; dias_credito: number | null }; saldo_inicial: number; movimientos: Movimiento[] };

const TIPO_MOV: Record<string, string> = { CARGO: 'Envío', ABONO: 'Pago', AJUSTE: 'Ajuste', COMPENSACION: 'Compensación COD', NOTA_CREDITO: 'Nota de crédito' };

type Seccion = 'cuentas' | 'cortes';

/** ADM-12 Cuentas corrientes y cortes: deuda de los clientes a crédito, pagos, ajustes y facturación mensual. */
export function CuentasCorrientes() {
  const [seccion, setSeccion] = useState<Seccion>('cuentas');
  return (
    <>
      <Encabezado titulo="Cuentas corrientes" subtitulo="Lo que deben los clientes a crédito: movimientos, pagos, ajustes y el corte mensual con su factura." />
      <Pestanas
        actual={seccion}
        onCambiar={setSeccion}
        pestanas={[
          { valor: 'cuentas', texto: 'Cuentas' },
          { valor: 'cortes', texto: 'Corte mensual' },
        ]}
      />
      {seccion === 'cuentas' ? <Cuentas /> : <Cortes />}
    </>
  );
}

function Cuentas() {
  const sucursales = useSucursales();
  const [filtro, setFiltro] = useState({ q: '', sucursal_id: '', con_deuda: '', vencidos: '' });
  const [abierta, setAbierta] = useState<number | null>(null);
  const q = useQuery({
    queryKey: ['cuentas-corrientes', filtro],
    queryFn: async () => {
      const query = Object.fromEntries(Object.entries(filtro).filter(([, v]) => v));
      return (await datos(api.GET('/cuentas-corrientes', { params: { query: query as never } }))) as unknown as { data: Cuenta[]; meta: { total_saldo: number; total_vencido: number; clientes_en_mora: number } };
    },
  });
  const set = (k: keyof typeof filtro) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setFiltro({ ...filtro, [k]: e.target.value });

  return (
    <div className="space-y-5">
      {q.data && (
        <div className="grid gap-4 sm:grid-cols-3">
          <Kpi icono="account_balance_wallet" etiqueta="Saldo por cobrar" valor={bs(q.data.meta.total_saldo)} />
          <Kpi icono="event_busy" etiqueta="Vencido" valor={bs(q.data.meta.total_vencido)} tono={q.data.meta.total_vencido > 0 ? 'rojo' : 'verde'} />
          <Kpi icono="person_alert" etiqueta="Clientes en mora" valor={String(q.data.meta.clientes_en_mora)} tono={q.data.meta.clientes_en_mora ? 'naranja' : 'verde'} />
        </div>
      )}
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_12rem] lg:grid-cols-[1fr_12rem_auto_auto] lg:items-end">
          <Campo etiqueta="Buscar" placeholder="Nombre, código o NIT" value={filtro.q} onChange={set('q')} />
          <Selector etiqueta="Sucursal" value={filtro.sucursal_id} vacio="Todas" onChange={set('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: s.abreviatura }))} />
          <Interruptor etiqueta="Solo con deuda" checked={filtro.con_deuda === '1'} onChange={(v) => setFiltro({ ...filtro, con_deuda: v ? '1' : '' })} />
          <Interruptor etiqueta="Solo vencidos" checked={filtro.vencidos === '1'} onChange={(v) => setFiltro({ ...filtro, vencidos: v ? '1' : '' })} />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={q.data.data}
            clave={(c) => c.cliente.id}
            onFila={(c) => setAbierta(c.cliente.id)}
            vacio="No hay cuentas con esos filtros."
            columnas={[
              {
                titulo: 'Cliente',
                celda: (c) => (
                  <div>
                    <b>{c.cliente.nombre}</b>
                    <small className="block text-tenue">{[c.cliente.codigo, c.sucursal?.abreviatura, c.modalidad_pago === 'CREDITO' ? `${c.dias_credito ?? 0} días` : 'Sin crédito'].filter(Boolean).join(' · ')}</small>
                  </div>
                ),
              },
              { titulo: 'Saldo', className: 'text-right', celda: (c) => <b>{bs(c.saldo)}</b> },
              { titulo: 'Vencido', className: 'text-right', celda: (c) => <span className={c.vencido > 0 ? 'font-semibold text-peligro' : 'text-tenue'}>{bs(c.vencido)}</span> },
              { titulo: 'Mora', celda: (c) => (c.dias_mora > 0 ? <Insignia tono={c.dias_mora > 30 ? 'rojo' : 'amarillo'}>{c.dias_mora} días</Insignia> : <span className="text-tenue">Al día</span>) },
              { titulo: 'Disponible', className: 'text-right', celda: (c) => (c.disponible == null ? '—' : bs(c.disponible)) },
              { titulo: 'Último pago', celda: (c) => (c.ultimo_pago ? diaCorto(c.ultimo_pago) : <span className="text-tenue">Nunca</span>) },
            ]}
          />
        )}
      </Panel>
      {abierta && <FichaCuenta id={abierta} onCerrar={() => setAbierta(null)} />}
    </div>
  );
}

type Accion = 'abono' | 'ajuste' | 'compensar' | null;

function FichaCuenta({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const [rango, setRango] = useState({ desde: '', hasta: '' });
  const [accion, setAccion] = useState<Accion>(null);
  const { puede } = useSesion();
  const q = useQuery({
    queryKey: ['cuentas-corrientes', 'ficha', id, rango],
    queryFn: async () => {
      const query = Object.fromEntries(Object.entries(rango).filter(([, v]) => v));
      return (await datos(api.GET('/cuentas-corrientes/{cliente}', { params: { path: { cliente: id } as never, query: query as never } }))).data as unknown as Detalle;
    },
  });
  const c = q.data;
  return (
    <Modal abierto lateral ancho="max-w-3xl" titulo={c?.cliente.nombre ?? 'Cuenta corriente'} onCerrar={onCerrar}>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {c && (
        <>
          <div className="grid gap-3 sm:grid-cols-3">
            <Kpi icono="account_balance_wallet" etiqueta="Saldo" valor={bs(c.saldo)} tono={c.saldo > 0 ? 'naranja' : 'verde'} />
            <Kpi icono="event_busy" etiqueta="Vencido" valor={bs(c.vencido)} tono={c.vencido > 0 ? 'rojo' : 'verde'} detalle={c.dias_mora ? `${c.dias_mora} días de mora` : undefined} />
            <Kpi icono="credit_score" etiqueta="Límite" valor={c.cliente.modalidad_pago === 'CREDITO' ? bs(c.cliente.limite_credito) : 'Sin crédito'} detalle={c.cliente.dias_credito ? `${c.cliente.dias_credito} días` : undefined} />
          </div>
          <div className="flex flex-wrap gap-2">
            <Boton icono="payments" onClick={() => setAccion('abono')}>
              Registrar pago
            </Boton>
            <Boton variante="secundario" icono="tune" onClick={() => setAccion('ajuste')}>
              Ajuste
            </Boton>
            {puede('liquidacion.gestionar') && (
              <Boton variante="secundario" icono="sync_alt" onClick={() => setAccion('compensar')}>
                Compensar con COD
              </Boton>
            )}
          </div>
          <Panel titulo="Movimientos">
            <div className="mb-3 grid gap-3 sm:grid-cols-2">
              <Campo etiqueta="Desde" type="date" value={rango.desde} onChange={(e) => setRango({ ...rango, desde: e.target.value })} />
              <Campo etiqueta="Hasta" type="date" value={rango.hasta} onChange={(e) => setRango({ ...rango, hasta: e.target.value })} />
            </div>
            {rango.desde && <p className="mb-2 text-sm text-tenue">Saldo anterior: {bs(c.saldo_inicial)}</p>}
            <Tabla
              filas={c.movimientos}
              clave={(m) => m.id}
              vacio="Sin movimientos en ese período."
              columnas={[
                { titulo: 'Fecha', celda: (m) => (m.fecha ? diaCorto(m.fecha) : '—') },
                {
                  titulo: 'Concepto',
                  celda: (m) => (
                    <div>
                      <span>{m.descripcion ?? TIPO_MOV[m.tipo] ?? m.tipo}</span>
                      <small className="block text-tenue">{[TIPO_MOV[m.tipo] ?? m.tipo, m.guia && `Guía ${m.guia}`, m.factura?.numero && `Factura ${m.factura.numero}`, m.vence_en && `vence ${diaCorto(m.vence_en)}`].filter(Boolean).join(' · ')}</small>
                    </div>
                  ),
                },
                { titulo: 'Cargo', className: 'text-right', celda: (m) => (m.cargo == null ? '' : bs(m.cargo)) },
                { titulo: 'Abono', className: 'text-right', celda: (m) => (m.abono == null ? '' : <span className="text-exito">{bs(m.abono)}</span>) },
                { titulo: 'Saldo', className: 'text-right', celda: (m) => <b>{bs(m.saldo)}</b> },
              ]}
            />
          </Panel>
          {accion === 'abono' && <Abono id={id} saldo={c.saldo} onCerrar={() => setAccion(null)} />}
          {accion === 'ajuste' && <Ajuste id={id} onCerrar={() => setAccion(null)} />}
          {accion === 'compensar' && <Compensar id={id} onCerrar={() => setAccion(null)} />}
        </>
      )}
    </Modal>
  );
}

const num = (s: string) => (s.trim() === '' ? null : Number(s.replace(',', '.')));
const MEDIOS = [
  { valor: 'TRANSFERENCIA', texto: 'Transferencia' },
  { valor: 'EFECTIVO', texto: 'Efectivo' },
  { valor: 'QR', texto: 'QR' },
  { valor: 'TARJETA', texto: 'Tarjeta' },
];

function Pie({ onCerrar, cargando, onAceptar, texto, deshabilitado }: { onCerrar: () => void; cargando: boolean; onAceptar: () => void; texto: string; deshabilitado?: boolean }) {
  return (
    <>
      <Boton variante="fantasma" onClick={onCerrar}>
        Cancelar
      </Boton>
      <Boton icono="check" cargando={cargando} disabled={deshabilitado} onClick={onAceptar}>
        {texto}
      </Boton>
    </>
  );
}

function Abono({ id, saldo, onCerrar }: { id: number; saldo: number; onCerrar: () => void }) {
  const sucursales = useSucursales();
  const [f, setF] = useState({ importe: saldo > 0 ? String(saldo) : '', medio: 'TRANSFERENCIA', referencia: '', sucursal_id: '', descripcion: '' });
  const g = useGuardar(
    () =>
      datos(
        api.POST('/cuentas-corrientes/{cliente}/abonos', {
          params: { path: { cliente: id } as never },
          body: { importe: num(f.importe), medio: f.medio, referencia: f.referencia || null, sucursal_id: Number(f.sucursal_id) || null, descripcion: f.descripcion || null } as never,
        }),
      ),
    { invalidar: [['cuentas-corrientes']], exito: 'Pago registrado', alTerminar: onCerrar },
  );
  const e = g.errores;
  return (
    <Modal abierto titulo="Registrar pago" onCerrar={onCerrar} pie={<Pie onCerrar={onCerrar} cargando={g.isPending} onAceptar={() => g.mutate(undefined)} texto="Registrar pago" />}>
      <Grilla>
        <Campo etiqueta="Importe (Bs) *" inputMode="decimal" value={f.importe} onChange={(x) => setF({ ...f, importe: x.target.value })} error={e.importe} />
        <Selector etiqueta="Medio *" value={f.medio} onChange={(x) => setF({ ...f, medio: x.target.value })} opciones={MEDIOS} error={e.medio} />
        <Campo etiqueta="Referencia" placeholder="Nro. de transferencia o QR" value={f.referencia} onChange={(x) => setF({ ...f, referencia: x.target.value })} error={e.referencia} />
        <Selector etiqueta="Cobrado en" value={f.sucursal_id} vacio="—" onChange={(x) => setF({ ...f, sucursal_id: x.target.value })} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: s.abreviatura }))} error={e.sucursal_id} />
      </Grilla>
      <Campo etiqueta="Detalle" value={f.descripcion} onChange={(x) => setF({ ...f, descripcion: x.target.value })} error={e.descripcion} />
    </Modal>
  );
}

function Ajuste({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const [f, setF] = useState({ sentido: '-1', importe: '', descripcion: '' });
  const g = useGuardar(
    () => datos(api.POST('/cuentas-corrientes/{cliente}/ajustes', { params: { path: { cliente: id } as never }, body: { importe: (num(f.importe) ?? 0) * Number(f.sentido), descripcion: f.descripcion } as never })),
    { invalidar: [['cuentas-corrientes']], exito: 'Ajuste registrado', alTerminar: onCerrar },
  );
  const e = g.errores;
  return (
    <Modal abierto titulo="Ajuste manual" onCerrar={onCerrar} pie={<Pie onCerrar={onCerrar} cargando={g.isPending} onAceptar={() => g.mutate(undefined)} texto="Registrar ajuste" deshabilitado={!f.descripcion.trim() || !f.importe} />}>
      <Grilla>
        <Selector
          etiqueta="Tipo"
          value={f.sentido}
          onChange={(x) => setF({ ...f, sentido: x.target.value })}
          opciones={[
            { valor: '-1', texto: 'Descuento (baja la deuda)' },
            { valor: '1', texto: 'Cargo (sube la deuda)' },
          ]}
        />
        <Campo etiqueta="Importe (Bs) *" inputMode="decimal" value={f.importe} onChange={(x) => setF({ ...f, importe: x.target.value })} error={e.importe} />
      </Grilla>
      <Campo etiqueta="Motivo *" value={f.descripcion} onChange={(x) => setF({ ...f, descripcion: x.target.value })} error={e.descripcion} />
    </Modal>
  );
}

type LiquidacionBreve = { id: number; desde: string; hasta: string; neto: number; guias: number };

function Compensar({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const [elegida, setElegida] = useState('');
  const q = useQuery({
    queryKey: ['liquidaciones', { cliente_id: id, estado: 'APROBADA' }],
    queryFn: async () => (await datos(api.GET('/liquidaciones-cod', { params: { query: { cliente_id: id, estado: 'APROBADA' } as never } }))).data as unknown as LiquidacionBreve[],
  });
  const g = useGuardar(() => datos(api.POST('/cuentas-corrientes/{cliente}/compensaciones', { params: { path: { cliente: id } as never }, body: { liquidacion_id: Number(elegida) } as never })), {
    invalidar: [['cuentas-corrientes'], ['liquidaciones']],
    exito: 'Liquidación compensada',
    alTerminar: onCerrar,
  });
  return (
    <Modal abierto titulo="Compensar con una liquidación COD" onCerrar={onCerrar} pie={<Pie onCerrar={onCerrar} cargando={g.isPending} onAceptar={() => g.mutate(undefined)} texto="Compensar" deshabilitado={!elegida} />}>
      <p className="text-sm text-tenue">Lo que la empresa le debe al cliente por cobros contra entrega se descuenta de su deuda, y la liquidación queda pagada por compensación.</p>
      {q.isPending && <Cargando />}
      {q.data && q.data.length === 0 && <Aviso tono="info">El cliente no tiene liquidaciones aprobadas sin pagar.</Aviso>}
      {q.data && q.data.length > 0 && (
        <Selector
          etiqueta="Liquidación aprobada"
          value={elegida}
          vacio="Elegí"
          onChange={(e) => setElegida(e.target.value)}
          opciones={q.data.map((l) => ({ valor: l.id, texto: `#${l.id} · ${diaCorto(l.desde)} – ${diaCorto(l.hasta)} · ${l.guias} guías · ${bs(l.neto)}` }))}
          error={g.errores.liquidacion_id}
        />
      )}
    </Modal>
  );
}

type Previa = { cliente: { id: number; codigo: string | null; nombre: string }; guias: { numero: string | null; fecha: string | null; importe: number }[]; total: number };
type Corte = { factura_id: number; cliente: { id: number; codigo: string | null; nombre: string } | null; guias: number; importe: number; estado: string; numero: string | null; ultimo_error: string | null };
const ESTADO_FACTURA: Record<string, ['verde' | 'amarillo' | 'rojo' | 'gris' | 'azul', string]> = {
  PENDIENTE: ['amarillo', 'En cola'],
  ENVIADA: ['azul', 'Enviada'],
  EMITIDA: ['verde', 'Emitida'],
  RECHAZADA: ['rojo', 'Rechazada'],
  ANULADA: ['gris', 'Anulada'],
};
const mesAnterior = () => {
  const [a, m] = hoy().split('-').map(Number);
  return m === 1 ? `${a - 1}-12` : `${a}-${String(m - 1).padStart(2, '0')}`;
};

function Cortes() {
  const [periodo, setPeriodo] = useState(mesAnterior());
  const [confirmando, setConfirmando] = useState(false);
  const previa = useQuery({
    queryKey: ['cortes', 'previa', periodo],
    enabled: !!periodo,
    queryFn: async () => (await datos(api.GET('/cuentas-corrientes/cortes/previsualizar', { params: { query: { periodo } as never } }))).data as unknown as Previa[],
  });
  const cortes = useQuery({
    queryKey: ['cortes', 'hechos', periodo],
    enabled: !!periodo,
    queryFn: async () => (await datos(api.GET('/cuentas-corrientes/cortes', { params: { query: { periodo } as never } }))).data as unknown as Corte[],
  });
  const g = useGuardar(async () => (await datos(api.POST('/cuentas-corrientes/cortes', { body: { periodo } as never }))) as unknown as { data: Corte[] }, {
    invalidar: [['cortes'], ['cuentas-corrientes'], ['facturas']],
    exito: (r) => `${r.data.length} factura(s) generada(s) y enviadas a ERPbo`,
    alTerminar: () => setConfirmando(false),
  });
  const total = (previa.data ?? []).reduce((t, p) => t + p.total, 0);

  return (
    <div className="space-y-5">
      <Panel>
        <div className="flex flex-wrap items-end gap-3">
          <div className="w-48">
            <Campo etiqueta="Período" type="month" value={periodo} max={hoy().slice(0, 7)} onChange={(e) => setPeriodo(e.target.value)} error={g.errores.periodo} />
          </div>
          <Boton icono="receipt_long" disabled={!previa.data?.length} onClick={() => setConfirmando(true)}>
            Generar cortes y facturas
          </Boton>
        </div>
      </Panel>
      <Panel titulo="Por facturar" subtitulo="Envíos a crédito del período que todavía no tienen factura. Se genera una factura agrupada por cliente.">
        {previa.isPending && <Cargando />}
        {previa.isError && <Aviso>{previa.error.message}</Aviso>}
        {previa.data && (
          <Tabla
            filas={previa.data}
            clave={(p) => p.cliente.id}
            vacio="No hay envíos a crédito sin facturar en ese período."
            columnas={[
              {
                titulo: 'Cliente',
                celda: (p) => (
                  <div>
                    <b>{p.cliente.nombre}</b> <small className="text-tenue">{p.cliente.codigo}</small>
                  </div>
                ),
              },
              { titulo: 'Guías', className: 'text-right', celda: (p) => p.guias.length },
              { titulo: 'Total', className: 'text-right', celda: (p) => <b>{bs(p.total)}</b> },
            ]}
          />
        )}
      </Panel>
      <Panel titulo="Cortes generados" subtitulo="Estado de cada factura agrupada en ERPbo (se envían en cola).">
        {cortes.isPending && <Cargando />}
        {cortes.data && (
          <Tabla
            filas={cortes.data}
            clave={(c) => c.factura_id}
            vacio="Todavía no se generaron cortes para este período."
            columnas={[
              { titulo: 'Cliente', celda: (c) => <b>{c.cliente?.nombre ?? '—'}</b> },
              { titulo: 'Guías', className: 'text-right', celda: (c) => c.guias },
              { titulo: 'Importe', className: 'text-right', celda: (c) => bs(c.importe) },
              { titulo: 'Factura', celda: (c) => c.numero ?? '—' },
              {
                titulo: 'Estado',
                celda: (c) => (
                  <span title={c.ultimo_error ?? undefined}>
                    <Insignia tono={ESTADO_FACTURA[c.estado]?.[0] ?? 'gris'}>{ESTADO_FACTURA[c.estado]?.[1] ?? c.estado}</Insignia>
                  </span>
                ),
              },
            ]}
          />
        )}
      </Panel>
      {confirmando && (
        <Modal abierto titulo={`Corte de ${periodo}`} onCerrar={() => setConfirmando(false)} pie={<Pie onCerrar={() => setConfirmando(false)} cargando={g.isPending} onAceptar={() => g.mutate(undefined)} texto="Generar y enviar a ERPbo" />}>
          <p className="text-sm">
            Se van a generar <b>{previa.data?.length ?? 0}</b> facturas agrupadas por <b>{bs(total)}</b> en total, una por cliente, y se envían a ERPbo.
          </p>
          {g.errores.periodo && <Aviso>{g.errores.periodo}</Aviso>}
        </Modal>
      )}
    </div>
  );
}

export { ESTADO_FACTURA };
