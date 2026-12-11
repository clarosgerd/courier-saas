import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, ErrorApi } from '@/api/cliente';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Icono } from '@comun/ui/basicos';
import { Interruptor } from '@comun/ui/campos';
import { bs } from '@comun/ui/formato';
import { Opcion, type PropsPaso } from './comun';

/** `POST /cli/envios/validar`: la tarifa recalculada con todo lo elegido. */
export type Validacion = {
  cotizacion: { total: number; flete: number; seguro: number; recargos: { concepto: string; importe: number }[]; peso_tarifable_kg: number };
  modalidad_pago: string;
  recojo: { desde: string; hasta: string; programado?: boolean } | null;
  cupon: { cubre: number; resto: number } | null;
};

/** Lo que respondió el padrón del SIN, en palabras para el cliente. */
const TEXTO_NIT = {
  VALIDO: ['exito', 'Tu NIT está activo en el padrón del SIN.'],
  INVALIDO: ['alerta', 'El SIN no reconoce este NIT. Revisa que esté bien escrito antes de continuar.'],
  NO_DISPONIBLE: ['info', 'No pudimos verificarlo ahora; puedes continuar igual.'],
} as const;

/** CLI-08 · Paso 4: cómo se paga (QR, al mensajero, por cobrar o a crédito), cupón, saldo a favor y factura. */
export function PasoPago({ b, cambiar, errores, tarifa }: PropsPaso & { tarifa: Validacion | null }) {
  const { perfil } = useSesion();
  const [cupon, setCupon] = useState(b.pago.cupon);
  const [errorCupon, setErrorCupon] = useState<string | null>(null);
  const [aplicando, setAplicando] = useState(false);
  const [nit, setNit] = useState<{ para: string; estado: keyof typeof TEXTO_NIT } | null>(null);
  const [verificando, setVerificando] = useState(false);
  const saldo = useQuery({ queryKey: ['saldo-a-favor'], queryFn: async () => (await datos(api.GET('/cli/saldo-a-favor'))).data.saldo_a_favor });
  const p = b.pago;
  const recojo = b.entrega_courier === 'RECOJO';
  const conDescuento = p.medio === 'QR' || p.medio === 'MENSAJERO';
  const cod = Number(b.monto_cod.replace(',', '.')) > 0;

  const medio = (m: typeof p.medio) => cambiar({ pago: { ...p, medio: m } });

  const aplicar = async () => {
    setErrorCupon(null);
    if (!cupon.trim()) {
      cambiar({ pago: { ...p, cupon: '' } });
      return;
    }
    setAplicando(true);
    try {
      await datos(
        api.POST('/cli/cupones/validar', {
          body: { codigo: cupon.trim(), importe: tarifa?.cotizacion.total ?? 0, servicio_id: Number(b.servicio_id), peso_kg: tarifa?.cotizacion.peso_tarifable_kg ?? null } as never,
        }),
      );
      cambiar({ pago: { ...p, cupon: cupon.trim().toUpperCase() } });
    } catch (e) {
      setErrorCupon(e instanceof ErrorApi ? (Object.values(e.campos)[0]?.[0] ?? e.message) : 'No pudimos validar el cupón.');
    } finally {
      setAplicando(false);
    }
  };

  return (
    <div className="space-y-6">
      <section className="space-y-3">
        <h3 className="font-semibold">¿Cómo pagas?</h3>
        <div className="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Medio de pago">
          <Opcion nombre="medio" elegida={p.medio === 'QR'} onElegir={() => medio('QR')} icono="qr_code_2" titulo="Pagar ahora con QR" detalle="Desde la app de tu banco" />
          <Opcion
            nombre="medio"
            elegida={p.medio === 'MENSAJERO'}
            onElegir={() => medio('MENSAJERO')}
            icono="payments"
            titulo={recojo ? 'Pagar al mensajero' : 'Pagar en la sucursal'}
            detalle={recojo ? 'Cuando pase a recoger' : 'Cuando lo dejes'}
          />
          {!cod && (
            <Opcion nombre="medio" elegida={p.medio === 'POR_COBRAR'} onElegir={() => medio('POR_COBRAR')} icono="person_pin" titulo="Que pague el destinatario" detalle="Por cobrar, al entregar" />
          )}
          {perfil?.usuario.puede_credito && (
            <Opcion nombre="medio" elegida={p.medio === 'CREDITO'} onElegir={() => medio('CREDITO')} icono="account_balance" titulo="A la cuenta de la empresa" detalle="Crédito" />
          )}
        </div>
        {errores['pago.medio'] && <Aviso>{errores['pago.medio']}</Aviso>}
      </section>

      {conDescuento && (
        <section className="space-y-3">
          <div className="flex flex-wrap items-end gap-2">
            <div className="w-56">
              <Campo etiqueta="Cupón" name="cupon" value={cupon} onChange={(e) => setCupon(e.target.value.toUpperCase())} error={errorCupon ?? errores['pago.cupon']} placeholder="BIENVENIDA10" />
            </div>
            <Boton type="button" variante="secundario" cargando={aplicando} onClick={aplicar} className={errorCupon || errores['pago.cupon'] ? 'mb-5' : ''}>
              {p.cupon && cupon === p.cupon ? 'Aplicado' : 'Aplicar'}
            </Boton>
          </div>
          {tarifa?.cupon && p.cupon && (
            <p className="flex items-center gap-1 text-sm text-exito">
              <Icono nombre="sell" /> El cupón {p.cupon} cubre {bs(tarifa.cupon.cubre)}
            </p>
          )}
          {(saldo.data ?? 0) > 0 && (
            <Interruptor
              etiqueta={`Usar mi saldo a favor (${bs(saldo.data)})`}
              ayuda="Paga lo que pueda; el resto, con el medio elegido"
              checked={p.saldo_favor}
              onChange={(saldo_favor) => cambiar({ pago: { ...p, saldo_favor } })}
            />
          )}
        </section>
      )}

      <section className="space-y-3">
        <h3 className="font-semibold">Factura</h3>
        <div className="grid gap-3 sm:grid-cols-2">
          <Campo etiqueta="NIT o CI" name="factura_nit" value={b.factura.nit_ci} onChange={(e) => cambiar({ factura: { ...b.factura, nit_ci: e.target.value } })} error={errores['factura.nit_ci']} />
          <Campo
            etiqueta="Razón social"
            name="factura_razon"
            value={b.factura.razon_social}
            onChange={(e) => cambiar({ factura: { ...b.factura, razon_social: e.target.value } })}
            error={errores['factura.razon_social']}
          />
        </div>
        {/^\d{7,20}$/.test(b.factura.nit_ci.trim()) && (
          <div className="flex flex-wrap items-center gap-3">
            <Boton
              variante="secundario"
              icono="travel_explore"
              cargando={verificando}
              onClick={async () => {
                const para = b.factura.nit_ci.trim();
                setVerificando(true);
                try {
                  const r = (await datos(api.POST('/cli/facturas/verificar-nit', { body: { nit: para } }))).data as unknown as { estado: keyof typeof TEXTO_NIT };
                  setNit({ para, estado: r.estado });
                } catch {
                  setNit({ para, estado: 'NO_DISPONIBLE' });
                } finally {
                  setVerificando(false);
                }
              }}
            >
              Verificar NIT
            </Boton>
            {nit && nit.para === b.factura.nit_ci.trim() && <Aviso tono={TEXTO_NIT[nit.estado][0]}>{TEXTO_NIT[nit.estado][1]}</Aviso>}
          </div>
        )}
      </section>

      {recojo && <Interruptor etiqueta="No tengo impresora: el mensajero imprime las etiquetas" checked={b.imprime_mensajero} onChange={(imprime_mensajero) => cambiar({ imprime_mensajero })} />}
    </div>
  );
}

