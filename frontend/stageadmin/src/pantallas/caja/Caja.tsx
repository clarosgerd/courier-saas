import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { AreaTexto, Interruptor, Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, hoy } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { ConteoEfectivo, sumaConteo, type Denominaciones } from './Conteo';

export type Arqueo = {
  id: number;
  jornada_id: number | null;
  esperado: number;
  entregado: number;
  diferencia: number;
  denominaciones: Denominaciones | null;
  estado: 'DECLARADO' | 'CONFIRMADO' | string;
  observaciones: string | null;
  declarado_en: string | null;
  confirmado_en: string | null;
};
type FilaJornada = { jornada_id: number; mensajero: string | null; vehiculo: string | null; estado_jornada: string; esperado: number; entregado: number | null; diferencia: number | null; arqueo: Arqueo | null };
type PagoQr = { id: number; referencia: string | null; guia: string | null; concepto: string; importe: number; hora: string | null; cobrado_por: string | null; estado: string; conciliado: boolean; conciliado_por: string | null };
type Dia = {
  sucursal: { id: number; nombre: string };
  fecha: string;
  jornadas: FilaJornada[];
  cierres_mostrador: (Arqueo & { responsable: string | null })[];
  pagos_qr: PagoQr[];
  pendientes_de_confirmar: number;
  totales: { efectivo_esperado: number; efectivo_entregado: number; diferencia: number; qr: number; qr_sin_conciliar: number };
};
type Declarado = Arqueo & { responsable: string | null; origen: 'MENSAJERO' | 'MOSTRADOR'; sucursal: string | null };

