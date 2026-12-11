import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';
import { abrirEtiqueta, cambioDe, hayBalanza, leerBalanza, MEDIOS, type CatalogoMostrador, type ClienteMostrador } from './comun';

type Destinatario = { id: number; nombre: string; celular: string | null; documento: string | null; direcciones: { id: number; texto: string; ciudad_id: number | null; ciudad: string | null }[] };
type Pieza = { peso_kg: string; largo_cm: string; ancho_cm: string; alto_cm: string; tipo_embalaje: string; descripcion: string };
type Cotizacion = {
  tiene_tarifa: boolean;
  flete: number;
  recargos: { concepto: string; importe: number }[];
  seguro: number;
  total: number;
  cantidad_piezas: number;
  peso_real_kg: number;
  peso_volumetrico_kg: number;
  peso_tarifable_kg: number;
  excede_peso: string | null;
};
type Admitido = {
  guia: { id: string; numero: number; modalidad_pago: string; total_piezas: number; piezas: string[]; importe_total: number; monto_cod: number; cargos: { concepto: string; importe: number }[] };
  cobro: { medio: string; importe: number; cambio: number | null } | null;
  cupon: { importe: number } | null;
  saldo_favor: { importe: number; queda: number } | null;
  factura: { estado: string; numero: string | null; nit_ci: string; razon_social: string } | null;
};

const MODALIDADES = [
  { valor: 'PREPAGO', texto: 'Paga ahora' },
  { valor: 'COLLECT', texto: 'Por cobrar al destinatario' },
  { valor: 'COD', texto: 'Contra entrega (cobra un monto al destinatario)' },
  { valor: 'CREDITO', texto: 'A cuenta corriente' },
];
const CATEGORIAS_SEGURO = [
  { valor: 'GENERAL', texto: 'General' },
  { valor: 'FRAGIL', texto: 'Frágil' },
  { valor: 'ELECTRONICO', texto: 'Electrónico' },
];
const piezaVacia = (): Pieza => ({ peso_kg: '', largo_cm: '', ancho_cm: '', alto_cm: '', tipo_embalaje: '', descripcion: '' });
const num = (s: string) => (s === '' ? null : Number(s));

