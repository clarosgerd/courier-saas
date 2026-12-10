import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs, diaCorto, hoy, pct } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { UltimoCambio, type Cambio } from '@comun/ui/UltimoCambio';

type Condicion = { largo_cm_mayor?: number; peso_kg_mayor?: number; dia_semana?: number[]; solo_cod?: boolean; zona_extendida?: boolean; sobre?: 'flete' | 'monto_cod' } | null;
type Recargo = {
  id: number;
  codigo: string;
  nombre: string;
  tipo: 'PORCENTAJE' | 'MONTO';
  valor: number;
  valor_vigente: number;
  minimo: number;
  usa_vigencias: boolean;
  condicion: Condicion;
  condicion_texto: string;
  activo: boolean;
  vigencias?: { valor: number; vigente_desde: string; vigente_hasta: string | null }[];
  ultimo_cambio?: Cambio;
};

const DIAS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
export const valorRecargo = (tipo: Recargo['tipo'], v: number) => (tipo === 'PORCENTAJE' ? pct(v, v % 1 ? 1 : 0) : bs(v));

/** ADM-09 Recargos: combustible, zona extendida, sobredimensión… Los aplica el cotizador y la guía. */
export function Recargos() {
  const [filtro, setFiltro] = useState('1');
  const [abierto, setAbierto] = useState<number | 'nuevo' | null>(null);
  const q = useQuery({
    queryKey: ['recargos', filtro],
    queryFn: async () => (await datos(api.GET('/admin/recargos', { params: { query: (filtro ? { activo: filtro } : {}) as never } }))).data as unknown as Recargo[],
  });

  return (
    <>
      <Encabezado
        titulo="Recargos"
        subtitulo="Montos que se suman al flete según condiciones del envío. El valor puede cambiar por vigencias (ej. combustible)."
        accion={
          <Boton icono="add" onClick={() => setAbierto('nuevo')}>
            Nuevo recargo
          </Boton>
        }
      />
      <Panel>
        <div className="mb-4 max-w-48">
          <Selector
            etiqueta="Mostrar"
            value={filtro}
            vacio="Todos"
            onChange={(e) => setFiltro(e.target.value)}
            opciones={[
              { valor: '1', texto: 'Activos' },
              { valor: '0', texto: 'Inactivos' },
            ]}
          />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={q.data}
            clave={(r) => r.id}
            onFila={(r) => setAbierto(r.id)}
            vacio="No hay recargos."
            columnas={[
              {
                titulo: 'Recargo',
                celda: (r) => (
                  <div>
                    <b>{r.nombre}</b> <small className="text-tenue">{r.codigo}</small>
                  </div>
                ),
              },
              {
                titulo: 'Valor hoy',
                celda: (r) => (
                  <span>
                    {valorRecargo(r.tipo, r.valor_vigente)}
                    {r.minimo > 0 && <small className="block text-tenue">mínimo {bs(r.minimo)}</small>}
                  </span>
                ),
              },
              { titulo: 'Se aplica', celda: (r) => <span className="text-sm">{r.condicion_texto}</span> },
              {
                titulo: 'Estado',
                celda: (r) => (
                  <div className="flex flex-wrap gap-1">
                    <Insignia tono={r.activo ? 'verde' : 'gris'}>{r.activo ? 'Activo' : 'Inactivo'}</Insignia>
                    {r.usa_vigencias && <Insignia tono="azul">Con vigencias</Insignia>}
                  </div>
                ),
              },
            ]}
          />
        )}
      </Panel>
      {abierto && <FichaRecargo id={abierto === 'nuevo' ? null : abierto} onCerrar={() => setAbierto(null)} onCreado={setAbierto} />}
    </>
  );
}

function FichaRecargo({ id, onCerrar, onCreado }: { id: number | null; onCerrar: () => void; onCreado: (id: number) => void }) {
  const q = useQuery({
    queryKey: ['recargos', 'ficha', id],
    enabled: id != null,
    queryFn: async () => (await datos(api.GET('/admin/recargos/{recargo}', { params: { path: { recargo: id! } as never } }))).data as unknown as Recargo,
  });
  return (
    <Modal abierto lateral titulo={id == null ? 'Nuevo recargo' : (q.data?.nombre ?? 'Recargo')} onCerrar={onCerrar}>
      {id == null ? (
        <FormRecargo onGuardado={onCreado} />
      ) : q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : (
        <>
          <FormRecargo key={JSON.stringify(q.data)} r={q.data} />
          <Vigencias r={q.data} />
          <UltimoCambio cambio={q.data.ultimo_cambio ?? null} />
        </>
      )}
    </Modal>
  );
}

