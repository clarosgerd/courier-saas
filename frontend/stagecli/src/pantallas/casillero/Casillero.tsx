import { useState, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Route, Routes, useNavigate, useSearchParams } from 'react-router';
import { api, datos } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import { Encabezado } from '@/ui/Shell';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Insignia } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { DetallePaquete } from './DetallePaquete';
import { Prealertas } from './Prealertas';
import { ESTADO_PAQUETE, usd, type Casillero as TCasillero, type Paquete } from './tipos';

/** Mi casillero (StageBOX): compras en EE. UU. que la empresa trae a Bolivia. */
export function Casillero() {
  return (
    <Routes>
      <Route index element={<MiCasillero />} />
      <Route path="paquetes/:paquete" element={<DetallePaquete />} />
    </Routes>
  );
}

export const useCasillero = () => useQuery({ queryKey: ['casillero'], queryFn: async () => ((await datos(api.GET('/cli/casillero'))) as unknown as { data: TCasillero | null }).data });

type Pestana = 'PREALERTAS' | 'EN_MIAMI' | 'EN_CAMINO' | 'LISTO' | 'ENTREGADO';
const PESTANAS: { valor: Pestana; texto: string }[] = [
  { valor: 'PREALERTAS', texto: 'Prealertas' },
  { valor: 'EN_MIAMI', texto: 'En Miami' },
  { valor: 'EN_CAMINO', texto: 'En camino' },
  { valor: 'LISTO', texto: 'Listos para retirar' },
  { valor: 'ENTREGADO', texto: 'Entregados' },
];

function MiCasillero() {
  const q = useCasillero();
  const [params, setParams] = useSearchParams();
  const pestana = (PESTANAS.find((p) => p.valor === params.get('ver'))?.valor ?? 'PREALERTAS') as Pestana;

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  if (!q.data) return <AbrirCasillero />;
  const c = q.data;

  return (
    <div className="space-y-5">
      <Encabezado titulo="Mi casillero" subtitulo={`Tus compras en EE. UU. llegan a ${c.sucursal_destino.nombre ?? 'tu sucursal'}`} accion={<Insignia tono="marca">{c.codigo}</Insignia>} />
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
        <div className="min-w-0 space-y-5">
          <DireccionDeCompra c={c} />
          <Panel>
            <Pestanas<Pestana> pestanas={PESTANAS} actual={pestana} onCambiar={(v) => setParams(v === 'PREALERTAS' ? {} : { ver: v }, { replace: true })} />
            {pestana === 'PREALERTAS' ? <Prealertas /> : <ListaPaquetes estado={pestana} />}
          </Panel>
        </div>
        <aside className="min-w-0 space-y-5">
          <Panel titulo="Tu tarifa">
            {c.tarifa ? (
              <dl className="space-y-2 text-sm">
                <Dato titulo={c.tarifa.nombre} valor={`${usd(c.tarifa.usd_kg)}/kg`} />
                <Dato titulo="Mínimo" valor={`${c.tarifa.minimo_kg} kg`} />
                <Dato titulo="Se cobra" valor={c.tarifa.cobrable === 'MAYOR_REAL_VOL' ? 'El mayor entre peso real y volumétrico' : 'El peso real'} />
                <Dato titulo="Dólar hoy" valor={c.tipo_cambio ? `Bs ${c.tipo_cambio.toLocaleString('es-BO', { minimumFractionDigits: 2 })}` : 'Sin publicar'} />
              </dl>
            ) : (
              <p className="text-sm text-tenue">La empresa todavía no publicó la tarifa.</p>
            )}
          </Panel>
          <Calculadora />
        </aside>
      </div>
    </div>
  );
}

function Dato({ titulo, valor }: { titulo: string; valor: string }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="shrink-0 text-tenue">{titulo}</dt>
      <dd className="text-right font-medium">{valor}</dd>
    </div>
  );
}