/** Panel "Tu tarifa": el total con el desglose, lo que cubre el cupón y lo que queda por pagar. */
export function TuTarifa({ tarifa, calculando }: { tarifa: Validacion | null; calculando?: boolean }) {
  if (!tarifa) return null;
  const c = tarifa.cotizacion;
  return (
    <aside className="space-y-3 rounded-marca border border-borde bg-superficie p-4 shadow-tarjeta" aria-label="Tu tarifa">
      <div className="flex items-center justify-between">
        <b>Tu tarifa</b>
        {calculando && <Icono nombre="progress_activity" className="animate-spin text-tenue" />}
      </div>
      <dl className="space-y-1 text-sm">
        <div className="flex justify-between">
          <dt className="text-tenue">Flete</dt>
          <dd>{bs(c.flete)}</dd>
        </div>
        {(c.recargos ?? []).map((r, i) => (
          <div key={i} className="flex justify-between">
            <dt className="text-tenue">{r.concepto}</dt>
            <dd>{bs(Number(r.importe))}</dd>
          </div>
        ))}
        {Number(c.seguro) > 0 && (
          <div className="flex justify-between">
            <dt className="text-tenue">Seguro</dt>
            <dd>{bs(c.seguro)}</dd>
          </div>
        )}
        {tarifa.cupon && (
          <div className="flex justify-between text-exito">
            <dt>Cupón</dt>
            <dd>−{bs(tarifa.cupon.cubre)}</dd>
          </div>
        )}
      </dl>
      <div className="flex items-end justify-between border-t border-borde pt-3">
        <span className="text-sm text-tenue">{tarifa.cupon ? 'A pagar' : 'Total'}</span>
        <b className="text-2xl">{bs(tarifa.cupon ? tarifa.cupon.resto : c.total)}</b>
      </div>
    </aside>
  );
}
