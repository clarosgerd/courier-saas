import { useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router';
import { api, datos } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import { useSesion } from '@/auth/sesion';
import { existe } from '@/rutas';
import { EditorPiezas, PIEZA_VACIA, piezasCotizar, type Pieza } from '@/ui/Piezas';
import { Encabezado } from '@/ui/Shell';
import { TarjetaServicio, type Cotizacion } from '@/ui/Tarifa';
import { Aviso, Boton, Campo, Panel } from '@comun/ui/basicos';
import { Interruptor, Selector } from '@comun/ui/campos';
import { useAviso } from '@comun/ui/aviso';
import { ErrorApi } from '@comun/api/http';

/** Lo que el cotizador le pasa al asistente de envío ("Enviar con este servicio"). */
export type DesdeCotizador = { origen_ciudad_id: string; destino_ciudad_id: string; piezas: Pieza[]; servicio_id: string; seguro: { categoria: string; valor_asegurado: string } | null };

const SEGUROS = [
  { valor: 'GENERAL', texto: 'General' },
  { valor: 'ELECTRONICO', texto: 'Electrónico' },
  { valor: 'FRAGIL', texto: 'Frágil' },
];

/** CLI-04 · Cotizador: origen, destino y piezas → una tarjeta por servicio con su precio y la fecha estimada. */
export function Cotizar() {
  const navigate = useNavigate();
  const { activa } = useSesion();
  const avisar = useAviso();
  const catalogos = useCatalogos();
  const [origen, setOrigen] = useState('');
  const [destino, setDestino] = useState('');
  const [piezas, setPiezas] = useState<Pieza[]>([{ ...PIEZA_VACIA }]);
  const [conSeguro, setConSeguro] = useState(false);
  const [seguro, setSeguro] = useState({ categoria: 'GENERAL', valor_asegurado: '' });
  const [resultado, setResultado] = useState<Cotizacion | null>(null);
  const [errores, setErrores] = useState<Record<string, string>>({});
  const [cotizando, setCotizando] = useState(false);

  const ciudades = (catalogos.data?.ciudades ?? []).map((c) => ({ valor: c.id, texto: c.nombre }));

  const cotizar = async (e: FormEvent) => {
    e.preventDefault();
    setErrores({});
    setCotizando(true);
    try {
      const cuerpo = {
        origen: { ciudad_id: Number(origen) || null },
        destino: { ciudad_id: Number(destino) || null },
        piezas: piezasCotizar(piezas),
        seguro: conSeguro ? { categoria: seguro.categoria, valor_asegurado: Number(seguro.valor_asegurado.replace(',', '.')) } : null,
      };
      setResultado((await datos(api.POST('/cli/cotizar', { body: cuerpo as never }))).data);
    } catch (err) {
      setResultado(null);
      if (err instanceof ErrorApi && Object.keys(err.campos).length) setErrores(Object.fromEntries(Object.entries(err.campos).map(([k, v]) => [k, v[0]])));
      else avisar((err as Error).message, 'peligro');
    } finally {
      setCotizando(false);
    }
  };

  const enviar = (servicio_id: string) => {
    const estado: DesdeCotizador = { origen_ciudad_id: origen, destino_ciudad_id: destino, piezas, servicio_id, seguro: conSeguro ? seguro : null };
    navigate('/enviar', { state: { desdeCotizador: estado } });
  };
  const puedeEnviar = activa && existe('/enviar');

  return (
    <div className="space-y-6">
      <Encabezado titulo="Cotizador" subtitulo="Cuánto cuesta y cuándo llega tu envío" />
      <div className="grid gap-6 lg:grid-cols-[minmax(0,420px)_1fr]">
        <Panel>
          <form onSubmit={cotizar} className="space-y-4">
            <Selector etiqueta="Desde" name="origen" value={origen} onChange={(e) => setOrigen(e.target.value)} error={errores['origen.ciudad_id']} vacio="Ciudad de origen" opciones={ciudades} />
            <Selector etiqueta="Hasta" name="destino" value={destino} onChange={(e) => setDestino(e.target.value)} error={errores['destino.ciudad_id']} vacio="Ciudad de destino" opciones={ciudades} />
            <EditorPiezas piezas={piezas} onChange={setPiezas} errores={errores} />
            <Interruptor etiqueta="Asegurar el envío" ayuda="Cubre el valor declarado si se pierde o daña" checked={conSeguro} onChange={setConSeguro} />
            {conSeguro && (
              <div className="grid gap-3 sm:grid-cols-2">
                <Selector etiqueta="Tipo de seguro" name="seguro" value={seguro.categoria} onChange={(e) => setSeguro({ ...seguro, categoria: e.target.value })} opciones={SEGUROS} />
                <Campo
                  etiqueta="Valor declarado (Bs)"
                  name="valor_asegurado"
                  inputMode="decimal"
                  value={seguro.valor_asegurado}
                  onChange={(e) => setSeguro({ ...seguro, valor_asegurado: e.target.value })}
                  error={errores['seguro.valor_asegurado']}
                />
              </div>
            )}
            <Boton type="submit" icono="calculate" cargando={cotizando} className="w-full">
              Cotizar
            </Boton>
          </form>
        </Panel>

        <div className="space-y-4">
          {!resultado && <Aviso tono="info">Completa el origen, el destino y las piezas para ver los precios de cada servicio.</Aviso>}
          {resultado && (
            <>
              <p className="text-sm text-tenue">
                {resultado.origen.ciudad?.nombre} → {resultado.destino.ciudad?.nombre}
              </p>
              {resultado.servicios.length === 0 && <Aviso>No hay servicios para esa ruta.</Aviso>}
              <div className="grid gap-4 xl:grid-cols-2">
                {resultado.servicios.map((s) => (
                  <TarjetaServicio
                    key={s.servicio.id}
                    opcion={s}
                    accion={
                      puedeEnviar &&
                      s.disponible && (
                        <Boton icono="arrow_forward" onClick={() => enviar(s.servicio.id)}>
                          Enviar con este servicio
                        </Boton>
                      )
                    }
                  />
                ))}
              </div>
              <p className="text-xs text-tenue">{resultado.nota}</p>
            </>
          )}
        </div>
      </div>
    </div>
  );
}
