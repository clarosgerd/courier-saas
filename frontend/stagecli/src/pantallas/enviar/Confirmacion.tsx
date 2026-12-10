import { Link } from 'react-router';
import { api, datos, descargar } from '@/api/cliente';
import { existe } from '@/rutas';
import { PagoQr, type CobroQr } from '@/ui/PagoQr';
import { useAviso } from '@comun/ui/aviso';
import { Boton, clasesBoton, Icono, Panel } from '@comun/ui/basicos';
import { bs, diaCorto } from '@comun/ui/formato';

/** Respuesta de `POST /cli/envios`. */
export type EnvioCreado = {
  guia: { id: string; numero: string; total: number; medio_pago: string | null; por_pagar: number; pagado_cupon: number; pagado_saldo_favor: number; imprime_mensajero: boolean; total_piezas: number };
  recojo: { desde: string; hasta: string } | null;
  qr: CobroQr | null;
  enlaces: { etiquetas: string; guia_electronica: string; seguimiento: string };
};

/** CLI-09 · El envío quedó creado: pago con QR (si corresponde), etiquetas, guía electrónica y compartir el seguimiento. */
export function Confirmacion({ envio, onOtro }: { envio: EnvioCreado; onOtro: () => void }) {
  const avisar = useAviso();
  const g = envio.guia;
  const bajar = (ruta: string, nombre: string) => descargar(ruta, nombre).catch((e: Error) => avisar(e.message, 'peligro'));
  const whatsapp = `https://wa.me/?text=${encodeURIComponent(`Te envié un paquete. Guía ${g.numero}. Síguelo aquí: ${envio.enlaces.seguimiento}`)}`;

  return (
    <div className="mx-auto max-w-3xl space-y-6">
      <div className="flex flex-col items-center gap-2 text-center">
        <span className="grid size-16 place-items-center rounded-full bg-exito/10 text-exito">
          <Icono nombre="task_alt" className="text-4xl" />
        </span>
        <h1 className="text-2xl font-bold">Tu envío está listo</h1>
        <p className="text-tenue">
          Guía <b className="text-tinta">{g.numero}</b> · {g.total_piezas} {g.total_piezas === 1 ? 'pieza' : 'piezas'} · {bs(g.total)}
        </p>
        {envio.recojo ? (
          <p className="flex items-center gap-1 text-sm">
            <Icono nombre="local_shipping" className="text-marca-texto" /> Pasamos a recogerlo el {diaCorto(envio.recojo.desde)} de {envio.recojo.desde.slice(11, 16)} a{' '}
            {envio.recojo.hasta.slice(11, 16)}
          </p>
        ) : (
          <p className="flex items-center gap-1 text-sm">
            <Icono nombre="storefront" className="text-marca-texto" /> Llévalo a la sucursal que elegiste
          </p>
        )}
      </div>

      {envio.qr ? (
        <Panel titulo="Paga con QR">
          <PagoQr
            clave={['qr-guia', g.id]}
            inicial={envio.qr}
            consultar={async () => (await datos(api.GET('/cli/envios/{guia}/qr', { params: { path: { guia: g.id } } }))).data as unknown as CobroQr}
            regenerar={async () => (await datos(api.POST('/cli/envios/{guia}/qr', { params: { path: { guia: g.id } } }))).data as unknown as CobroQr}
          />
        </Panel>
      ) : (
        g.por_pagar > 0 &&
        g.medio_pago !== 'QR' && (
          <Panel>
            <p className="text-center text-sm">
              {g.medio_pago === 'MENSAJERO' && <>Pagas {bs(g.por_pagar)} al mensajero cuando pase a recogerlo.</>}
              {g.medio_pago === 'SUCURSAL' && <>Pagas {bs(g.por_pagar)} en la sucursal cuando lo dejes.</>}
              {g.medio_pago === 'POR_COBRAR' && <>El destinatario paga {bs(g.por_pagar)} al recibirlo.</>}
              {g.medio_pago === 'CREDITO' && <>Se cargó {bs(g.por_pagar)} a la cuenta de la empresa.</>}
            </p>
          </Panel>
        )
      )}
      {(g.pagado_cupon > 0 || g.pagado_saldo_favor > 0) && (
        <p className="text-center text-sm text-exito">
          {g.pagado_cupon > 0 && `Cupón: ${bs(g.pagado_cupon)}. `}
          {g.pagado_saldo_favor > 0 && `Saldo a favor: ${bs(g.pagado_saldo_favor)}.`}
        </p>
      )}

      <Panel titulo="Etiquetas" subtitulo={g.imprime_mensajero ? 'El mensajero las imprime y las pega al recoger.' : 'Imprímelas y pégalas en cada pieza (10 × 15 cm).'}>
        <div className="flex flex-wrap gap-2">
          <Boton icono="print" onClick={() => bajar(`/cli/envios/${g.id}/etiquetas`, `etiquetas-${g.numero}.pdf`)}>
            Descargar etiquetas
          </Boton>
          <Boton variante="secundario" icono="description" onClick={() => bajar(`/cli/envios/${g.id}/guia-electronica`, `guia-${g.numero}.pdf`)}>
            Guía electrónica
          </Boton>
          <a href={whatsapp} target="_blank" rel="noreferrer" className={clasesBoton('secundario')}>
            <Icono nombre="share" className="text-lg" /> Compartir seguimiento
          </a>
        </div>
      </Panel>

      <div className="flex flex-wrap justify-center gap-2">
        <Boton variante="secundario" icono="add_box" onClick={onOtro}>
          Crear otro envío
        </Boton>
        {existe('/envios') && (
          <Link to={`/envios/${g.id}`} className={clasesBoton('fantasma')}>
            Ver el envío
          </Link>
        )}
      </div>
    </div>
  );
}