const hora = (iso: string | null) => (iso ? new Date(iso).toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit', timeZone: 'America/La_Paz' }) : '—');
export const Diferencia = ({ valor }: { valor: number | null }) =>
  valor == null ? <span className="text-tenue">—</span> : <span className={valor < 0 ? 'font-semibold text-peligro' : valor > 0 ? 'font-semibold text-alerta' : 'text-exito'}>{valor === 0 ? 'Cuadra' : bs(valor)}</span>;
const ESTADO_ARQUEO = (a: Arqueo | null) => (!a ? <Insignia>Sin arqueo</Insignia> : a.estado === 'CONFIRMADO' ? <Insignia tono="verde">Confirmado</Insignia> : <Insignia tono="amarillo">Por confirmar</Insignia>);

type Seccion = 'dia' | 'bandeja';

/** ADM-11 Caja y arqueos: el efectivo y los QR del día por sucursal, y los arqueos por confirmar. */
export function Caja() {
  const [seccion, setSeccion] = useState<Seccion>('dia');
  const bandeja = useQuery({
    queryKey: ['caja', 'bandeja'],
    queryFn: async () => (await datos(api.GET('/caja/bandeja'))).data as unknown as Declarado[],
  });
  const n = bandeja.data?.length ?? 0;
  return (
    <>
      <Encabezado titulo="Caja y arqueos" subtitulo="Lo que cobraron los mensajeros y el mostrador, el efectivo entregado y los pagos QR por conciliar." />
      <Pestanas
        actual={seccion}
        onCambiar={setSeccion}
        pestanas={[
          { valor: 'dia', texto: 'Caja del día' },
          { valor: 'bandeja', texto: n ? `Por confirmar (${n})` : 'Por confirmar' },
        ]}
      />
      {seccion === 'dia' ? <CajaDia /> : <Bandeja q={bandeja} />}
    </>
  );
}

function CajaDia() {
  const sucursales = useSucursales();
  const [elegida, setElegida] = useState('');
  const [fecha, setFecha] = useState(hoy());
  const sucursal = elegida || String(sucursales.data?.find((s) => s.activa)?.id ?? '');
  const [arquear, setArquear] = useState<FilaJornada | null>(null);
  const [confirmar, setConfirmar] = useState<Arqueo | null>(null);
  const [rechazarQr, setRechazarQr] = useState<PagoQr | null>(null);
  const q = useQuery({
    queryKey: ['caja', 'dia', sucursal, fecha],
    enabled: !!sucursal,
    queryFn: async () => (await datos(api.GET('/caja/dia', { params: { query: { sucursal_id: sucursal, fecha } as never } }))).data as unknown as Dia,
  });
  const conciliar = useGuardar(
    ({ p, resultado, observaciones }: { p: PagoQr; resultado: 'CONCILIADO' | 'RECHAZADO'; observaciones?: string }) =>
      datos(api.POST('/caja/pagos/{pago}/conciliar', { params: { path: { pago: p.id } as never }, body: { resultado, observaciones: observaciones ?? null } as never })),
    { invalidar: [['caja']], exito: 'Pago actualizado', alTerminar: () => setRechazarQr(null) },
  );
  const d = q.data;

  return (
    <div className="space-y-5">
      <Panel>
        <div className="grid gap-3 sm:grid-cols-[16rem_12rem]">
          <Selector etiqueta="Sucursal" value={sucursal} onChange={(e) => setElegida(e.target.value)} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))} />
          <Campo etiqueta="Fecha" type="date" value={fecha} max={hoy()} onChange={(e) => setFecha(e.target.value)} />
        </div>
      </Panel>
      {q.isPending && sucursal && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {d && (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Kpi icono="payments" etiqueta="Efectivo esperado" valor={bs(d.totales.efectivo_esperado)} />
            <Kpi icono="savings" etiqueta="Efectivo entregado" valor={bs(d.totales.efectivo_entregado)} tono="verde" />
            <Kpi icono="balance" etiqueta="Diferencia" valor={bs(d.totales.diferencia)} tono={d.totales.diferencia < 0 ? 'rojo' : 'verde'} detalle={d.pendientes_de_confirmar ? `${d.pendientes_de_confirmar} arqueo(s) por confirmar` : undefined} />
            <Kpi icono="qr_code_2" etiqueta="Cobrado por QR" valor={bs(d.totales.qr)} tono="naranja" detalle={d.totales.qr_sin_conciliar ? `${d.totales.qr_sin_conciliar} sin conciliar` : 'Todo conciliado'} />
          </div>
          <Panel titulo="Mensajeros" subtitulo="Efectivo de cada jornada. «Arquear» cuenta en caja el efectivo de una jornada que el mensajero todavía no cerró.">
            <Tabla
              filas={d.jornadas}
              clave={(j) => j.jornada_id}
              vacio="No hubo jornadas de mensajeros ese día."
              columnas={[
                {
                  titulo: 'Mensajero',
                  celda: (j) => (
                    <div>
                      <b>{j.mensajero ?? '—'}</b>
                      <small className="block text-tenue">{[j.vehiculo, j.estado_jornada === 'ABIERTA' ? 'En ruta' : 'Jornada cerrada'].filter(Boolean).join(' · ')}</small>
                    </div>
                  ),
                },
                { titulo: 'Esperado', className: 'text-right', celda: (j) => bs(j.esperado) },
                { titulo: 'Entregado', className: 'text-right', celda: (j) => (j.entregado == null ? '—' : bs(j.entregado)) },
                { titulo: 'Diferencia', className: 'text-right', celda: (j) => <Diferencia valor={j.diferencia} /> },
                { titulo: 'Arqueo', celda: (j) => ESTADO_ARQUEO(j.arqueo) },
                {
                  titulo: '',
                  className: 'text-right',
                  celda: (j) =>
                    !j.arqueo ? (
                      <Boton variante="secundario" onClick={() => setArquear(j)}>
                        Arquear
                      </Boton>
                    ) : j.arqueo.estado === 'DECLARADO' ? (
                      <Boton onClick={() => setConfirmar(j.arqueo)}>Confirmar</Boton>
                    ) : null,
                },
              ]}
            />
          </Panel>
          <Panel titulo="Cierres del mostrador">
            <Tabla
              filas={d.cierres_mostrador}
              clave={(a) => a.id}
              vacio="Sin cierres del mostrador ese día."
              columnas={[
                { titulo: 'Responsable', celda: (a) => <b>{a.responsable ?? '—'}</b> },
                { titulo: 'Hora', celda: (a) => hora(a.declarado_en) },
                { titulo: 'Esperado', className: 'text-right', celda: (a) => bs(a.esperado) },
                { titulo: 'Entregado', className: 'text-right', celda: (a) => bs(a.entregado) },
                { titulo: 'Diferencia', className: 'text-right', celda: (a) => <Diferencia valor={a.diferencia} /> },
                { titulo: 'Estado', celda: (a) => ESTADO_ARQUEO(a) },
                { titulo: '', className: 'text-right', celda: (a) => a.estado === 'DECLARADO' && <Boton onClick={() => setConfirmar(a)}>Confirmar</Boton> },
              ]}
            />
          </Panel>
          <Panel titulo="Pagos QR" subtitulo="Conciliar = el dinero llegó al banco. Rechazar = no se acreditó (el cobro queda anulado).">
            <Tabla
              filas={d.pagos_qr}
              clave={(p) => p.id}
              vacio="Sin pagos QR ese día."
              columnas={[
                { titulo: 'Hora', celda: (p) => hora(p.hora) },
                {
                  titulo: 'Referencia',
                  celda: (p) => (
                    <div>
                      <b>{p.referencia ?? '—'}</b>
                      <small className="block text-tenue">{[p.guia && `Guía ${p.guia}`, p.cobrado_por].filter(Boolean).join(' · ')}</small>
                    </div>
                  ),
                },
                { titulo: 'Importe', className: 'text-right', celda: (p) => bs(p.importe) },
                {
                  titulo: 'Estado',
                  celda: (p) =>
                    p.estado === 'RECHAZADO' ? <Insignia tono="rojo">Rechazado</Insignia> : p.conciliado ? <Insignia tono="verde">Conciliado{p.conciliado_por ? ` · ${p.conciliado_por}` : ''}</Insignia> : <Insignia tono="amarillo">Sin conciliar</Insignia>,
                },
                {
                  titulo: '',
                  className: 'text-right',
                  celda: (p) =>
                    p.estado === 'CONFIRMADO' &&
                    !p.conciliado && (
                      <span className="inline-flex gap-2">
                        <Boton variante="fantasma" onClick={() => setRechazarQr(p)}>
                          Rechazar
                        </Boton>
                        <Boton variante="secundario" cargando={conciliar.isPending && conciliar.variables?.p.id === p.id} onClick={() => conciliar.mutate({ p, resultado: 'CONCILIADO' })}>
                          Conciliar
                        </Boton>
                      </span>
                    ),
                },
              ]}
            />
          </Panel>
        </>
      )}
      {arquear && <Arquear j={arquear} onCerrar={() => setArquear(null)} />}
      {confirmar && <Confirmar a={confirmar} onCerrar={() => setConfirmar(null)} />}
      {rechazarQr && (
        <DialogoTexto
          titulo={`Rechazar el pago QR ${rechazarQr.referencia ?? ''}`}
          etiqueta="Por qué no se acreditó"
          textoBoton="Rechazar pago"
          obligatorio
          peligro
          cargando={conciliar.isPending}
          error={conciliar.errores.observaciones ?? conciliar.errores.pago}
          onAceptar={(observaciones) => conciliar.mutate({ p: rechazarQr, resultado: 'RECHAZADO', observaciones })}
          onCerrar={() => setRechazarQr(null)}
        />
      )}
    </div>
  );
}

