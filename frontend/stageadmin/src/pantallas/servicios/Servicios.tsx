import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs, entero } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { UltimoCambio, type Cambio } from '@comun/ui/UltimoCambio';

export type Servicio = {
  id: number;
  codigo: string;
  nombre: string;
  ambito: 'LOCAL' | 'NACIONAL' | 'AEREO';
  tipo_carga: string | null;
  horas_compromiso: number | null;
  factor_volumetrico: number;
  admite_seguro: boolean;
  exige_foto_recojo: boolean;
  exige_doc_entrega: boolean;
  permite_ventana_entrega: boolean;
  permite_cambio_fecha: boolean;
  permite_cambio_lugar: boolean;
  cambio_lugar_requiere_aprobacion: boolean;
  permite_autorizado: boolean;
  max_dias_reprogramar: number;
  visible_cliente: boolean;
  activo: boolean;
  peso_max_pieza_kg: number | null;
  requiere_habilitacion?: boolean;
  habilitacion?: 'AUTOMATICA' | 'MANUAL';
  tarifarios_count: number;
  ultimo_cambio?: Cambio;
};

export const AMBITO: Record<string, string> = { LOCAL: 'Local (misma ciudad)', NACIONAL: 'Nacional', AEREO: 'Aéreo' };

type Seccion = 'servicios' | 'categorias' | 'seguros';

/** ADM-07 Servicios: lo que vende la empresa, qué contenido acepta y cómo cobra el seguro. */
export function Servicios() {
  const [seccion, setSeccion] = useState<Seccion>('servicios');
  return (
    <>
      <Encabezado titulo="Servicios" subtitulo="Los servicios que ofrece la empresa, el contenido que acepta y las tarifas de seguro." />
      <Pestanas
        actual={seccion}
        onCambiar={setSeccion}
        pestanas={[
          { valor: 'servicios', texto: 'Servicios', icono: 'package_2' },
          { valor: 'categorias', texto: 'Contenido aceptado', icono: 'category' },
          { valor: 'seguros', texto: 'Seguro', icono: 'verified_user' },
        ]}
      />
      <div className="mt-5">
        {seccion === 'servicios' && <ListaServicios />}
        {seccion === 'categorias' && <Categorias />}
        {seccion === 'seguros' && <Seguros />}
      </div>
    </>
  );
}

function ListaServicios() {
  const [filtro, setFiltro] = useState({ q: '', ambito: '', activo: '' });
  const [abierto, setAbierto] = useState<Servicio | 'nuevo' | null>(null);
  const q = useQuery({
    queryKey: ['servicios', filtro],
    queryFn: async () => {
      const query = Object.fromEntries(Object.entries(filtro).filter(([, v]) => v));
      return (await datos(api.GET('/admin/servicios', { params: { query: query as never } }))).data as unknown as Servicio[];
    },
  });

  return (
    <Panel
      accion={
        <Boton icono="add" onClick={() => setAbierto('nuevo')}>
          Nuevo servicio
        </Boton>
      }
      titulo="Servicios"
    >
      <div className="mb-4 grid gap-3 sm:grid-cols-[1fr_12rem_10rem]">
        <Campo etiqueta="Buscar" placeholder="Código o nombre" value={filtro.q} onChange={(e) => setFiltro({ ...filtro, q: e.target.value })} />
        <Selector etiqueta="Ámbito" value={filtro.ambito} vacio="Todos" onChange={(e) => setFiltro({ ...filtro, ambito: e.target.value })} opciones={Object.entries(AMBITO).map(([valor, texto]) => ({ valor, texto }))} />
        <Selector
          etiqueta="Mostrar"
          value={filtro.activo}
          vacio="Todos"
          onChange={(e) => setFiltro({ ...filtro, activo: e.target.value })}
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
          clave={(s) => s.id}
          onFila={setAbierto}
          vacio="No hay servicios con esos filtros."
          columnas={[
            {
              titulo: 'Servicio',
              celda: (s) => (
                <div>
                  <b>{s.nombre}</b> <small className="text-tenue">{s.codigo}</small>
                </div>
              ),
            },
            { titulo: 'Ámbito', celda: (s) => AMBITO[s.ambito] ?? s.ambito },
            { titulo: 'Compromiso', celda: (s) => (s.horas_compromiso ? `${s.horas_compromiso} h` : '—') },
            { titulo: 'Factor vol.', className: 'text-right', celda: (s) => entero(s.factor_volumetrico) },
            { titulo: 'Tarifarios', className: 'text-right', celda: (s) => s.tarifarios_count },
            {
              titulo: 'Estado',
              celda: (s) => (
                <div className="flex flex-wrap gap-1">
                  <Insignia tono={s.activo ? 'verde' : 'gris'}>{s.activo ? 'Activo' : 'Inactivo'}</Insignia>
                  {!s.visible_cliente && <Insignia tono="amarillo">Oculto al cliente</Insignia>}
                  {s.requiere_habilitacion && <Insignia tono="azul">Con habilitación</Insignia>}
                </div>
              ),
            },
          ]}
        />
      )}
      {abierto && <FichaServicio servicio={abierto === 'nuevo' ? null : abierto} onCerrar={() => setAbierto(null)} />}
    </Panel>
  );
}

