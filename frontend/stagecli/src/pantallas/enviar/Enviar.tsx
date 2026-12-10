import { useState } from 'react';
import { useLocation } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos, ErrorApi } from '@/api/cliente';
import { idUnico } from '@comun/api/http';
import { useSesion } from '@/auth/sesion';
import { Encabezado } from '@/ui/Shell';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Icono, Panel } from '@comun/ui/basicos';
import type { DesdeCotizador } from '../cotizar/Cotizar';
import { borradorInicial, cuerpoEnvio, pasoDelError, type Borrador } from './borrador';
import { Confirmacion, type EnvioCreado } from './Confirmacion';
import { PasoDestinatario } from './PasoDestinatario';
import { PasoPago, TuTarifa, type Validacion } from './PasoPago';
import { PasoPiezas } from './PasoPiezas';
import { PasoRecojo } from './PasoRecojo';

const PASOS = ['Recojo', 'Destinatario', 'Piezas y servicio', 'Pago'];

const errores422 = (e: unknown) => (e instanceof ErrorApi && e.status === 422 ? Object.fromEntries(Object.entries(e.campos).map(([k, v]) => [k, v[0]])) : null);

/** Lo que falta en los pasos 1 y 2 antes de seguir (el resto lo valida la API). */
function faltantes(b: Borrador, paso: number): Record<string, string> {
  const f: Record<string, string> = {};
  if (paso === 0) {
    if (b.entrega_courier === 'RECOJO') {
      if (!b.recojo.direccion_id) f['recojo.direccion_id'] = 'Elige dónde lo recogemos.';
      else if (!b.recojo.horario) f['recojo.desde'] = 'Elige el horario del recojo.';
    } else if (!b.sucursal_origen_id) f.sucursal_origen_id = 'Elige la sucursal donde lo dejas.';
  }
  if (paso === 1) {
    if (!b.destinatario.contacto_id) {
      if (!b.destinatario.nombre.trim()) f['destinatario.nombre'] = 'Indica el nombre.';
      if (!b.destinatario.celular.trim()) f['destinatario.celular'] = 'Indica el celular.';
    }
    if (b.entrega.modo === 'SUCURSAL' && !b.entrega.sucursal_id) f['entrega.sucursal_id'] = 'Elige la sucursal.';
    if (b.entrega.modo === 'DIRECCION' && !b.entrega.direccion_id) f['entrega.direccion_id'] = 'Elige la dirección.';
    if (b.entrega.modo === 'NUEVA') {
      const n = b.entrega.nueva;
      if (!n.ciudad_id) f['entrega.direccion.ciudad_id'] = 'Elige la ciudad.';
      if (!n.calle.trim()) f['entrega.direccion.calle'] = 'Indica la calle.';
      if (!n.referencia.trim()) f['entrega.direccion.referencia'] = 'Indica una referencia.';
      if (n.lat == null) f['entrega.direccion.lat'] = 'Marca el punto en el mapa.';
    }
  }
  return f;
}

/**
 * CLI-05 a 09 · Asistente de pre-guía en 4 pasos. La API valida y calcula la tarifa al pasar al pago
 * y con cada cambio ahí ("Tu tarifa"); al confirmar crea la guía (con una Idempotency-Key, así un
 * doble click o un reintento no la duplica).
 */