/** La dirección que se pone en la tienda al comprar, con "Copiar". */
function DireccionDeCompra({ c }: { c: TCasillero }) {
  const avisar = useAviso();
  const d = c.direccion_de_compra;
  const texto = [d.nombre, d.direccion, d.telefono].filter(Boolean).join('\n');
  const copiar = () =>
    navigator.clipboard
      ?.writeText(texto)
      .then(() => avisar('Dirección copiada'))
      .catch(() => avisar('No se pudo copiar', 'peligro'));
  return (
    <section className="rounded-marca bg-marca p-5 text-sobre-marca shadow-tarjeta">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <small className="text-xs font-semibold tracking-wider opacity-80">TU DIRECCIÓN EN MIAMI</small>
          <p className="mt-1 text-lg font-bold">{d.nombre}</p>
          <p className="whitespace-pre-line">{d.direccion || 'La empresa todavía no cargó la dirección del warehouse.'}</p>
          {d.telefono && <p className="opacity-90">Tel. {d.telefono}</p>}
        </div>
        <Boton variante="secundario" icono="content_copy" onClick={copiar}>
          Copiar
        </Boton>
      </div>
      <p className="mt-3 flex items-center gap-2 text-sm opacity-90">
        <Icono nombre="info" className="text-base" /> {d.indicacion}
      </p>
      <div className="mt-4 grid grid-cols-2 gap-3 text-sm">
        <span className="rounded-marca bg-white/10 px-3 py-2">
          <b className="block text-lg">{c.paquetes_mes}</b> paquetes este mes
        </span>
        <span className="rounded-marca bg-white/10 px-3 py-2">
          <b className="block text-lg">{c.prealertas_pendientes}</b> prealertas esperando
        </span>
      </div>
    </section>
  );
}

function ListaPaquetes({ estado }: { estado: Exclude<Pestana, 'PREALERTAS'> }) {
  const navigate = useNavigate();
  const q = useQuery({
    queryKey: ['casillero', 'paquetes', estado],
    queryFn: async () => (await datos(api.GET('/cli/casillero/paquetes', { params: { query: { estado } } }))).data as unknown as Paquete[],
  });
  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  if (q.data.length === 0) return <Vacio icono="inventory_2" texto="No hay paquetes aquí." />;
  return (
    <ul className="divide-y divide-borde" aria-label="Paquetes">
      {q.data.map((p) => {
        const e = ESTADO_PAQUETE[p.estado];
        return (
          <li key={p.id}>
            <button type="button" onClick={() => navigate(`/casillero/paquetes/${p.id}`)} className="flex w-full items-center gap-3 py-3 text-left hover:bg-fondo">
              <span className="grid size-10 shrink-0 place-items-center rounded-marca bg-fondo text-tenue">
                <Icono nombre="package_2" />
              </span>
              <span className="min-w-0 flex-1">
                <b className="block truncate">
                  {p.tienda || 'Paquete'} · {p.contenido || p.codigo}
                </b>
                <small className="text-tenue">
                  {p.codigo} · {p.peso_cobrable_kg} kg · recibido el {diaCorto(p.recibido_en)}
                </small>
              </span>
              <span className="shrink-0 text-right text-sm">
                <b className="block">{usd(p.importe_usd)}</b>
                {p.pagado ? <Insignia tono="verde">Pagado</Insignia> : <small className="text-tenue">{bs(p.importe_bs_hoy)} hoy</small>}
              </span>
              <span className="hidden sm:block">
                <Insignia tono={e?.tono ?? 'gris'}>{e?.texto ?? p.estado_publico ?? p.estado}</Insignia>
              </span>
            </button>
          </li>
        );
      })}
    </ul>
  );
}