const num = (s: string) => (s.trim() === '' ? null : Number(s.replace(',', '.')));
const txt = (n: number | null | undefined) => (n == null ? '' : String(n));

const OPCIONES: { campo: keyof Servicio; etiqueta: string; ayuda?: string }[] = [
  { campo: 'admite_seguro', etiqueta: 'Admite seguro', ayuda: 'El cliente puede asegurar el valor declarado.' },
  { campo: 'exige_foto_recojo', etiqueta: 'Foto obligatoria al recoger' },
  { campo: 'exige_doc_entrega', etiqueta: 'Documento obligatorio al entregar', ayuda: 'El mensajero registra el CI de quien recibe.' },
  { campo: 'permite_ventana_entrega', etiqueta: 'Permite elegir horario de entrega' },
  { campo: 'permite_cambio_fecha', etiqueta: 'Permite reprogramar la entrega' },
  { campo: 'permite_cambio_lugar', etiqueta: 'Permite cambiar el lugar de entrega' },
  { campo: 'cambio_lugar_requiere_aprobacion', etiqueta: 'El cambio de lugar lo aprueba la empresa' },
  { campo: 'permite_autorizado', etiqueta: 'Permite que reciba un autorizado' },
  { campo: 'visible_cliente', etiqueta: 'Visible para el cliente', ayuda: 'Apagado = solo se usa desde la oficina.' },
];