/** ADM-20 Admisión rápida: remitente, destinatario, piezas, precio, cobro e impresión. */
export function Admision({ sucursal, catalogo }: { sucursal: number; catalogo: CatalogoMostrador }) {
  const avisar = useAviso();
  const [cliente, setCliente] = useState<ClienteMostrador | null>(null);
  const [reinicio, setReinicio] = useState(0);
  const [admitido, setAdmitido] = useState<Admitido | null>(null);

  // Destinatario
  const [contacto, setContacto] = useState<number | null>(null);
  const [direccionId, setDireccionId] = useState<number | null>(null);
  const [dest, setDest] = useState({ nombre: '', celular: '', documento: '', direccion: '' });
  const [retira, setRetira] = useState(false);
  const [sucursalRetiro, setSucursalRetiro] = useState('');
  const [ciudad, setCiudad] = useState('');
  // Envío
  const [piezas, setPiezas] = useState<Pieza[]>([piezaVacia()]);
  const [servicio, setServicio] = useState(String(catalogo.servicios[0]?.id ?? ''));
  const [modalidad, setModalidad] = useState('PREPAGO');
  const [montoCod, setMontoCod] = useState('');
  const [asegurar, setAsegurar] = useState(false);
  const [seguro, setSeguro] = useState({ categoria: 'GENERAL', valor_asegurado: '', contenido: '' });
  const [items, setItems] = useState([{ articulo: '', marca: '', modelo: '', serie_imei: '', estado: 'NUEVO', valor_unitario: '' }]);
  // Cobro
  const [medio, setMedio] = useState('EFECTIVO');
  const [recibido, setRecibido] = useState('');
  const [referencia, setReferencia] = useState('');
  const [cupon, setCupon] = useState('');
  const [usarSaldo, setUsarSaldo] = useState(false);
  const [nit, setNit] = useState('');
  const [razon, setRazon] = useState('');
  const [precio, setPrecio] = useState<{ firma: string; c: Cotizacion } | null>(null);

  const elegirCliente = (c: ClienteMostrador | null) => {
    setCliente(c);
    setContacto(null);
    setDireccionId(null);
    setModalidad(c?.modalidad_pago === 'CREDITO' ? 'CREDITO' : 'PREPAGO');
    setUsarSaldo(false);
    setNit(c?.documento ?? '');
    setRazon(c ? (c.razon_social ?? c.nombre) : '');
  };

  const destinatarios = useQuery({
    queryKey: ['mostrador', 'destinatarios', cliente?.id],
    enabled: !!cliente,
    queryFn: async () =>
      (await datos(api.GET('/mostrador/clientes/{cliente}/destinatarios', { params: { path: { cliente: cliente!.id } as never } }))).data as unknown as Destinatario[],
  });

  const cuerpo = () => ({
    sucursal_id: sucursal,
    cliente_id: cliente?.id,
    servicio_id: Number(servicio) || null,
    destinatario: {
      nombre: dest.nombre,
      celular: dest.celular,
      documento: dest.documento || null,
      direccion: retira ? null : dest.direccion,
      contacto_id: contacto,
      direccion_id: retira ? null : direccionId,
    },
    retira_en_sucursal_id: retira ? Number(sucursalRetiro) || null : null,
    ciudad_destino_id: retira ? null : Number(ciudad) || null,
    piezas: piezas.map((p) => ({
      peso_kg: Number(p.peso_kg || 0),
      largo_cm: num(p.largo_cm),
      ancho_cm: num(p.ancho_cm),
      alto_cm: num(p.alto_cm),
      tipo_embalaje: p.tipo_embalaje || null,
      descripcion: p.descripcion || null,
    })),
    modalidad_pago: modalidad,
    monto_cod: modalidad === 'COD' ? Number(montoCod || 0) : null,
    seguro: asegurar
      ? {
          categoria: seguro.categoria,
          valor_asegurado: Number(seguro.valor_asegurado || 0),
          contenido: seguro.contenido,
          ...(seguro.categoria === 'ELECTRONICO' ? { items: items.map((i) => ({ ...i, marca: i.marca || null, cantidad: 1, valor_unitario: Number(i.valor_unitario || 0) })) } : {}),
        }
      : null,
  });

  // Cualquier cambio del envío invalida el precio calculado.
  const firma = JSON.stringify(cuerpo());
  const cotizacion = precio?.firma === firma ? precio.c : null;
  const cobraAhora = modalidad === 'PREPAGO' || modalidad === 'COD';
  const total = cotizacion?.total ?? 0;
  const cambio = cobraAhora && medio === 'EFECTIVO' && !cupon && !usarSaldo ? cambioDe(recibido, total) : null;

  const cotizar = useGuardar(
    async () => ({ firma, c: (await datos(api.POST('/mostrador/cotizar', { body: JSON.parse(firma) as never }))).data as unknown as Cotizacion }),
    { alTerminar: setPrecio },
  );

  const admitir = useGuardar(
    async () => {
      const b = {
        ...cuerpo(),
        cobro: cobraAhora
          ? {
              medio,
              recibido: medio === 'EFECTIVO' ? Number(recibido || 0) : null,
              referencia: medio === 'QR' ? referencia : null,
              cupon: cupon.trim() ? cupon.trim().toUpperCase() : null,
              saldo_favor: usarSaldo,
            }
          : null,
        factura: nit || razon ? { nit_ci: nit || null, razon_social: razon || null } : null,
      };
      return (await datos(api.POST('/mostrador/admisiones', { body: b as never }))).data as unknown as Admitido;
    },
    { invalidar: [['mostrador', 'caja']], exito: (r) => `Guía ${r.guia.numero} creada.`, alTerminar: setAdmitido },
  );
  const e = { ...cotizar.errores, ...admitir.errores };

  const nuevaAtencion = () => {
    setAdmitido(null);
    elegirCliente(null);
    setDest({ nombre: '', celular: '', documento: '', direccion: '' });
    setRetira(false);
    setCiudad('');
    setPiezas([piezaVacia()]);
    setMontoCod('');
    setAsegurar(false);
    setRecibido('');
    setReferencia('');
    setCupon('');
    setReinicio((n) => n + 1);
  };

  const usarDestinatario = (id: string) => {
    const d = destinatarios.data?.find((x) => x.id === Number(id));
    setContacto(d?.id ?? null);
    if (!d) return;
    const dir = d.direcciones[0];
    setDest({ nombre: d.nombre, celular: d.celular ?? '', documento: d.documento ?? '', direccion: dir?.texto ?? '' });
    setDireccionId(dir?.id ?? null);
    if (dir?.ciudad_id) setCiudad(String(dir.ciudad_id));
  };

  const pesar = async (i: number) => {
    try {
      const kg = await leerBalanza();
      if (kg == null) avisar('La balanza no mandó un peso.', 'peligro');
      else setPiezas((ps) => ps.map((p, j) => (j === i ? { ...p, peso_kg: String(kg) } : p)));
    } catch {
      avisar('No se pudo leer la balanza.', 'peligro');
    }
  };

  return (
    <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_340px]">
      <div className="min-w-0 space-y-4">
        <Remitente key={reinicio} sucursal={sucursal} cliente={cliente} onElegir={elegirCliente} />

        <Panel titulo="2. Destinatario">
          <div className="space-y-4">
            {!!destinatarios.data?.length && (
              <Selector
                etiqueta="Destinatario frecuente"
                vacio="Nuevo destinatario"
                opciones={destinatarios.data.map((d) => ({ valor: d.id, texto: `${d.nombre}${d.direcciones[0]?.ciudad ? ` · ${d.direcciones[0].ciudad}` : ''}` }))}
                value={contacto ?? ''}
                onChange={(ev) => usarDestinatario(ev.target.value)}
              />
            )}
            <Grilla columnas={3}>
              <Campo etiqueta="Nombre *" value={dest.nombre} onChange={(ev) => setDest({ ...dest, nombre: ev.target.value })} error={e['destinatario.nombre']} />
              <Campo etiqueta="Celular *" value={dest.celular} onChange={(ev) => setDest({ ...dest, celular: ev.target.value })} error={e['destinatario.celular']} />
              <Campo etiqueta="CI" value={dest.documento} onChange={(ev) => setDest({ ...dest, documento: ev.target.value })} ayuda="Para entregar envíos asegurados." />
            </Grilla>
            <Interruptor etiqueta="Retira en una sucursal" checked={retira} onChange={setRetira} />
            {retira ? (
              <Selector
                etiqueta="Sucursal de retiro *"
                vacio="Elegí la sucursal"
                opciones={catalogo.sucursales_retiro.map((s) => ({ valor: s.id, texto: `${s.nombre}${s.ciudad ? ` (${s.ciudad})` : ''}` }))}
                value={sucursalRetiro}
                onChange={(ev) => setSucursalRetiro(ev.target.value)}
                error={e.retira_en_sucursal_id}
              />
            ) : (
              <Grilla>
                <Selector
                  etiqueta="Ciudad destino *"
                  vacio="Elegí la ciudad"
                  opciones={catalogo.ciudades.map((c) => ({ valor: c.id, texto: c.nombre }))}
                  value={ciudad}
                  onChange={(ev) => setCiudad(ev.target.value)}
                  error={e.ciudad_destino_id}
                />
                <Campo
                  etiqueta="Dirección *"
                  value={dest.direccion}
                  onChange={(ev) => {
                    setDest({ ...dest, direccion: ev.target.value });
                    setDireccionId(null);
                  }}
                  error={e['destinatario.direccion']}
                />
              </Grilla>
            )}
          </div>
        </Panel>

        <Panel
          titulo="3. Piezas y servicio"
          accion={
            <Boton type="button" variante="secundario" icono="add" onClick={() => setPiezas([...piezas, piezaVacia()])} disabled={piezas.length >= 99}>
              Agregar pieza
            </Boton>
          }
        >
          <div className="space-y-4">
            {e.piezas && <Aviso>{e.piezas}</Aviso>}
            {piezas.map((p, i) => {
              const cambiar = (campo: keyof Pieza, v: string) => setPiezas(piezas.map((x, j) => (j === i ? { ...x, [campo]: v } : x)));
              return (
                <div key={i} className="space-y-2 rounded-marca border border-borde p-3">
                  <div className="flex items-center justify-between">
                    <b className="text-sm">Pieza {i + 1}</b>
                    <div className="flex gap-1">
                      {hayBalanza() && (
                        <Boton type="button" variante="fantasma" icono="scale" onClick={() => pesar(i)}>
                          Leer balanza
                        </Boton>
                      )}
                      {piezas.length > 1 && (
                        <Boton type="button" variante="fantasma" icono="delete" aria-label={`Quitar pieza ${i + 1}`} onClick={() => setPiezas(piezas.filter((_, j) => j !== i))} />
                      )}
                    </div>
                  </div>
                  <div className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                    <Campo etiqueta="Peso (kg) *" type="number" min={0} step="0.01" value={p.peso_kg} onChange={(ev) => cambiar('peso_kg', ev.target.value)} error={e[`piezas.${i}.peso_kg`]} />
                    <Campo etiqueta="Largo (cm)" type="number" min={0} value={p.largo_cm} onChange={(ev) => cambiar('largo_cm', ev.target.value)} error={e[`piezas.${i}.largo_cm`]} />
                    <Campo etiqueta="Ancho (cm)" type="number" min={0} value={p.ancho_cm} onChange={(ev) => cambiar('ancho_cm', ev.target.value)} />
                    <Campo etiqueta="Alto (cm)" type="number" min={0} value={p.alto_cm} onChange={(ev) => cambiar('alto_cm', ev.target.value)} />
                    <Selector
                      etiqueta="Embalaje"
                      vacio="—"
                      opciones={catalogo.tipos_embalaje.map((t) => ({ valor: t.codigo, texto: t.descripcion }))}
                      value={p.tipo_embalaje}
                      onChange={(ev) => cambiar('tipo_embalaje', ev.target.value)}
                    />
                  </div>
                  <Campo etiqueta="Contenido" value={p.descripcion} onChange={(ev) => cambiar('descripcion', ev.target.value)} placeholder="Documentos, ropa…" />
                </div>
              );
            })}
            <Grilla>
              <Selector
                etiqueta="Servicio *"
                opciones={catalogo.servicios.map((s) => ({ valor: s.id, texto: s.nombre }))}
                value={servicio}
                onChange={(ev) => setServicio(ev.target.value)}
                error={e.servicio_id}
              />
              <Selector etiqueta="Pago" opciones={MODALIDADES} value={modalidad} onChange={(ev) => setModalidad(ev.target.value)} error={e.modalidad_pago} />
            </Grilla>
            {modalidad === 'COD' && (
              <Campo etiqueta="Monto a cobrar al destinatario (Bs) *" type="number" min={0} step="0.01" value={montoCod} onChange={(ev) => setMontoCod(ev.target.value)} error={e.monto_cod} />
            )}
            {catalogo.servicios.find((s) => s.id === Number(servicio))?.admite_seguro && (
              <Interruptor etiqueta="Asegurar el envío" ayuda="Se cobra una prima según el valor declarado." checked={asegurar} onChange={setAsegurar} />
            )}
            {asegurar && (
              <div className="space-y-3 rounded-marca bg-fondo p-3">
                <Grilla columnas={3}>
                  <Selector etiqueta="Categoría" opciones={CATEGORIAS_SEGURO} value={seguro.categoria} onChange={(ev) => setSeguro({ ...seguro, categoria: ev.target.value })} />
                  <Campo
                    etiqueta="Valor asegurado (Bs) *"
                    type="number"
                    min={0}
                    step="0.01"
                    value={seguro.valor_asegurado}
                    onChange={(ev) => setSeguro({ ...seguro, valor_asegurado: ev.target.value })}
                    error={e['seguro.valor_asegurado']}
                  />
                  <Campo etiqueta="Contenido declarado *" value={seguro.contenido} onChange={(ev) => setSeguro({ ...seguro, contenido: ev.target.value })} error={e['seguro.contenido']} />
                </Grilla>
                {seguro.categoria === 'ELECTRONICO' && (
                  <div className="space-y-2">
                    {e['seguro.items'] && <Aviso>{e['seguro.items']}</Aviso>}
                    {items.map((it, i) => {
                      const cambiar = (campo: keyof typeof it, v: string) => setItems(items.map((x, j) => (j === i ? { ...x, [campo]: v } : x)));
                      return (
                        <div key={i} className="grid grid-cols-2 gap-2 sm:grid-cols-5">
                          <Campo etiqueta="Artículo *" value={it.articulo} onChange={(ev) => cambiar('articulo', ev.target.value)} error={e[`seguro.items.${i}.articulo`]} />
                          <Campo etiqueta="Marca" value={it.marca} onChange={(ev) => cambiar('marca', ev.target.value)} />
                          <Campo etiqueta="Modelo *" value={it.modelo} onChange={(ev) => cambiar('modelo', ev.target.value)} error={e[`seguro.items.${i}.modelo`]} />
                          <Campo etiqueta="Serie / IMEI *" value={it.serie_imei} onChange={(ev) => cambiar('serie_imei', ev.target.value)} error={e[`seguro.items.${i}.serie_imei`]} />
                          <Campo
                            etiqueta="Valor (Bs) *"
                            type="number"
                            min={0}
                            value={it.valor_unitario}
                            onChange={(ev) => cambiar('valor_unitario', ev.target.value)}
                            error={e[`seguro.items.${i}.valor_unitario`]}
                          />
                        </div>
                      );
                    })}
                    <Boton type="button" variante="fantasma" icono="add" onClick={() => setItems([...items, { articulo: '', marca: '', modelo: '', serie_imei: '', estado: 'NUEVO', valor_unitario: '' }])}>
                      Otro artículo
                    </Boton>
                  </div>
                )}
              </div>
            )}
          </div>
        </Panel>
      </div>

      <aside className="space-y-4 lg:sticky lg:top-4 lg:self-start">
        <Panel titulo="4. Precio y cobro">
          <div className="space-y-4">
            {e.sucursal_id && <Aviso>{e.sucursal_id}</Aviso>}
            {e.cliente_id && <Aviso>Elegí o da de alta al remitente.</Aviso>}
            {!cotizacion ? (
              <Boton className="w-full" variante="secundario" icono="calculate" cargando={cotizar.isPending} disabled={!cliente} onClick={() => cotizar.mutate(undefined)}>
                Calcular precio
              </Boton>
            ) : (
              <Precio c={cotizacion} />
            )}
            {cotizacion && cobraAhora && (
              <>
                <Selector etiqueta="Medio de pago" opciones={MEDIOS} value={medio} onChange={(ev) => setMedio(ev.target.value)} error={e['cobro.medio']} />
                {medio === 'EFECTIVO' ? (
                  <Campo etiqueta="Recibido (Bs)" type="number" min={0} step="0.01" value={recibido} onChange={(ev) => setRecibido(ev.target.value)} error={e['cobro.recibido']} />
                ) : (
                  <Campo etiqueta="Referencia del QR" value={referencia} onChange={(ev) => setReferencia(ev.target.value)} error={e['cobro.referencia']} ayuda="El número de la transferencia que muestra el cliente." />
                )}
                {cambio != null && cambio >= 0 && (
                  <p className="text-lg">
                    Cambio: <b>{bs(cambio)}</b>
                  </p>
                )}
                <Campo etiqueta="Cupón" value={cupon} onChange={(ev) => setCupon(ev.target.value)} error={e['cobro.cupon']} placeholder="Opcional" />
                {!!cliente?.saldo_a_favor && (
                  <Interruptor etiqueta={`Usar saldo a favor (${bs(cliente.saldo_a_favor)})`} checked={usarSaldo} onChange={setUsarSaldo} />
                )}
                {e['cobro.saldo_favor'] && <Aviso>{e['cobro.saldo_favor']}</Aviso>}
              </>
            )}
            {cotizacion && modalidad !== 'CREDITO' && modalidad !== 'COLLECT' && (
              <Grilla>
                <Campo etiqueta="NIT / CI factura" value={nit} onChange={(ev) => setNit(ev.target.value)} />
                <Campo etiqueta="Razón social" value={razon} onChange={(ev) => setRazon(ev.target.value)} />
              </Grilla>
            )}
            {cotizacion && (
              <Boton
                className="w-full py-3 text-base"
                icono="print"
                cargando={admitir.isPending}
                disabled={!cotizacion.tiene_tarifa || !!cotizacion.excede_peso}
                onClick={() => admitir.mutate(undefined)}
              >
                {cobraAhora ? 'Cobrar e imprimir' : 'Crear guía e imprimir'}
              </Boton>
            )}
          </div>
        </Panel>
      </aside>

      {admitido && <Resultado r={admitido} onNueva={nuevaAtencion} />}
    </div>
  );
}

