import { useEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { QRCodeSVG } from 'qrcode.react';
import { api, datos } from '@/api/cliente';
import { useAviso } from '@comun/ui/aviso';
import { Boton, Icono } from '@comun/ui/basicos';
import { bs } from '@comun/ui/formato';

/** `CobrosQr::json`: un QR de pago y su estado. */
export type CobroQr = { codigo: string; estado: string; monto: number; qr: string | null; vence_en: string; segundos_restantes: number | null; pagado_en: string | null };

/** El proveedor simulado (desarrollo y demo) arma el texto `SIMULADO|codigo|monto`: se puede "pagar" desde la app. */
const esSimulado = (c: CobroQr) => !!c.qr?.startsWith('SIMULADO|');

const reloj = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;

/**
 * Pago con QR: el código para escanear desde la app del banco, la cuenta regresiva (10 minutos) y el
 * estado al día (consulta cada 3 s mientras espera). Vencido: "Generar otro".
 */
export function PagoQr({
  clave,
  inicial,
  consultar,
  regenerar,
  onPagado,
}: {
  clave: unknown[];
  inicial: CobroQr;
  consultar: () => Promise<CobroQr>;
  regenerar: () => Promise<CobroQr>;
  onPagado?: () => void;
}) {
  const qc = useQueryClient();
  const avisar = useAviso();
  const [generando, setGenerando] = useState(false);
  const q = useQuery({
    queryKey: clave,
    queryFn: consultar,
    initialData: inicial,
    refetchInterval: (c) => (c.state.data?.estado === 'ESPERANDO' ? 3000 : false),
  });
  const cobro = q.data;
  const [quedan, setQuedan] = useState(cobro.segundos_restantes ?? 0);

  useEffect(() => {
    if (cobro.estado !== 'ESPERANDO') return;
    const fin = Date.now() + (cobro.segundos_restantes ?? 0) * 1000;
    const tic = () => setQuedan(Math.max(0, Math.ceil((fin - Date.now()) / 1000)));
    tic();
    const t = setInterval(tic, 1000);
    return () => clearInterval(t);
  }, [cobro.codigo, cobro.estado, cobro.segundos_restantes]);

  const pagado = cobro.estado === 'PAGADO';
  useEffect(() => {
    if (pagado) onPagado?.();
    // Solo cuando cambia a pagado.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pagado]);

  const otro = async () => {
    setGenerando(true);
    try {
      qc.setQueryData(clave, await regenerar());
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setGenerando(false);
    }
  };

  const simular = async () => {
    try {
      qc.setQueryData(clave, (await datos(api.POST('/cli/pagos-qr/{codigo}/simular-pago', { params: { path: { codigo: cobro.codigo } } }))).data as unknown as CobroQr);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    }
  };

  if (pagado)
    return (
      <div className="flex flex-col items-center gap-2 py-4 text-center" role="status">
        <span className="grid size-14 place-items-center rounded-full bg-exito/10 text-exito">
          <Icono nombre="check_circle" className="text-3xl" />
        </span>
        <b className="text-lg">Pago recibido</b>
        <p className="text-sm text-tenue">{bs(cobro.monto)} · te enviamos la factura por correo</p>
      </div>
    );

  const vencido = cobro.estado === 'VENCIDO' || cobro.estado === 'ANULADO' || (cobro.estado === 'ESPERANDO' && quedan === 0);

  return (
    <div className="flex flex-col items-center gap-3 text-center">
      <b className="text-2xl">{bs(cobro.monto)}</b>
      <div className={`rounded-marca border border-borde bg-white p-3 ${vencido ? 'opacity-30' : ''}`}>
        {cobro.qr?.startsWith('data:image') ? <img src={cobro.qr} alt="QR de pago" className="size-48" /> : <QRCodeSVG value={cobro.qr ?? cobro.codigo} size={192} title="QR de pago" />}
      </div>
      {vencido ? (
        <>
          <p className="text-sm text-peligro">El QR venció.</p>
          <Boton icono="refresh" cargando={generando} onClick={otro}>
            Generar otro
          </Boton>
        </>
      ) : (
        <>
          <p className="flex items-center gap-2 text-sm text-tenue" role="status">
            <Icono nombre="progress_activity" className="animate-spin" /> Esperando pago… vence en {reloj(quedan)}
          </p>
          <p className="max-w-xs text-xs text-tenue">Escanea el código desde la app de tu banco. Esta pantalla se actualiza sola cuando llega el pago.</p>
          {esSimulado(cobro) && (
            <Boton variante="secundario" icono="science" onClick={simular}>
              Simular pago (pruebas)
            </Boton>
          )}
        </>
      )}
    </div>
  );
}