function FichaServicio({ servicio, onCerrar }: { servicio: Servicio | null; onCerrar: () => void }) {
  const cat = useCatalogos();
  const s = servicio;
  const [f, setF] = useState({
    codigo: s?.codigo ?? '',
    nombre: s?.nombre ?? '',
    ambito: s?.ambito ?? 'NACIONAL',
    tipo_carga: s?.tipo_carga ?? '',
    horas_compromiso: txt(s?.horas_compromiso),
    factor_volumetrico: txt(s?.factor_volumetrico ?? 5000),
    max_dias_reprogramar: txt(s?.max_dias_reprogramar ?? 5),
    peso_max_pieza_kg: txt(s?.peso_max_pieza_kg),
    requiere_habilitacion: s?.requiere_habilitacion ?? false,
    habilitacion: s?.habilitacion ?? 'MANUAL',
    activo: s?.activo ?? true,
    ...Object.fromEntries(OPCIONES.map((o) => [o.campo, (s?.[o.campo] as boolean | undefined) ?? !['exige_foto_recojo', 'exige_doc_entrega', 'cambio_lugar_requiere_aprobacion'].includes(o.campo)])),
  } as Record<string, string | boolean>);
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const g = useGuardar(
    async () => {
      const body = {
        ...f,
        tipo_carga: f.tipo_carga || null,
        horas_compromiso: num(f.horas_compromiso as string),
        factor_volumetrico: num(f.factor_volumetrico as string),
        max_dias_reprogramar: num(f.max_dias_reprogramar as string),
        peso_max_pieza_kg: num(f.peso_max_pieza_kg as string),
      };
      return s ? datos(api.PATCH('/admin/servicios/{servicio}', { params: { path: { servicio: s.id } as never }, body: body as never })) : datos(api.POST('/admin/servicios', { body: body as never }));
    },
    { invalidar: [['servicios']], exito: s ? 'Servicio guardado' : 'Servicio creado', alTerminar: onCerrar },
  );
  const e = g.errores;

  return (
    <Modal
      abierto
      lateral
      titulo={s ? s.nombre : 'Nuevo servicio'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {s ? 'Guardar' : 'Crear servicio'}
        </Boton>
      }
    >
      <div className="space-y-4">
        <Grilla>
          <Campo etiqueta="Código *" placeholder="EXP" value={f.codigo as string} onChange={set('codigo')} error={e.codigo} ayuda="Mayúsculas y números; sale en la guía." />
          <Campo etiqueta="Nombre *" value={f.nombre as string} onChange={set('nombre')} error={e.nombre} />
          <Selector etiqueta="Ámbito *" value={f.ambito as string} onChange={set('ambito')} opciones={Object.entries(AMBITO).map(([valor, texto]) => ({ valor, texto }))} error={e.ambito} />
          <Selector etiqueta="Tipo de carga" value={f.tipo_carga as string} vacio="Cualquiera" onChange={set('tipo_carga')} opciones={(cat.data?.tipos_carga ?? []).map((t) => ({ valor: t.codigo, texto: t.descripcion }))} error={e.tipo_carga} />
          <Campo etiqueta="Horas comprometidas" inputMode="numeric" placeholder="48" value={f.horas_compromiso as string} onChange={set('horas_compromiso')} error={e.horas_compromiso} ayuda="Plazo de entrega que se promete." />
          <Campo etiqueta="Factor volumétrico *" inputMode="decimal" value={f.factor_volumetrico as string} onChange={set('factor_volumetrico')} error={e.factor_volumetrico} ayuda="Peso vol. = largo × ancho × alto (cm) ÷ factor." />
          <Campo etiqueta="Máx. días para reprogramar *" inputMode="numeric" value={f.max_dias_reprogramar as string} onChange={set('max_dias_reprogramar')} error={e.max_dias_reprogramar} />
          <Campo etiqueta="Peso máximo por pieza (kg)" inputMode="decimal" placeholder="Sin tope" value={f.peso_max_pieza_kg as string} onChange={set('peso_max_pieza_kg')} error={e.peso_max_pieza_kg} />
        </Grilla>
        <fieldset className="space-y-3 rounded-marca border border-borde p-4">
          <legend className="px-1 text-sm font-semibold">Opciones del servicio</legend>
          {OPCIONES.map((o) => (
            <Interruptor key={o.campo} etiqueta={o.etiqueta} ayuda={o.ayuda} checked={!!f[o.campo]} onChange={(v) => setF({ ...f, [o.campo]: v })} />
          ))}
        </fieldset>
        <fieldset className="space-y-3 rounded-marca border border-borde p-4">
          <legend className="px-1 text-sm font-semibold">Alta del servicio para el cliente</legend>
          <Interruptor etiqueta="El cliente tiene que pedirlo" ayuda="Aparece en StageCLI como «Alta de servicio» antes de poder usarlo." checked={!!f.requiere_habilitacion} onChange={(v) => setF({ ...f, requiere_habilitacion: v })} />
          {f.requiere_habilitacion && (
            <Selector
              etiqueta="Cómo se habilita"
              value={f.habilitacion as string}
              onChange={set('habilitacion')}
              opciones={[
                { valor: 'AUTOMATICA', texto: 'Automática (al pedirlo)' },
                { valor: 'MANUAL', texto: 'Manual (la revisa la empresa)' },
              ]}
              error={e.habilitacion}
            />
          )}
        </fieldset>
        {s && <Interruptor etiqueta="Activo" ayuda="Un servicio inactivo no se ofrece (no se borra: está en guías)." checked={!!f.activo} onChange={(v) => setF({ ...f, activo: v })} />}
        {s?.ultimo_cambio && <UltimoCambio cambio={s.ultimo_cambio} />}
      </div>
    </Modal>
  );
}