function Precio({ c }: { c: Cotizacion }) {
  return (
    <div className="space-y-2 text-sm">
      {!c.tiene_tarifa && <Aviso>No hay tarifa vigente para esa ruta y servicio.</Aviso>}
      {c.excede_peso && <Aviso tono="alerta">{c.excede_peso}</Aviso>}
      <div className="flex justify-between">
        <span>Flete</span>
        <span>{bs(c.flete)}</span>
      </div>
      {c.recargos.map((r) => (
        <div key={r.concepto} className="flex justify-between text-tenue">
          <span>{r.concepto}</span>
          <span>{bs(r.importe)}</span>
        </div>
      ))}
      {c.seguro > 0 && (
        <div className="flex justify-between">
          <span>Seguro</span>
          <span>{bs(c.seguro)}</span>
        </div>
      )}
      <div className="flex items-end justify-between border-t border-borde pt-2">
        <span className="text-tenue">
          {c.cantidad_piezas} pieza(s) · {c.peso_tarifable_kg} kg tarifables
        </span>
        <b className="text-2xl" aria-label="Total">
          {bs(c.total)}
        </b>
      </div>
    </div>
  );
}

function Remitente({ sucursal, cliente, onElegir }: { sucursal: number; cliente: ClienteMostrador | null; onElegir: (c: ClienteMostrador | null) => void }) {
  const [por, setPor] = useState<'documento' | 'celular'>('documento');
  const [texto, setTexto] = useState('');
  const [resultados, setResultados] = useState<ClienteMostrador[] | null>(null);
  const [alta, setAlta] = useState(false);
  const [devolver, setDevolver] = useState(false);
  const buscar = useGuardar(
    async () => (await datos(api.GET('/mostrador/clientes', { params: { query: { [por]: texto.trim() } as never } }))).data as unknown as ClienteMostrador[],
    {
      alTerminar: (l) => {
        setResultados(l);
        if (l.length === 1) onElegir(l[0]);
      },
    },
  );

  return (
    <Panel titulo="1. Remitente" subtitulo="Buscalo por CI/NIT o celular; si no existe, dalo de alta.">
      {cliente ? (
        <div className="flex flex-wrap items-center gap-3 rounded-marca bg-fondo p-3">
          <span className="flex size-10 items-center justify-center rounded-full bg-marca/10 font-semibold text-marca">{cliente.nombre.slice(0, 2).toUpperCase()}</span>
          <div className="min-w-0 flex-1">
            <b>{cliente.razon_social ?? cliente.nombre}</b>
            <p className="text-xs text-tenue">
              {[cliente.codigo, cliente.documento && `${cliente.tipo_persona === 'CORPORATIVO' ? 'NIT' : 'CI'} ${cliente.documento}`, cliente.celular, cliente.modalidad_pago].filter(Boolean).join(' · ')}
            </p>
            {cliente.saldo_a_favor > 0 && <p className="text-xs text-exito">Saldo a favor: {bs(cliente.saldo_a_favor)}</p>}
          </div>
          {cliente.puede_enviar ? <Insignia tono="verde">Puede enviar</Insignia> : <Insignia tono="rojo">{cliente.estado}</Insignia>}
          {cliente.saldo_a_favor > 0 && (
            <Boton variante="fantasma" icono="currency_exchange" onClick={() => setDevolver(true)}>
              Devolver saldo
            </Boton>
          )}
          <Boton variante="fantasma" icono="swap_horiz" onClick={() => onElegir(null)}>
            Cambiar
          </Boton>
        </div>
      ) : (
        <div className="space-y-3">
          <form
            className="flex flex-wrap items-end gap-2"
            onSubmit={(ev) => {
              ev.preventDefault();
              if (texto.trim()) buscar.mutate(undefined);
            }}
          >
            <div className="w-40">
              <Selector
                etiqueta="Buscar por"
                opciones={[
                  { valor: 'documento', texto: 'CI / NIT' },
                  { valor: 'celular', texto: 'Celular' },
                ]}
                value={por}
                onChange={(ev) => setPor(ev.target.value as 'documento' | 'celular')}
              />
            </div>
            <div className="min-w-40 flex-1">
              <Campo etiqueta={por === 'documento' ? 'CI o NIT' : 'Celular'} value={texto} onChange={(ev) => setTexto(ev.target.value)} error={buscar.errores[por]} />
            </div>
            <Boton type="submit" icono="search" cargando={buscar.isPending}>
              Buscar
            </Boton>
            <Boton type="button" variante="secundario" icono="person_add" onClick={() => setAlta(true)}>
              Nuevo cliente
            </Boton>
          </form>
          {resultados && resultados.length === 0 && <Aviso tono="info">No hay clientes con ese dato. Dalo de alta con «Nuevo cliente».</Aviso>}
          {resultados && resultados.length > 1 && (
            <ul className="divide-y divide-borde rounded-marca border border-borde">
              {resultados.map((c) => (
                <li key={c.id}>
                  <button type="button" className="flex w-full items-center justify-between px-3 py-2 text-left hover:bg-fondo" onClick={() => onElegir(c)}>
                    <span>
                      <b>{c.razon_social ?? c.nombre}</b> <span className="text-xs text-tenue">{c.documento}</span>
                    </span>
                    <Icono nombre="chevron_right" />
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
      {alta && (
        <AltaCliente
          sucursal={sucursal}
          documento={por === 'documento' ? texto : ''}
          celular={por === 'celular' ? texto : ''}
          onCerrar={() => setAlta(false)}
          onListo={(c) => {
            setAlta(false);
            onElegir(c);
          }}
        />
      )}
      {devolver && cliente && <DevolverSaldo sucursal={sucursal} cliente={cliente} onCerrar={() => setDevolver(false)} onListo={(queda) => onElegir({ ...cliente, saldo_a_favor: queda })} />}
    </Panel>
  );
}

function AltaCliente({ sucursal, documento, celular, onCerrar, onListo }: { sucursal: number; documento: string; celular: string; onCerrar: () => void; onListo: (c: ClienteMostrador) => void }) {
  const [f, setF] = useState({ tipo_persona: 'NATURAL', nombre: '', celular, email: '', tipo_documento_codigo: 'CI', nro_documento: documento, nit: '', razon_social: '' });
  const corp = f.tipo_persona === 'CORPORATIVO';
  const g = useGuardar(
    async () =>
      (
        await datos(
          api.POST('/mostrador/clientes', {
            body: {
              sucursal_id: sucursal,
              tipo_persona: f.tipo_persona,
              nombre: f.nombre,
              celular: f.celular,
              email: f.email || null,
              ...(corp ? { nit: f.nit, razon_social: f.razon_social } : { tipo_documento_codigo: f.tipo_documento_codigo, nro_documento: f.nro_documento }),
            } as never,
          }),
        )
      ).data as unknown as ClienteMostrador,
    { exito: 'Cliente dado de alta.', alTerminar: onListo },
  );
  return (
    <Modal
      abierto
      titulo="Nuevo cliente"
      onCerrar={onCerrar}
      pie={
        <Boton icono="person_add" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          Dar de alta
        </Boton>
      }
    >
      <div className="space-y-4">
        <Selector
          etiqueta="Tipo"
          opciones={[
            { valor: 'NATURAL', texto: 'Persona' },
            { valor: 'CORPORATIVO', texto: 'Empresa' },
          ]}
          value={f.tipo_persona}
          onChange={(ev) => setF({ ...f, tipo_persona: ev.target.value })}
        />
        <Campo etiqueta={corp ? 'Nombre de contacto *' : 'Nombre completo *'} value={f.nombre} onChange={(ev) => setF({ ...f, nombre: ev.target.value })} error={g.errores.nombre} />
        {corp ? (
          <Grilla>
            <Campo etiqueta="NIT *" value={f.nit} onChange={(ev) => setF({ ...f, nit: ev.target.value })} error={g.errores.nit} />
            <Campo etiqueta="Razón social *" value={f.razon_social} onChange={(ev) => setF({ ...f, razon_social: ev.target.value })} error={g.errores.razon_social} />
          </Grilla>
        ) : (
          <Grilla>
            <Selector
              etiqueta="Documento"
              opciones={[
                { valor: 'CI', texto: 'Carnet de identidad' },
                { valor: 'PAS', texto: 'Pasaporte' },
                { valor: 'CEX', texto: 'Carnet de extranjero' },
              ]}
              value={f.tipo_documento_codigo}
              onChange={(ev) => setF({ ...f, tipo_documento_codigo: ev.target.value })}
              error={g.errores.tipo_documento_codigo}
            />
            <Campo etiqueta="Número *" value={f.nro_documento} onChange={(ev) => setF({ ...f, nro_documento: ev.target.value })} error={g.errores.nro_documento} />
          </Grilla>
        )}
        <Grilla>
          <Campo etiqueta="Celular *" value={f.celular} onChange={(ev) => setF({ ...f, celular: ev.target.value })} error={g.errores.celular} />
          <Campo etiqueta="Correo" type="email" value={f.email} onChange={(ev) => setF({ ...f, email: ev.target.value })} error={g.errores.email} />
        </Grilla>
      </div>
    </Modal>
  );
}

function DevolverSaldo({ sucursal, cliente, onCerrar, onListo }: { sucursal: number; cliente: ClienteMostrador; onCerrar: () => void; onListo: (queda: number) => void }) {
  const [importe, setImporte] = useState(String(cliente.saldo_a_favor));
  const [motivo, setMotivo] = useState('');
  const g = useGuardar(
    async () =>
      (
        await datos(
          api.POST('/mostrador/clientes/{cliente}/saldo-a-favor/devolucion', {
            params: { path: { cliente: cliente.id } as never },
            body: { sucursal_id: sucursal, importe: Number(importe || 0), motivo } as never,
          }),
        )
      ).data as unknown as { devuelto: number; saldo_a_favor: number },
    {
      invalidar: [['mostrador', 'caja']],
      exito: (r) => `Devolviste ${bs(r.devuelto)} en efectivo.`,
      alTerminar: (r) => {
        onListo(r.saldo_a_favor);
        onCerrar();
      },
    },
  );
  return (
    <Modal
      abierto
      titulo="Devolver saldo a favor"
      onCerrar={onCerrar}
      pie={
        <Boton icono="currency_exchange" cargando={g.isPending} disabled={!motivo.trim()} onClick={() => g.mutate(undefined)}>
          Devolver en efectivo
        </Boton>
      }
    >
      <div className="space-y-4">
        <p className="text-sm">
          Disponible: <b>{bs(cliente.saldo_a_favor)}</b>. Sale del efectivo de tu caja.
        </p>
        <Campo etiqueta="Importe (Bs) *" type="number" min={0} step="0.01" value={importe} onChange={(ev) => setImporte(ev.target.value)} error={g.errores.importe} />
        <Campo etiqueta="Motivo *" value={motivo} onChange={(ev) => setMotivo(ev.target.value)} error={g.errores.motivo} />
      </div>
    </Modal>
  );
}

function Resultado({ r, onNueva }: { r: Admitido; onNueva: () => void }) {
  const avisar = useAviso();
  const [imprimiendo, setImprimiendo] = useState(false);
  const imprimir = async () => {
    setImprimiendo(true);
    try {
      await abrirEtiqueta(r.guia.id);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setImprimiendo(false);
    }
  };
  return (
    <Modal
      abierto
      titulo={`Guía ${r.guia.numero}`}
      onCerrar={onNueva}
      pie={
        <div className="flex gap-2">
          <Boton variante="secundario" icono="print" cargando={imprimiendo} onClick={imprimir}>
            Imprimir etiqueta
          </Boton>
          <Boton icono="add" onClick={onNueva}>
            Nueva atención
          </Boton>
        </div>
      }
    >
      <div className="space-y-3 text-sm">
        <div className="flex items-center gap-3 text-exito">
          <Icono nombre="check_circle" className="text-4xl" />
          <p className="text-base font-semibold">Guía creada en mostrador</p>
        </div>
        <p>
          {r.guia.total_piezas} pieza(s): <span className="font-mono text-xs">{r.guia.piezas.join(', ')}</span>
        </p>
        <div className="flex justify-between">
          <span>Total del envío</span>
          <b>{bs(r.guia.importe_total)}</b>
        </div>
        {r.cupon && (
          <div className="flex justify-between">
            <span>Pagó el cupón</span>
            <span>{bs(r.cupon.importe)}</span>
          </div>
        )}
        {r.saldo_favor && (
          <div className="flex justify-between">
            <span>Pagó el saldo a favor</span>
            <span>{bs(r.saldo_favor.importe)}</span>
          </div>
        )}
        {r.cobro && (
          <div className="flex justify-between">
            <span>Cobrado ({r.cobro.medio === 'QR' ? 'QR' : 'efectivo'})</span>
            <span>{bs(r.cobro.importe)}</span>
          </div>
        )}
        {r.cobro?.cambio != null && (
          <p className="text-2xl">
            Cambio: <b>{bs(r.cobro.cambio)}</b>
          </p>
        )}
        {r.guia.monto_cod > 0 && <p>Cobra al destinatario: {bs(r.guia.monto_cod)}</p>}
        {r.factura && (
          <p className="text-tenue">
            Factura {r.factura.numero ?? '(en cola)'} · {r.factura.nit_ci} · {r.factura.razon_social} · {r.factura.estado}
          </p>
        )}
      </div>
    </Modal>
  );
}