export function Enviar() {
  const { perfil } = useSesion();
  const avisar = useAviso();
  const location = useLocation();
  const desde = (location.state as { desdeCotizador?: DesdeCotizador; borrador?: Borrador } | null) ?? {};
  const nuevo = () =>
    desde.borrador ??
    borradorInicial(
      { nombre: perfil?.usuario.nombre ?? '', celular: perfil?.usuario.celular ?? '' },
      { nit_ci: perfil?.cliente.nit || perfil?.cliente.documento?.numero || '', razon_social: perfil?.cliente.razon_social || perfil?.cliente.nombre || '' },
      desde.desdeCotizador,
    );
  const [b, setB] = useState<Borrador>(nuevo);
  const [paso, setPaso] = useState(0);
  const [errores, setErrores] = useState<Record<string, string>>({});
  const [general, setGeneral] = useState<string | null>(null);
  const [avanzando, setAvanzando] = useState(false);
  const [creado, setCreado] = useState<EnvioCreado | null>(null);
  const [clave, setClave] = useState(() => idUnico());

  const cambiar = (parcial: Partial<Borrador>) => setB((x) => ({ ...x, ...parcial }));
  const cuerpo = cuerpoEnvio(b);

  // "Tu tarifa" en el paso del pago: se recalcula con cada cambio (medio, cupón, saldo a favor).
  const tarifa = useQuery({
    queryKey: ['validar-envio', cuerpo],
    queryFn: async () => (await datos(api.POST('/cli/envios/validar', { body: cuerpo as never }))).data as unknown as Validacion,
    enabled: paso === 3,
    placeholderData: (previo) => previo,
    retry: false,
  });
  const erroresPago = tarifa.isError ? (errores422(tarifa.error) ?? {}) : {};

  const mostrarErrores = (e: unknown) => {
    const campos = errores422(e);
    if (!campos) {
      setGeneral((e as Error).message);
      return;
    }
    setErrores(campos);
    setGeneral(null);
    setPaso(Math.min(...Object.keys(campos).map(pasoDelError)));
  };

  const siguiente = async () => {
    setGeneral(null);
    const f = faltantes(b, paso);
    if (Object.keys(f).length) {
      setErrores(f);
      return;
    }
    setErrores({});
    if (paso < 2) {
      setPaso(paso + 1);
      return;
    }
    setAvanzando(true);
    try {
      await datos(api.POST('/cli/envios/validar', { body: cuerpo as never }));
      setPaso(3);
    } catch (e) {
      mostrarErrores(e);
    } finally {
      setAvanzando(false);
    }
  };

  const confirmar = async () => {
    setGeneral(null);
    setAvanzando(true);
    try {
      const r = await datos(api.POST('/cli/envios', { body: cuerpo as never, headers: { 'Idempotency-Key': clave } }));
      setCreado((r as unknown as { data: EnvioCreado }).data);
      avisar('Envío creado');
      window.scrollTo?.({ top: 0 });
    } catch (e) {
      mostrarErrores(e);
    } finally {
      setAvanzando(false);
    }
  };

  const otro = () => {
    setB(borradorInicial({ nombre: perfil?.usuario.nombre ?? '', celular: perfil?.usuario.celular ?? '' }, { nit_ci: b.factura.nit_ci, razon_social: b.factura.razon_social }));
    setCreado(null);
    setPaso(0);
    setErrores({});
    setClave(idUnico());
  };

  if (creado) return <Confirmacion envio={creado} onOtro={otro} />;

  const props = { b, cambiar, errores: paso === 3 ? { ...erroresPago, ...errores } : errores };

  return (
    <div className="space-y-6">
      <Encabezado titulo="Enviar un paquete" />
      <ol className="flex gap-2 overflow-x-auto" aria-label="Pasos">
        {PASOS.map((t, i) => (
          <li key={t} className="flex min-w-fit flex-1 items-center gap-2" aria-current={i === paso ? 'step' : undefined}>
            <button
              type="button"
              disabled={i > paso}
              onClick={() => setPaso(i)}
              className={`flex w-full items-center gap-2 rounded-marca border px-3 py-2 text-sm ${i === paso ? 'border-marca bg-marca/5 font-semibold text-marca-texto' : i < paso ? 'border-borde text-tinta' : 'border-borde text-tenue'}`}
            >
              <span className={`grid size-6 shrink-0 place-items-center rounded-full text-xs ${i < paso ? 'bg-exito text-white' : i === paso ? 'bg-marca text-sobre-marca' : 'bg-fondo'}`}>
                {i < paso ? <Icono nombre="check" className="text-sm" /> : i + 1}
              </span>
              <span className={i === paso ? '' : 'sr-only sm:not-sr-only'}>{t}</span>
            </button>
          </li>
        ))}
      </ol>

      <div className="grid items-start gap-6 lg:grid-cols-[1fr_300px]">
        <Panel>
          {general && (
            <div className="mb-4">
              <Aviso>{general}</Aviso>
            </div>
          )}
          {paso === 0 && <PasoRecojo {...props} />}
          {paso === 1 && <PasoDestinatario {...props} />}
          {paso === 2 && <PasoPiezas {...props} />}
          {paso === 3 && <PasoPago {...props} tarifa={tarifa.data ?? null} />}

          <div className="mt-6 flex justify-between gap-2 border-t border-borde pt-4">
            {paso > 0 ? (
              <Boton variante="secundario" icono="arrow_back" onClick={() => setPaso(paso - 1)}>
                Volver
              </Boton>
            ) : (
              <span />
            )}
            {paso < 3 ? (
              <Boton cargando={avanzando} onClick={siguiente}>
                Siguiente
              </Boton>
            ) : (
              <Boton icono="check" cargando={avanzando} disabled={tarifa.isError} onClick={confirmar}>
                Confirmar envío
              </Boton>
            )}
          </div>
        </Panel>
        {paso === 3 && <TuTarifa tarifa={tarifa.data ?? null} calculando={tarifa.isFetching} />}
      </div>
    </div>
  );
}