type Categoria = {
  codigo: string;
  descripcion: string;
  etiqueta: string;
  aceptada: boolean;
  admite_aereo: boolean;
  admite_terrestre: boolean;
  requiere_embalaje_especial: boolean;
  requiere_declaracion: boolean;
  foto_obligatoria_recojo: boolean;
  categoria_seguro: string;
  peso_minimo_kg: number | null;
  plazo_max_horas: number | null;
  largo_max_aereo_cm: number | null;
  custodia_max_dias: number | null;
  notas: string | null;
};
type CatalogoContenido = {
  tipos_envio: { codigo: string; descripcion: string; modo_transporte: string; requiere_dimensiones: boolean; peso_maximo_kg: number | null }[];
  categorias: Categoria[];
  articulos_restringidos: { codigo: string; descripcion: string; prohibido: boolean; solo_terrestre: boolean }[];
};

function Categorias() {
  const [editando, setEditando] = useState<Categoria | null>(null);
  const q = useQuery({
    queryKey: ['categorias-contenido'],
    queryFn: async () => (await datos(api.GET('/admin/servicios/categorias-contenido'))).data as unknown as CatalogoContenido,
  });
  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const c = q.data;
  const si = (b: boolean) => (b ? <Insignia tono="verde">Sí</Insignia> : <Insignia tono="gris">No</Insignia>);

  return (
    <div className="space-y-5">
      <Panel titulo="Categorías de contenido" subtitulo="Qué acepta la empresa y por qué medio puede viajar. Se controla al registrar cada pieza.">
        <Tabla
          filas={c.categorias}
          clave={(x) => x.codigo}
          onFila={setEditando}
          columnas={[
            {
              titulo: 'Categoría',
              celda: (x) => (
                <div>
                  <b>{x.descripcion}</b>
                  {x.notas && <small className="block text-tenue">{x.notas}</small>}
                </div>
              ),
            },
            { titulo: 'Aceptada', celda: (x) => si(x.aceptada) },
            { titulo: 'Aéreo', celda: (x) => si(x.admite_aereo) },
            { titulo: 'Terrestre', celda: (x) => si(x.admite_terrestre) },
            {
              titulo: 'Límites',
              celda: (x) => (
                <span className="text-sm text-tenue">
                  {[
                    x.peso_minimo_kg != null && `desde ${entero(x.peso_minimo_kg)} kg`,
                    x.plazo_max_horas != null && `máx. ${x.plazo_max_horas} h por tierra`,
                    x.largo_max_aereo_cm != null && `largo aéreo ≤ ${entero(x.largo_max_aereo_cm)} cm`,
                    x.custodia_max_dias != null && `custodia ${x.custodia_max_dias} d`,
                  ]
                    .filter(Boolean)
                    .join(' · ') || '—'}
                </span>
              ),
            },
            { titulo: 'Seguro', celda: (x) => x.categoria_seguro },
          ]}
        />
      </Panel>
      <div className="grid gap-5 lg:grid-cols-2">
        <Panel titulo="Tipos de envío" subtitulo="Catálogo de la plataforma.">
          <ul className="divide-y divide-borde text-sm">
            {c.tipos_envio.map((t) => (
              <li key={t.codigo} className="flex justify-between gap-3 py-2">
                <span>{t.descripcion}</span>
                <span className="text-tenue">
                  {t.modo_transporte}
                  {t.peso_maximo_kg != null && ` · hasta ${entero(t.peso_maximo_kg)} kg`}
                </span>
              </li>
            ))}
          </ul>
        </Panel>
        <Panel titulo="Artículos restringidos" subtitulo="No se aceptan, o solo viajan por tierra.">
          <ul className="divide-y divide-borde text-sm">
            {c.articulos_restringidos.map((a) => (
              <li key={a.codigo} className="flex justify-between gap-3 py-2">
                <span>{a.descripcion}</span>
                {a.prohibido ? <Insignia tono="rojo">Prohibido</Insignia> : a.solo_terrestre ? <Insignia tono="amarillo">Solo terrestre</Insignia> : null}
              </li>
            ))}
          </ul>
        </Panel>
      </div>
      {editando && <FormCategoria c={editando} onCerrar={() => setEditando(null)} />}
    </div>
  );
}