/** Calculadora: peso y medidas → lo que costaría traerlo con mi tarifa. */
function Calculadora() {
  const [f, setF] = useState({ peso_kg: '', largo_cm: '', ancho_cm: '', alto_cm: '' });
  const [r, setR] = useState<{ peso_cobrable_kg: number; peso_volumetrico_kg: number | null; importe_usd: number; importe_bs: number | null } | null>(null);
  const num = (v: string) => (v.trim() ? Number(v.replace(',', '.')) : null);
  const calcular = useGuardar(
    async () =>
      (await datos(api.POST('/cli/casillero/cotizar', { body: { peso_kg: num(f.peso_kg), largo_cm: num(f.largo_cm), ancho_cm: num(f.ancho_cm), alto_cm: num(f.alto_cm) } as never }))) as unknown as {
        data: NonNullable<typeof r>;
      },
    { alTerminar: (res) => setR(res.data) },
  );
  const poner = (k: keyof typeof f) => (e: { target: { value: string } }) => {
    setF({ ...f, [k]: e.target.value });
    setR(null);
  };
  const enviar = (e: FormEvent) => {
    e.preventDefault();
    calcular.mutate(undefined);
  };
  return (
    <Panel titulo="Calculadora" subtitulo="Cuánto cuesta traer una compra">
      <form onSubmit={enviar} className="space-y-3">
        <Campo etiqueta="Peso (kg)" name="calc_peso" inputMode="decimal" value={f.peso_kg} onChange={poner('peso_kg')} error={calcular.errores.peso_kg} />
        <div className="grid grid-cols-3 gap-2">
          <Campo etiqueta="Largo" name="calc_largo" inputMode="decimal" placeholder="cm" value={f.largo_cm} onChange={poner('largo_cm')} />
          <Campo etiqueta="Ancho" name="calc_ancho" inputMode="decimal" placeholder="cm" value={f.ancho_cm} onChange={poner('ancho_cm')} />
          <Campo etiqueta="Alto" name="calc_alto" inputMode="decimal" placeholder="cm" value={f.alto_cm} onChange={poner('alto_cm')} />
        </div>
        <Boton type="submit" variante="secundario" icono="calculate" cargando={calcular.isPending} disabled={!f.peso_kg.trim()} className="w-full">
          Calcular
        </Boton>
        {r && (
          <div className="rounded-marca bg-fondo p-3 text-sm" aria-live="polite">
            <b className="block text-lg">
              {usd(r.importe_usd)}
              {r.importe_bs != null && <span className="text-sm font-normal text-tenue"> · {bs(r.importe_bs)}</span>}
            </b>
            <span className="text-tenue">
              Se cobran {r.peso_cobrable_kg} kg{r.peso_volumetrico_kg ? ` (volumétrico ${r.peso_volumetrico_kg} kg)` : ''}.
            </span>
          </div>
        )}
      </form>
    </Panel>
  );
}

/** Todavía no tiene casillero: elige la sucursal donde retira y lo abre. */
function AbrirCasillero() {
  const qc = useQueryClient();
  const catalogos = useCatalogos();
  const [sucursal, setSucursal] = useState('');
  const abrir = useGuardar(async () => datos(api.POST('/cli/casillero', { body: { sucursal_destino_id: Number(sucursal) } as never })), {
    exito: 'Abrimos tu casillero',
    alTerminar: () => qc.invalidateQueries({ queryKey: ['casillero'] }),
  });
  const enviar = (e: FormEvent) => {
    e.preventDefault();
    abrir.mutate(undefined);
  };
  return (
    <div className="space-y-5">
      <Encabezado titulo="Mi casillero" subtitulo="Compra en tiendas de EE. UU. y te lo traemos a Bolivia" />
      <Panel>
        <div className="grid gap-6 md:grid-cols-2">
          <ol className="space-y-4 text-sm">
            {[
              ['inventory_2', 'Abre tu casillero', 'Te damos una dirección en Miami con tu código.'],
              ['shopping_cart', 'Compra en la tienda', 'Pon esa dirección al pagar y carga la prealerta con el tracking.'],
              ['flight', 'Lo traemos', 'Lo recibimos, lo pesamos y te avisamos por WhatsApp en cada paso.'],
              ['storefront', 'Retíralo', 'Pagas con QR en bolivianos y lo retiras en tu sucursal.'],
            ].map(([icono, titulo, texto]) => (
              <li key={titulo} className="flex gap-3">
                <span className="grid size-9 shrink-0 place-items-center rounded-full bg-marca/10 text-marca-texto">
                  <Icono nombre={icono} />
                </span>
                <span>
                  <b className="block">{titulo}</b>
                  <span className="text-tenue">{texto}</span>
                </span>
              </li>
            ))}
          </ol>
          <form onSubmit={enviar} className="space-y-4 self-center">
            <Selector
              etiqueta="¿Dónde retiras tus compras?"
              name="sucursal_destino_id"
              value={sucursal}
              onChange={(e) => setSucursal(e.target.value)}
              vacio="Elige la sucursal"
              opciones={(catalogos.data?.sucursales ?? []).map((s) => ({ valor: s.id, texto: s.nombre }))}
              error={abrir.errores.sucursal_destino_id}
            />
            {(abrir.errores.warehouse_id || abrir.errores.cliente_id) && <Aviso>{abrir.errores.warehouse_id ?? abrir.errores.cliente_id}</Aviso>}
            <Boton type="submit" icono="inventory_2" cargando={abrir.isPending} disabled={!sucursal} className="w-full">
              Abrir mi casillero
            </Boton>
          </form>
        </div>
      </Panel>
    </div>
  );
}