const num = (s: string) => (s.trim() === '' ? null : Number(s.replace(',', '.')));

function Arquear({ j, onCerrar }: { j: FilaJornada; onCerrar: () => void }) {
  const [monto, setMonto] = useState('');
  const [porBillete, setPorBillete] = useState(false);
  const [conteo, setConteo] = useState<Denominaciones>({});
  const [obs, setObs] = useState('');
  const total = porBillete ? sumaConteo(conteo) : num(monto);
  const g = useGuardar(
    () =>
      datos(
        api.POST('/caja/jornadas/{jornada}/arquear', {
          params: { path: { jornada: j.jornada_id } as never },
          body: { importe_entregado: total, denominaciones: porBillete ? conteo : null, observaciones: obs.trim() || null } as never,
        }),
      ),
    { invalidar: [['caja']], exito: 'Arqueo registrado', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo={`Arquear a ${j.mensajero ?? 'el mensajero'}`}
      ancho="max-w-xl"
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="check" cargando={g.isPending} disabled={total == null} onClick={() => g.mutate(undefined)}>
            Registrar arqueo
          </Boton>
        </>
      }
    >
      <p className="text-sm">
        Cobró en efectivo <b>{bs(j.esperado)}</b>. Contá lo que entrega con el mensajero delante: el arqueo queda confirmado.
      </p>
      <Interruptor etiqueta="Contar por billete y moneda" checked={porBillete} onChange={setPorBillete} />
      {porBillete ? <ConteoEfectivo valor={conteo} onCambiar={setConteo} /> : <Campo etiqueta="Efectivo entregado (Bs) *" inputMode="decimal" value={monto} onChange={(e) => setMonto(e.target.value)} error={g.errores.importe_entregado} autoFocus />}
      {g.errores.denominaciones && <Aviso>{g.errores.denominaciones}</Aviso>}
      {total != null && (
        <p className="text-sm">
          Diferencia: <Diferencia valor={Math.round((total - j.esperado) * 100) / 100} />
        </p>
      )}
      <AreaTexto etiqueta="Observaciones" value={obs} onChange={(e) => setObs(e.target.value)} />
    </Modal>
  );
}