function FormCategoria({ c, onCerrar }: { c: Categoria; onCerrar: () => void }) {
  const [f, setF] = useState({
    aceptada: c.aceptada,
    admite_aereo: c.admite_aereo,
    admite_terrestre: c.admite_terrestre,
    peso_minimo_kg: txt(c.peso_minimo_kg),
    plazo_max_horas: txt(c.plazo_max_horas),
    largo_max_aereo_cm: txt(c.largo_max_aereo_cm),
    custodia_max_dias: txt(c.custodia_max_dias),
    notas: c.notas ?? '',
  });
  const g = useGuardar(
    () =>
      datos(
        api.PATCH('/admin/servicios/categorias-contenido/{categoria}', {
          params: { path: { categoria: c.codigo } as never },
          body: {
            ...f,
            peso_minimo_kg: num(f.peso_minimo_kg),
            plazo_max_horas: num(f.plazo_max_horas),
            largo_max_aereo_cm: num(f.largo_max_aereo_cm),
            custodia_max_dias: num(f.custodia_max_dias),
            notas: f.notas.trim() || null,
          } as never,
        }),
      ),
    { invalidar: [['categorias-contenido']], exito: 'Categoría guardada', alTerminar: onCerrar },
  );
  const e = g.errores;
  return (
    <Modal
      abierto
      titulo={c.descripcion}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
            Guardar
          </Boton>
        </>
      }
    >
      <div className="space-y-4">
        <Interruptor etiqueta="La empresa acepta este contenido" checked={f.aceptada} onChange={(aceptada) => setF({ ...f, aceptada })} />
        <Interruptor etiqueta="Puede viajar por avión" checked={f.admite_aereo} onChange={(admite_aereo) => setF({ ...f, admite_aereo })} />
        <Interruptor etiqueta="Puede viajar por tierra" checked={f.admite_terrestre} onChange={(admite_terrestre) => setF({ ...f, admite_terrestre })} />
        <Grilla>
          <Campo etiqueta="Pesado desde (kg)" inputMode="decimal" value={f.peso_minimo_kg} onChange={(x) => setF({ ...f, peso_minimo_kg: x.target.value })} error={e.peso_minimo_kg} />
          <Campo etiqueta="Plazo máximo por tierra (h)" inputMode="numeric" value={f.plazo_max_horas} onChange={(x) => setF({ ...f, plazo_max_horas: x.target.value })} error={e.plazo_max_horas} />
          <Campo etiqueta="Largo máximo por avión (cm)" inputMode="decimal" value={f.largo_max_aereo_cm} onChange={(x) => setF({ ...f, largo_max_aereo_cm: x.target.value })} error={e.largo_max_aereo_cm} />
          <Campo etiqueta="Días de custodia" inputMode="numeric" value={f.custodia_max_dias} onChange={(x) => setF({ ...f, custodia_max_dias: x.target.value })} error={e.custodia_max_dias} />
        </Grilla>
        <AreaTexto etiqueta="Notas" value={f.notas} onChange={(x) => setF({ ...f, notas: x.target.value })} error={e.notas} />
        <p className="text-xs text-tenue">Un campo vacío usa el valor de la plataforma.</p>
      </div>
    </Modal>
  );
}