const txt = (n: number | null | undefined) => (n == null ? '' : String(n));
const num = (s: string) => (s.trim() === '' ? null : Number(s.replace(',', '.')));

function FormRecargo({ r, onGuardado }: { r?: Recargo; onGuardado?: (id: number) => void }) {
  const c = r?.condicion ?? {};
  const [f, setF] = useState({ codigo: r?.codigo ?? '', nombre: r?.nombre ?? '', tipo: r?.tipo ?? 'PORCENTAJE', valor: txt(r?.valor), minimo: txt(r?.minimo ?? 0), activo: r?.activo ?? true });
  const [cond, setCond] = useState({
    largo_cm_mayor: txt(c.largo_cm_mayor),
    peso_kg_mayor: txt(c.peso_kg_mayor),
    dia_semana: c.dia_semana ?? [],
    solo_cod: !!c.solo_cod,
    zona_extendida: !!c.zona_extendida,
    sobre: c.sobre ?? 'flete',
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const g = useGuardar(
    async () => {
      const condicion = {
        largo_cm_mayor: num(cond.largo_cm_mayor),
        peso_kg_mayor: num(cond.peso_kg_mayor),
        dia_semana: cond.dia_semana.length ? cond.dia_semana : null,
        solo_cod: cond.solo_cod,
        zona_extendida: cond.zona_extendida,
        sobre: f.tipo === 'PORCENTAJE' ? cond.sobre : 'flete',
      };
      const body = { ...f, valor: num(f.valor), minimo: num(f.minimo) ?? 0, condicion };
      const p = r ? api.PATCH('/admin/recargos/{recargo}', { params: { path: { recargo: r.id } as never }, body: body as never }) : api.POST('/admin/recargos', { body: body as never });
      return (await datos(p)) as unknown as { data: Recargo };
    },
    { invalidar: [['recargos']], exito: r ? 'Recargo guardado' : 'Recargo creado', alTerminar: (x) => onGuardado?.(x.data.id) },
  );
  const e = g.errores;
  const dia = (d: number) => setCond({ ...cond, dia_semana: cond.dia_semana.includes(d) ? cond.dia_semana.filter((x) => x !== d) : [...cond.dia_semana, d].sort() });

  return (
    <div className="space-y-4">
      <Grilla>
        <Campo etiqueta="Código *" placeholder="COMB" value={f.codigo} onChange={set('codigo')} error={e.codigo} />
        <Campo etiqueta="Nombre *" placeholder="Recargo por combustible" value={f.nombre} onChange={set('nombre')} error={e.nombre} />
        <Selector
          etiqueta="Tipo *"
          value={f.tipo}
          onChange={set('tipo')}
          opciones={[
            { valor: 'PORCENTAJE', texto: 'Porcentaje' },
            { valor: 'MONTO', texto: 'Monto fijo (Bs)' },
          ]}
          error={e.tipo}
        />
        <Campo
          etiqueta={f.tipo === 'PORCENTAJE' ? 'Valor (%) *' : 'Valor (Bs) *'}
          inputMode="decimal"
          value={f.valor}
          onChange={set('valor')}
          error={e.valor}
          ayuda={r?.usa_vigencias ? 'Respaldo: manda el valor de la vigencia actual.' : undefined}
        />
        {f.tipo === 'PORCENTAJE' && <Campo etiqueta="Mínimo (Bs)" inputMode="decimal" value={f.minimo} onChange={set('minimo')} error={e.minimo} ayuda="Si el porcentaje da menos, se cobra esto." />}
      </Grilla>
      <fieldset className="space-y-3 rounded-marca border border-borde p-4">
        <legend className="px-1 text-sm font-semibold">Cuándo se aplica</legend>
        <p className="text-xs text-tenue">Sin condiciones se aplica a todos los envíos. Con varias, tienen que cumplirse todas.</p>
        {e.condicion && <Aviso>{e.condicion}</Aviso>}
        <Grilla>
          <Campo etiqueta="La pieza mide más de (cm de largo)" inputMode="decimal" value={cond.largo_cm_mayor} onChange={(x) => setCond({ ...cond, largo_cm_mayor: x.target.value })} error={e['condicion.largo_cm_mayor']} />
          <Campo etiqueta="La pieza pesa más de (kg)" inputMode="decimal" value={cond.peso_kg_mayor} onChange={(x) => setCond({ ...cond, peso_kg_mayor: x.target.value })} error={e['condicion.peso_kg_mayor']} />
        </Grilla>
        <div>
          <span className="text-sm font-medium">Solo estos días</span>
          <div className="mt-1 flex flex-wrap gap-1" role="group" aria-label="Días de la semana">
            {DIAS.map((d, i) => (
              <button
                key={d}
                type="button"
                aria-pressed={cond.dia_semana.includes(i + 1)}
                onClick={() => dia(i + 1)}
                className={`rounded-marca border px-3 py-1 text-sm ${cond.dia_semana.includes(i + 1) ? 'border-marca bg-marca text-sobre-marca' : 'border-borde hover:bg-fondo'}`}
              >
                {d}
              </button>
            ))}
          </div>
        </div>
        <Interruptor etiqueta="Solo envíos contra entrega" checked={cond.solo_cod} onChange={(solo_cod) => setCond({ ...cond, solo_cod })} />
        <Interruptor etiqueta="Solo entregas en zona extendida" ayuda="Las zonas marcadas como extendidas en Zonas de reparto." checked={cond.zona_extendida} onChange={(zona_extendida) => setCond({ ...cond, zona_extendida })} />
        {f.tipo === 'PORCENTAJE' && (
          <Selector
            etiqueta="El porcentaje se calcula sobre"
            value={cond.sobre}
            onChange={(x) => setCond({ ...cond, sobre: x.target.value as 'flete' | 'monto_cod' })}
            opciones={[
              { valor: 'flete', texto: 'El flete' },
              { valor: 'monto_cod', texto: 'El monto a cobrar (contra entrega)' },
            ]}
          />
        )}
      </fieldset>
      {r && <Interruptor etiqueta="Activo" ayuda="Inactivo = no se cobra más (no se borra: figura en guías viejas)." checked={f.activo} onChange={(activo) => setF({ ...f, activo })} />}
      <div className="flex justify-end">
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {r ? 'Guardar' : 'Crear recargo'}
        </Boton>
      </div>
    </div>
  );
}

function Vigencias({ r }: { r: Recargo }) {
  const [f, setF] = useState({ valor: '', vigente_desde: hoy() });
  const g = useGuardar(() => datos(api.POST('/admin/recargos/{recargo}/vigencias', { params: { path: { recargo: r.id } as never }, body: { valor: num(f.valor), vigente_desde: f.vigente_desde } as never })), {
    invalidar: [['recargos']],
    exito: 'Nueva vigencia cargada',
    alTerminar: () => setF((x) => ({ ...x, valor: '' })),
  });
  const vigencias = [...(r.vigencias ?? [])].reverse();
  const hoyIso = hoy();
  return (
    <Panel titulo="Vigencias" subtitulo="Para valores que cambian con el tiempo: la nueva cierra la anterior el día previo.">
      {vigencias.length > 0 ? (
        <ul className="mb-4 divide-y divide-borde text-sm">
          {vigencias.map((v) => {
            const actual = v.vigente_desde <= hoyIso && (!v.vigente_hasta || v.vigente_hasta >= hoyIso);
            return (
              <li key={v.vigente_desde} className="flex items-center justify-between gap-3 py-2">
                <span>
                  {diaCorto(v.vigente_desde)} → {v.vigente_hasta ? diaCorto(v.vigente_hasta) : 'sin fin'}
                </span>
                <span className="flex items-center gap-2">
                  {actual && <Insignia tono="verde">Actual</Insignia>}
                  <b>{valorRecargo(r.tipo, v.valor)}</b>
                </span>
              </li>
            );
          })}
        </ul>
      ) : (
        <p className="mb-4 text-sm text-tenue">Sin vigencias: se cobra el valor fijo.</p>
      )}
      <div className="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto]">
        <Campo etiqueta={r.tipo === 'PORCENTAJE' ? 'Nuevo valor (%)' : 'Nuevo valor (Bs)'} inputMode="decimal" value={f.valor} onChange={(e) => setF({ ...f, valor: e.target.value })} error={g.errores.valor} />
        <Campo etiqueta="Desde" type="date" value={f.vigente_desde} onChange={(e) => setF({ ...f, vigente_desde: e.target.value })} error={g.errores.vigente_desde} />
        <Boton variante="secundario" icono="add" cargando={g.isPending} disabled={!f.valor} onClick={() => g.mutate(undefined)}>
          Agregar
        </Boton>
      </div>
    </Panel>
  );
}
