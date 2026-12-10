import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs, entero } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { ConteoEfectivo, sumaConteo, type Denominaciones } from '../caja/Conteo';
import { Diferencia } from '../caja/Caja';
import { MEDIOS } from './comun';

type Totales = { efectivo: number; qr: number; cantidad_cobros: number };
export type ResumenCaja = Totales & {
  desde: string;
  cierres_hoy: number;
  pendiente_dias_anteriores: (Totales & { desde_fecha: string; mensaje: string }) | null;
};
type Cierre = { arqueo_id: number; esperado: number; entregado: number; diferencia: number; qr: number };

/** La API manda la hora "de reloj" (la que escribió la app), así que se muestra tal cual, sin convertir de zona. */
const fechaHora = (iso: string) => `${iso.slice(8, 10)}/${iso.slice(5, 7)} ${iso.slice(11, 16)}`;

export function useCajaMostrador(sucursal: number | null) {
  return useQuery({
    queryKey: ['mostrador', 'caja', sucursal],
    enabled: !!sucursal,
    queryFn: async () => (await datos(api.GET('/mostrador/caja', { params: { query: { sucursal_id: sucursal } as never } }))).data as unknown as ResumenCaja,
  });
}

/** Caja propia del mostrador: lo cobrado desde el último cierre, cerrar caja y vender cupones. */
export function MiCaja({ sucursal }: { sucursal: number }) {
  const caja = useCajaMostrador(sucursal);
  const [cerrando, setCerrando] = useState(false);
  const [vendiendo, setVendiendo] = useState(false);
  const [cierre, setCierre] = useState<Cierre | null>(null);

  if (caja.isLoading || !caja.data) return <Cargando />;
  const c = caja.data;
  return (
    <div className="space-y-4">
      {c.pendiente_dias_anteriores && (
        <Aviso tono="alerta">
          {c.pendiente_dias_anteriores.mensaje} Desde el {c.pendiente_dias_anteriores.desde_fecha}: {bs(c.pendiente_dias_anteriores.efectivo)} en efectivo y{' '}
          {bs(c.pendiente_dias_anteriores.qr)} por QR.
        </Aviso>
      )}
      <div className="grid gap-4 sm:grid-cols-3">
        <Kpi icono="payments" etiqueta="Efectivo en caja" valor={bs(c.efectivo)} detalle={`Desde ${fechaHora(c.desde)}`} tono="verde" />
        <Kpi icono="qr_code_2" etiqueta="Cobrado por QR" valor={bs(c.qr)} />
        <Kpi icono="receipt" etiqueta="Cobros" valor={entero(c.cantidad_cobros)} detalle={c.cierres_hoy ? `${c.cierres_hoy} cierre(s) hoy` : 'Sin cierres hoy'} tono="naranja" />
      </div>
      <Panel
        titulo="Cierre de caja"
        subtitulo="Declarás el efectivo que entregás; un cajero lo confirma en Caja y arqueos."
        accion={
          <div className="flex gap-2">
            <Boton variante="secundario" icono="confirmation_number" onClick={() => setVendiendo(true)}>
              Vender cupón
            </Boton>
            <Boton icono="lock" disabled={!c.cantidad_cobros} onClick={() => setCerrando(true)}>
              Cerrar caja
            </Boton>
          </div>
        }
      >
        {cierre ? (
          <div className="space-y-1 text-sm">
            <p>
              Cierre declarado (arqueo #{cierre.arqueo_id}). Esperado {bs(cierre.esperado)}, entregado {bs(cierre.entregado)}: <Diferencia valor={cierre.diferencia} />
            </p>
            <p className="text-tenue">QR del período: {bs(cierre.qr)}.</p>
          </div>
        ) : (
          <p className="text-sm text-tenue">{c.cantidad_cobros ? 'Contá el efectivo antes de cerrar.' : 'No hay cobros desde el último cierre.'}</p>
        )}
      </Panel>
      {cerrando && <CerrarCaja sucursal={sucursal} esperado={c.efectivo} onCerrar={() => setCerrando(false)} onListo={setCierre} />}
      {vendiendo && <VenderCupon sucursal={sucursal} onCerrar={() => setVendiendo(false)} />}
    </div>
  );
}

function CerrarCaja({ sucursal, esperado, onCerrar, onListo }: { sucursal: number; esperado: number; onCerrar: () => void; onListo: (c: Cierre) => void }) {
  const [porConteo, setPorConteo] = useState(false);
  const [conteo, setConteo] = useState<Denominaciones>({});
  const [importe, setImporte] = useState('');
  const [obs, setObs] = useState('');
  const entregado = porConteo ? sumaConteo(conteo) : Number(importe || 0);
  const g = useGuardar(
    async () =>
      (
        await datos(
          api.POST('/mostrador/caja/cerrar', {
            body: { sucursal_id: sucursal, importe_entregado: entregado, denominaciones: porConteo ? conteo : null, observaciones: obs || null } as never,
          }),
        )
      ).data as unknown as Cierre,
    {
      invalidar: [['mostrador', 'caja']],
      exito: 'Caja cerrada: queda por confirmar.',
      alTerminar: (r) => {
        onListo(r);
        onCerrar();
      },
    },
  );
  return (
    <Modal
      abierto
      titulo="Cerrar caja"
      onCerrar={onCerrar}
      pie={
        <Boton icono="lock" cargando={g.isPending} disabled={!porConteo && importe === ''} onClick={() => g.mutate(undefined)}>
          Declarar cierre
        </Boton>
      }
    >
      <div className="space-y-4">
        {g.errores.caja && <Aviso>{g.errores.caja}</Aviso>}
        <p className="text-sm">
          Efectivo esperado: <b>{bs(esperado)}</b>
        </p>
        <Interruptor etiqueta="Contar por billete y moneda" checked={porConteo} onChange={setPorConteo} />
        {porConteo ? (
          <ConteoEfectivo valor={conteo} onCambiar={setConteo} />
        ) : (
          <Campo etiqueta="Efectivo que entregás (Bs)" type="number" min={0} step="0.01" value={importe} onChange={(e) => setImporte(e.target.value)} error={g.errores.importe_entregado} />
        )}
        <p className="text-sm">
          Diferencia: <Diferencia valor={Math.round((entregado - esperado) * 100) / 100} />
        </p>
        <AreaTexto etiqueta="Observaciones" value={obs} onChange={(e) => setObs(e.target.value)} rows={2} />
      </div>
    </Modal>
  );
}

type Venta = { cupon: { codigo: string }; cobro: { medio: string; importe: number; cambio: number | null } };

function VenderCupon({ sucursal, onCerrar }: { sucursal: number; onCerrar: () => void }) {
  const [codigo, setCodigo] = useState('');
  const [medio, setMedio] = useState('EFECTIVO');
  const [recibido, setRecibido] = useState('');
  const [referencia, setReferencia] = useState('');
  const [nit, setNit] = useState('');
  const [razon, setRazon] = useState('');
  const [venta, setVenta] = useState<Venta | null>(null);
  const g = useGuardar(
    async () =>
      (
        await datos(
          api.POST('/mostrador/cupones/venta', {
            body: {
              sucursal_id: sucursal,
              codigo: codigo.trim().toUpperCase(),
              cobro: medio === 'EFECTIVO' ? { medio, recibido: Number(recibido || 0) } : { medio, referencia },
              factura: nit || razon ? { nit_ci: nit || null, razon_social: razon || null } : null,
            } as never,
          }),
        )
      ).data as unknown as Venta,
    { invalidar: [['mostrador', 'caja']], exito: 'Cupón vendido.', alTerminar: setVenta },
  );
  return (
    <Modal
      abierto
      titulo="Vender cupón"
      onCerrar={onCerrar}
      pie={
        venta ? (
          <Boton onClick={onCerrar}>Listo</Boton>
        ) : (
          <Boton icono="point_of_sale" cargando={g.isPending} disabled={!codigo.trim()} onClick={() => g.mutate(undefined)}>
            Cobrar cupón
          </Boton>
        )
      }
    >
      {venta ? (
        <div className="space-y-1 text-sm">
          <p>
            Cupón <b>{venta.cupon.codigo}</b> vendido por {bs(venta.cobro.importe)} ({venta.cobro.medio === 'QR' ? 'QR' : 'efectivo'}).
          </p>
          {venta.cobro.cambio != null && (
            <p className="text-lg">
              Cambio: <b>{bs(venta.cobro.cambio)}</b>
            </p>
          )}
        </div>
      ) : (
        <div className="space-y-4">
          <Campo etiqueta="Código del cupón" value={codigo} onChange={(e) => setCodigo(e.target.value)} error={g.errores.codigo} placeholder="NAV26-0001" />
          <Grilla>
            <Selector etiqueta="Medio de pago" opciones={MEDIOS} value={medio} onChange={(e) => setMedio(e.target.value)} />
            {medio === 'EFECTIVO' ? (
              <Campo etiqueta="Recibido (Bs)" type="number" min={0} step="0.01" value={recibido} onChange={(e) => setRecibido(e.target.value)} error={g.errores['cobro.recibido']} />
            ) : (
              <Campo etiqueta="Referencia del QR" value={referencia} onChange={(e) => setReferencia(e.target.value)} error={g.errores['cobro.referencia']} />
            )}
          </Grilla>
          <Grilla>
            <Campo etiqueta="NIT / CI para la factura" value={nit} onChange={(e) => setNit(e.target.value)} />
            <Campo etiqueta="Razón social" value={razon} onChange={(e) => setRazon(e.target.value)} />
          </Grilla>
        </div>
      )}
    </Modal>
  );
}