type TarifaSeguro = { categoria: string; configurada: boolean; tasa?: number; tasa_pct?: number; prima_minima?: number; valor_max_asegurable?: number | null; aseguradora?: string | null };
const CATEGORIA_SEGURO: Record<string, string> = { GENERAL: 'General', FRAGIL: 'Frágil', ELECTRONICO: 'Electrónico' };

function Seguros() {
  const q = useQuery({
    queryKey: ['tarifas-seguro'],
    queryFn: async () => (await datos(api.GET('/admin/tarifas-seguro'))).data as unknown as TarifaSeguro[],
  });
  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  return (
    <div className="grid gap-5 lg:grid-cols-3">
      {q.data.map((t) => (
        <FormSeguro key={JSON.stringify(t)} t={t} />
      ))}
    </div>
  );
}

function FormSeguro({ t }: { t: TarifaSeguro }) {
  const [f, setF] = useState({ tasa_pct: txt(t.tasa_pct), prima_minima: txt(t.prima_minima ?? 0), valor_max_asegurable: txt(t.valor_max_asegurable), aseguradora: t.aseguradora ?? '' });
  const g = useGuardar(
    () => {
      const pct = num(f.tasa_pct);
      return datos(
        api.PUT('/admin/tarifas-seguro/{categoria}', {
          params: { path: { categoria: t.categoria } as never },
          body: { tasa: pct == null ? null : Math.round(pct * 100) / 10000, prima_minima: num(f.prima_minima) ?? 0, valor_max_asegurable: num(f.valor_max_asegurable), aseguradora: f.aseguradora.trim() || null } as never,
        }),
      );
    },
    { invalidar: [['tarifas-seguro']], exito: `Seguro ${CATEGORIA_SEGURO[t.categoria] ?? t.categoria} guardado` },
  );
  const e = g.errores;
  const ejemplo = num(f.tasa_pct) != null ? Math.max((1000 * num(f.tasa_pct)!) / 100, num(f.prima_minima) ?? 0) : null;
  return (
    <Panel titulo={CATEGORIA_SEGURO[t.categoria] ?? t.categoria} accion={t.configurada ? <Insignia tono="verde">Configurada</Insignia> : <Insignia tono="amarillo">Sin tarifa</Insignia>}>
      <div className="space-y-3">
        <Campo etiqueta="Tasa (% del valor declarado) *" inputMode="decimal" placeholder="1,5" value={f.tasa_pct} onChange={(x) => setF({ ...f, tasa_pct: x.target.value })} error={e.tasa} />
        <Campo etiqueta="Prima mínima (Bs)" inputMode="decimal" value={f.prima_minima} onChange={(x) => setF({ ...f, prima_minima: x.target.value })} error={e.prima_minima} />
        <Campo etiqueta="Valor máximo asegurable (Bs)" inputMode="decimal" placeholder="Sin tope" value={f.valor_max_asegurable} onChange={(x) => setF({ ...f, valor_max_asegurable: x.target.value })} error={e.valor_max_asegurable} />
        <Campo etiqueta="Aseguradora" value={f.aseguradora} onChange={(x) => setF({ ...f, aseguradora: x.target.value })} error={e.aseguradora} />
        {ejemplo != null && <p className="text-xs text-tenue">Ejemplo: asegurar Bs 1.000 cuesta {bs(ejemplo)}.</p>}
        <div className="flex justify-end">
          <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
            Guardar
          </Boton>
        </div>
      </div>
    </Panel>
  );
}
