import { useState, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, ErrorApi } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { PagoQr, type CobroQr } from '@/ui/PagoQr';
import { Aviso, Boton, Campo, Cargando, Panel, Vacio } from '@comun/ui/basicos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { useAbrirFactura } from './util';

type Estado = paths['/cli/estado-cuenta']['get']['responses']['200']['content']['application/json']['data'];
type Movimiento = Estado['movimientos'][number];

/**
 * Estado de cuenta (clientes a crédito): saldo, vencido y crédito disponible; los movimientos con el
 * saldo acumulado y los cortes mensuales (la factura agrupada de cada mes). "Pagar saldo con QR"
 * paga todo o una parte; al confirmarse el pago abona la cuenta.
 */
export function EstadoCuenta() {
  const [rango, setRango] = useState({ desde: '', hasta: '' });
  const [pagando, setPagando] = useState(false);
  const { abrir, abriendo } = useAbrirFactura();
  const consulta = Object.fromEntries(Object.entries(rango).filter(([, v]) => v));
  const q = useQuery({
    queryKey: ['estado-cuenta', consulta],
    queryFn: async () => (await datos(api.GET('/cli/estado-cuenta', { params: { query: consulta as never } }))).data as Estado,
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const e = q.data;

  return (
    <div className="space-y-5">
      {e.vencido > 0 && (
        <Aviso>
          Tu cuenta tiene un saldo vencido de <b>{bs(e.vencido)}</b>
          {e.dias_mora > 0 && ` (${e.dias_mora} día${e.dias_mora === 1 ? '' : 's'} de mora)`}. Págalo para seguir enviando a crédito.
        </Aviso>
      )}
      <section className="grid gap-4 sm:grid-cols-3">
        <Kpi
          icono="account_balance_wallet"
          etiqueta="Saldo actual"
          valor={bs(e.saldo)}
          detalle={e.ultimo_pago ? `Último pago: ${diaCorto(String(e.ultimo_pago))}` : `${e.dias_credito} días de crédito`}
        />
        <Kpi icono="event_busy" etiqueta="Saldo vencido" valor={bs(e.vencido)} detalle={e.vencido > 0 ? 'Págalo cuanto antes' : 'Cuenta al día'} tono={e.vencido > 0 ? 'rojo' : 'verde'} />
        <Kpi icono="credit_score" etiqueta="Crédito disponible" valor={bs(e.disponible)} detalle={`de ${bs(e.linea)}`} tono="naranja" />
      </section>

      <div className="flex flex-wrap gap-2">
        {e.qr_pendiente ? (
          <Boton icono="qr_code_2" onClick={() => setPagando(true)}>
            Ver el QR en curso ({bs(e.qr_pendiente.monto)})
          </Boton>
        ) : (
          e.saldo > 0 && (
            <Boton icono="qr_code_2" onClick={() => setPagando(true)}>
              Pagar saldo con QR
            </Boton>
          )
        )}
      </div>

      <Panel titulo="Movimientos" subtitulo="Cargos (envíos a crédito) y abonos (pagos), con el saldo después de cada uno">
        <div className="mb-4 grid grid-cols-2 gap-3 sm:max-w-md">
          <Campo etiqueta="Desde" name="desde" type="date" value={rango.desde} max={rango.hasta || undefined} onChange={(ev) => setRango({ ...rango, desde: ev.target.value })} />
          <Campo etiqueta="Hasta" name="hasta" type="date" value={rango.hasta} min={rango.desde || undefined} onChange={(ev) => setRango({ ...rango, hasta: ev.target.value })} />
        </div>
        {rango.desde && (
          <p className="mb-2 text-sm text-tenue">
            Saldo al {diaCorto(rango.desde)}: {bs(e.saldo_inicial)}
          </p>
        )}
        <div className="hidden md:block">
          <Tabla
            filas={e.movimientos}
            clave={(m) => `${m.fecha}-${m.descripcion}-${m.saldo}`}
            vacio="No hay movimientos en esas fechas."
            columnas={[
              { titulo: 'Fecha', celda: (m) => diaCorto(m.fecha) },
              { titulo: 'Detalle', celda: (m) => <Detalle m={m} /> },
              { titulo: 'Cargo', celda: (m) => (m.cargo != null ? bs(m.cargo) : ''), className: 'text-right' },
              { titulo: 'Abono', celda: (m) => (m.abono != null ? <span className="text-exito">{bs(m.abono)}</span> : ''), className: 'text-right' },
              { titulo: 'Saldo', celda: (m) => <b>{bs(m.saldo)}</b>, className: 'text-right' },
            ]}
          />
        </div>
        <ul className="divide-y divide-borde md:hidden" aria-label="Movimientos">
          {e.movimientos.length === 0 && <Vacio texto="No hay movimientos en esas fechas." />}
          {e.movimientos.map((m) => (
            <li key={`${m.fecha}-${m.descripcion}-${m.saldo}`} className="flex items-start justify-between gap-3 py-3 text-sm">
              <span className="min-w-0 flex-1">
                <Detalle m={m} />
                <small className="block text-tenue">
                  {diaCorto(m.fecha)} · saldo {bs(m.saldo)}
                </small>
              </span>
              {m.abono != null ? <b className="text-exito">−{bs(m.abono)}</b> : <b>{bs(m.cargo)}</b>}
            </li>
          ))}
        </ul>
      </Panel>

      {e.cortes.length > 0 && (
        <Panel titulo="Cortes mensuales" subtitulo="La factura de cada mes con tus envíos a crédito">
          <ul className="divide-y divide-borde text-sm">
            {e.cortes.map((c) => (
              <li key={c.factura_id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <span>
                  <b className="block">Corte {c.periodo}</b>
                  <small className="text-tenue">
                    {c.guias} guía{c.guias === 1 ? '' : 's'}
                    {c.numero && ` · factura N.º ${c.numero}`}
                  </small>
                </span>
                <span className="flex items-center gap-3">
                  {c.estado !== 'EMITIDA' && <Insignia tono="amarillo">En proceso</Insignia>}
                  <b>{bs(c.importe)}</b>
                  {c.estado === 'EMITIDA' && (
                    <Boton
                      variante="secundario"
                      icono="picture_as_pdf"
                      cargando={abriendo === String(c.factura_id)}
                      onClick={() => abrir(String(c.factura_id))}
                      aria-label={`PDF del corte ${c.periodo}`}
                    >
                      PDF
                    </Boton>
                  )}
                </span>
              </li>
            ))}
          </ul>
        </Panel>
      )}

      <PagarSaldo abierto={pagando} saldo={e.saldo} pendiente={e.qr_pendiente as CobroQr | null} onCerrar={() => setPagando(false)} />
    </div>
  );
}

function Detalle({ m }: { m: Movimiento }) {
  return (
    <span className="block">
      {m.descripcion ?? m.tipo}
      {m.guia && <small className="text-tenue"> · {m.guia}</small>}
      {m.vence_en && m.cargo != null && <small className="block text-tenue">Vence el {diaCorto(m.vence_en)}</small>}
    </span>
  );
}

/** Elegir cuánto pagar (por defecto todo el saldo) y luego el QR con la espera del pago. */
function PagarSaldo({ abierto, saldo, pendiente, onCerrar }: { abierto: boolean; saldo: number; pendiente: CobroQr | null; onCerrar: () => void }) {
  const qc = useQueryClient();
  const [parte, setParte] = useState(false);
  const [importe, setImporte] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [enviando, setEnviando] = useState(false);
  const [cobro, setCobro] = useState<CobroQr | null>(null);
  const actual = cobro ?? pendiente;

  const emitir = async (monto?: number) => (await datos(api.POST('/cli/estado-cuenta/qr', { body: { importe: monto ?? null } as never }))).data as unknown as CobroQr;
  const consultar = async () => (await datos(api.GET('/cli/estado-cuenta/qr'))).data as unknown as CobroQr;

  const cerrar = () => {
    setCobro(null);
    setParte(false);
    setImporte('');
    setError(null);
    qc.invalidateQueries({ queryKey: ['estado-cuenta'] });
    onCerrar();
  };

  const generar = async (ev: FormEvent) => {
    ev.preventDefault();
    setError(null);
    const monto = parte ? Number(importe.replace(',', '.')) : undefined;
    if (parte && !(monto! >= 1)) return setError('Escribe un importe de al menos Bs 1.');
    if (parte && monto! > saldo) return setError(`No puede superar tu saldo (${bs(saldo)}).`);
    setEnviando(true);
    try {
      setCobro(await emitir(monto));
    } catch (e) {
      setError(e instanceof ErrorApi ? e.message : (e as Error).message);
    } finally {
      setEnviando(false);
    }
  };

  return (
    <Modal abierto={abierto} onCerrar={cerrar} titulo="Pagar saldo con QR">
      {actual ? (
        <PagoQr
          clave={['qr-saldo', actual.codigo]}
          inicial={actual}
          consultar={consultar}
          regenerar={() => emitir(actual.monto)}
          onPagado={() => {
            qc.invalidateQueries({ queryKey: ['estado-cuenta'] });
            qc.invalidateQueries({ queryKey: ['pagos'] });
          }}
        />
      ) : (
        <form onSubmit={generar} className="space-y-4">
          <p className="text-sm">
            Tu saldo es <b>{bs(saldo)}</b>.
          </p>
          <fieldset className="space-y-2 text-sm">
            <legend className="sr-only">Cuánto pagar</legend>
            <label className="flex items-center gap-2">
              <input type="radio" name="cuanto" checked={!parte} onChange={() => setParte(false)} /> Todo el saldo ({bs(saldo)})
            </label>
            <label className="flex items-center gap-2">
              <input type="radio" name="cuanto" checked={parte} onChange={() => setParte(true)} /> Una parte
            </label>
          </fieldset>
          {parte && <Campo etiqueta="Importe (Bs)" name="importe" inputMode="decimal" value={importe} onChange={(ev) => setImporte(ev.target.value)} autoFocus />}
          {error && <Aviso>{error}</Aviso>}
          <Boton type="submit" icono="qr_code_2" cargando={enviando} className="w-full">
            Generar QR
          </Boton>
        </form>
      )}
    </Modal>
  );
}