export function Confirmar({ a, onCerrar }: { a: Arqueo; onCerrar: () => void }) {
  const [coincide, setCoincide] = useState(true);
  const [monto, setMonto] = useState('');
  const [obs, setObs] = useState('');
  const g = useGuardar(
    () =>
      datos(
        api.POST('/caja/arqueos/{arqueo}/confirmar', {
          params: { path: { arqueo: a.id } as never },
          body: { importe_contado: coincide ? null : num(monto), observaciones: obs.trim() || null } as never,
        }),
      ),
    { invalidar: [['caja']], exito: coincide ? 'Arqueo confirmado' : 'Diferencia registrada', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo="Confirmar arqueo"
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="check" cargando={g.isPending} disabled={!coincide && num(monto) == null} onClick={() => g.mutate(undefined)}>
            {coincide ? 'Confirmar' : 'Registrar diferencia'}
          </Boton>
        </>
      }
    >
      <dl className="grid grid-cols-3 gap-2 text-sm">
        <div>
          <dt className="text-tenue">Esperado</dt>
          <dd className="font-semibold">{bs(a.esperado)}</dd>
        </div>
        <div>
          <dt className="text-tenue">Declarado</dt>
          <dd className="font-semibold">{bs(a.entregado)}</dd>
        </div>
        <div>
          <dt className="text-tenue">Diferencia</dt>
          <dd>
            <Diferencia valor={a.diferencia} />
          </dd>
        </div>
      </dl>
      {a.observaciones && <p className="text-sm text-tenue">«{a.observaciones}»</p>}
      <Interruptor etiqueta="Lo que conté coincide con lo declarado" checked={coincide} onChange={setCoincide} />
      {!coincide && <Campo etiqueta="Lo que contaste (Bs) *" inputMode="decimal" value={monto} onChange={(e) => setMonto(e.target.value)} error={g.errores.importe_contado} autoFocus />}
      <AreaTexto etiqueta="Observaciones" value={obs} onChange={(e) => setObs(e.target.value)} />
    </Modal>
  );
}

function Bandeja({ q }: { q: { isPending: boolean; isError: boolean; error: Error | null; data?: Declarado[] } }) {
  const [confirmar, setConfirmar] = useState<Arqueo | null>(null);
  return (
    <Panel titulo="Arqueos por confirmar" subtitulo="Cierres declarados desde la app del mensajero o el mostrador, esperando que el cajero cuente el efectivo.">
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error?.message}</Aviso>}
      {q.data && (
        <Tabla
          filas={q.data}
          clave={(a) => a.id}
          vacio="No hay arqueos por confirmar."
          columnas={[
            {
              titulo: 'Quién',
              celda: (a) => (
                <div>
                  <b>{a.responsable ?? '—'}</b>
                  <small className="block text-tenue">{[a.origen === 'MENSAJERO' ? 'Mensajero' : 'Mostrador', a.sucursal].filter(Boolean).join(' · ')}</small>
                </div>
              ),
            },
            { titulo: 'Declarado', celda: (a) => (a.declarado_en ? new Date(a.declarado_en).toLocaleString('es-BO', { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/La_Paz' }) : '—') },
            { titulo: 'Esperado', className: 'text-right', celda: (a) => bs(a.esperado) },
            { titulo: 'Entregado', className: 'text-right', celda: (a) => bs(a.entregado) },
            { titulo: 'Diferencia', className: 'text-right', celda: (a) => <Diferencia valor={a.diferencia} /> },
            { titulo: '', className: 'text-right', celda: (a) => <Boton onClick={() => setConfirmar(a)}>Confirmar</Boton> },
          ]}
        />
      )}
      {confirmar && <Confirmar a={confirmar} onCerrar={() => setConfirmar(null)} />}
    </Panel>
  );
}
