import { useEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import { useSucursalesParaElegir } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, entero, hoy, pct } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type Talonario = {
  id: number;
  sucursal: { id: number; abreviatura: string; nombre: string; tipo: string } | null;
  desde: number;
  hasta: number;
  cantidad: number;
  entregado_a: string | null;
  entregado_en: string | null;
  usados: number;
  avance: number;
  impreso: boolean;
  anulado: boolean;
  motivo_anulacion: string | null;
};
type Comision = { id: number; porcentaje: number; monto_por_guia: number; vigente_desde: string; vigente_hasta: string | null };
type Agencia = { id: number; abreviatura: string; nombre: string; activa: boolean; comision_vigente: Comision | null; historial: Comision[] };
type Reporte = { mes: string; nota: string; agencias: { sucursal_id: number; abreviatura: string; nombre: string; guias: number; ventas: number; comision: number }[]; total_comision: number };
type Indicador = {
  mes: string;
  sucursales: {
    sucursal_id: number;
    abreviatura: string;
    nombre: string;
    tipo: string;
    guias: number;
    por_canal: { mostrador_movil: number; talonario: number; importacion: number; otros: number };
    bultos_sin_guia: number;
    registro_en_origen_pct: number | null;
  }[];
};
type Pestana = 'talonarios' | 'agencias' | 'indicador';

const fecha = (iso: string | null) => (iso ? `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)}` : '—');
const mesActual = () => hoy().slice(0, 7);
const comisionTexto = (c: Comision | null) =>
  !c
    ? 'Sin comisión'
    : [c.porcentaje > 0 && `${pct(c.porcentaje, c.porcentaje % 1 ? 1 : 0)} de la venta`, c.monto_por_guia > 0 && `${bs(c.monto_por_guia)} por guía`].filter(Boolean).join(' + ') || 'Sin comisión';

/** ADM-26 Talonarios y agencias: guías preimpresas por rango, comisiones de agencias y registro en origen. */
export function Talonarios() {
  const [pestana, setPestana] = useState<Pestana>('talonarios');
  return (
    <>
      <Encabezado titulo="Talonarios y agencias" subtitulo="Rangos de guías preimpresas para sucursales y agencias sin sistema, y la comisión de cada agencia." />
      <Pestanas<Pestana>
        actual={pestana}
        onCambiar={setPestana}
        pestanas={[
          { valor: 'talonarios', texto: 'Talonarios' },
          { valor: 'agencias', texto: 'Agencias y comisiones' },
          { valor: 'indicador', texto: 'Registro en origen' },
        ]}
      />
      {pestana === 'talonarios' && <ListaTalonarios />}
      {pestana === 'agencias' && <Agencias />}
      {pestana === 'indicador' && <RegistroEnOrigen />}
    </>
  );
}

function ListaTalonarios() {
  const qc = useQueryClient();
  const avisar = useAviso();
  const sucursales = useSucursalesParaElegir();
  const [filtro, setFiltro] = useState({ sucursal_id: '', anulado: '0' });
  const [nuevo, setNuevo] = useState(false);
  const [anulando, setAnulando] = useState<Talonario | null>(null);
  const [imprimiendo, setImprimiendo] = useState<number | null>(null);
  const lista = useQuery({
    queryKey: ['talonarios', filtro],
    queryFn: async () =>
      (await datos(api.GET('/admin/talonarios', { params: { query: Object.fromEntries(Object.entries(filtro).filter(([, v]) => v !== '')) as never } }))).data as unknown as Talonario[],
  });
  const anular = useGuardar(
    async ({ id, motivo }: { id: number; motivo: string }) => datos(api.POST('/admin/talonarios/{talonario}/anular', { params: { path: { talonario: id } as never }, body: { motivo } as never })),
    { invalidar: [['talonarios']], exito: 'Talonario anulado.', alTerminar: () => setAnulando(null) },
  );
  const imprimir = async (t: Talonario) => {
    setImprimiendo(t.id);
    try {
      await descargar(`/admin/talonarios/${t.id}/pdf`, `talonario-${t.desde}-${t.hasta}.pdf`);
      await qc.invalidateQueries({ queryKey: ['talonarios'] });
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setImprimiendo(null);
    }
  };

  return (
    <Panel
      accion={
        <Boton icono="add" onClick={() => setNuevo(true)}>
          Nuevo talonario
        </Boton>
      }
    >
      <div className="mb-4 grid gap-3 sm:grid-cols-3">
        <Selector
          etiqueta="Sucursal o agencia"
          vacio="Todas"
          opciones={sucursales.map((s) => ({ valor: String(s.id), texto: `${s.abreviatura} · ${s.nombre}` }))}
          value={filtro.sucursal_id}
          onChange={(e) => setFiltro({ ...filtro, sucursal_id: e.target.value })}
        />
        <Selector
          etiqueta="Estado"
          opciones={[
            { valor: '0', texto: 'Vigentes' },
            { valor: '1', texto: 'Anulados' },
          ]}
          vacio="Todos"
          value={filtro.anulado}
          onChange={(e) => setFiltro({ ...filtro, anulado: e.target.value })}
        />
      </div>
      {lista.isLoading ? (
        <Cargando />
      ) : (
        <Tabla
          filas={lista.data ?? []}
          clave={(t) => t.id}
          vacio="No hay talonarios."
          columnas={[
            {
              titulo: 'Rango',
              celda: (t) => (
                <div>
                  <b>
                    {t.desde} a {t.hasta}
                  </b>
                  <div className="text-xs text-tenue">{entero(t.cantidad)} guías</div>
                </div>
              ),
            },
            { titulo: 'Sucursal', celda: (t) => (t.sucursal ? `${t.sucursal.abreviatura} · ${t.sucursal.nombre}` : '—') },
            {
              titulo: 'Entregado a',
              celda: (t) => (
                <div>
                  {t.entregado_a ?? '—'}
                  <div className="text-xs text-tenue">{fecha(t.entregado_en)}</div>
                </div>
              ),
            },
            {
              titulo: 'Usados',
              celda: (t) => (
                <div className="w-36">
                  <div className="mb-1 text-xs">
                    {t.usados} de {t.cantidad}
                  </div>
                  <div className="h-2 overflow-hidden rounded-full bg-fondo" role="progressbar" aria-label={`Usados del talonario ${t.desde}`} aria-valuenow={Math.round(t.avance * 100)}>
                    <div className="h-full bg-marca" style={{ width: `${Math.min(100, t.avance * 100)}%` }} />
                  </div>
                </div>
              ),
            },
            {
              titulo: 'Estado',
              celda: (t) =>
                t.anulado ? (
                  <span title={t.motivo_anulacion ?? ''}>
                    <Insignia tono="rojo">Anulado</Insignia>
                  </span>
                ) : t.usados >= t.cantidad ? (
                  <Insignia tono="gris">Completo</Insignia>
                ) : t.impreso ? (
                  <Insignia tono="verde">Impreso</Insignia>
                ) : (
                  <Insignia tono="amarillo">Sin imprimir</Insignia>
                ),
            },
            {
              titulo: '',
              celda: (t) =>
                !t.anulado && (
                  <span className="inline-flex">
                    <Boton variante="fantasma" icono="print" aria-label={`Imprimir talonario ${t.desde}`} cargando={imprimiendo === t.id} onClick={() => imprimir(t)} />
                    <Boton variante="fantasma" icono="block" aria-label={`Anular talonario ${t.desde}`} onClick={() => setAnulando(t)} />
                  </span>
                ),
            },
          ]}
        />
      )}
      {nuevo && <NuevoTalonario onCerrar={() => setNuevo(false)} />}
      {anulando && (
        <DialogoTexto
          titulo={`Anular talonario ${anulando.desde} a ${anulando.hasta}`}
          etiqueta="Motivo"
          textoBoton="Anular"
          obligatorio
          peligro
          cargando={anular.isPending}
          error={anular.errores.motivo}
          onCerrar={() => setAnulando(null)}
          onAceptar={(motivo) => anular.mutate({ id: anulando.id, motivo })}
        >
          <p className="mb-3 text-sm">Las guías que no se usaron dejan de valer. Las ya registradas ({anulando.usados}) siguen su curso.</p>
        </DialogoTexto>
      )}
    </Panel>
  );
}

function NuevoTalonario({ onCerrar }: { onCerrar: () => void }) {
  const sucursales = useSucursalesParaElegir();
  const [f, setF] = useState({ sucursal_id: '', cantidad: '50', entregado_a: '', desde: '' });
  const [cantidad, setCantidad] = useState(50);
  useEffect(() => {
    const t = setTimeout(() => setCantidad(Number(f.cantidad) || 0), 300);
    return () => clearTimeout(t);
  }, [f.cantidad]);
  const propuesta = useQuery({
    queryKey: ['talonarios', 'propuesta', cantidad],
    enabled: cantidad >= 1 && cantidad <= 500,
    queryFn: async () => (await datos(api.GET('/admin/talonarios/propuesta', { params: { query: { cantidad } as never } }))).data as unknown as { desde: number; hasta: number },
  });
  const guardar = useGuardar(
    async () =>
      datos(
        api.POST('/admin/talonarios', {
          body: { sucursal_id: Number(f.sucursal_id) || null, cantidad: Number(f.cantidad), entregado_a: f.entregado_a, desde: f.desde ? Number(f.desde) : null } as never,
        }),
      ),
    {
      invalidar: [['talonarios']],
      exito: (r) => {
        const t = (r as unknown as { data: Talonario }).data;
        return `Talonario ${t.desde} a ${t.hasta} creado.`;
      },
      alTerminar: onCerrar,
    },
  );
  const e = guardar.errores;
  const desde = f.desde ? Number(f.desde) : propuesta.data?.desde;
  return (
    <Modal
      abierto
      titulo="Nuevo talonario"
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
          Crear talonario
        </Boton>
      }
    >
      <div className="space-y-4">
        <Selector
          etiqueta="Sucursal o agencia *"
          vacio="Elegí…"
          opciones={sucursales.map((s) => ({ valor: String(s.id), texto: `${s.abreviatura} · ${s.nombre}` }))}
          value={f.sucursal_id}
          onChange={(ev) => setF({ ...f, sucursal_id: ev.target.value })}
          error={e.sucursal_id}
        />
        <Grilla>
          <Campo etiqueta="Cantidad de guías *" type="number" min={1} max={500} value={f.cantidad} onChange={(ev) => setF({ ...f, cantidad: ev.target.value })} error={e.cantidad} />
          <Campo
            etiqueta="Desde el número"
            type="number"
            min={1}
            placeholder={propuesta.data ? String(propuesta.data.desde) : ''}
            ayuda="Vacío: el siguiente rango libre."
            value={f.desde}
            onChange={(ev) => setF({ ...f, desde: ev.target.value })}
            error={e.desde}
          />
        </Grilla>
        {desde && Number(f.cantidad) > 0 && (
          <Aviso tono="info">
            Guías del <b>{desde}</b> al <b>{desde + Number(f.cantidad) - 1}</b>.
          </Aviso>
        )}
        <Campo etiqueta="Entregado a *" placeholder="Nombre del responsable" value={f.entregado_a} onChange={(ev) => setF({ ...f, entregado_a: ev.target.value })} error={e.entregado_a} />
      </div>
    </Modal>
  );
}

function Agencias() {
  const [mes, setMes] = useState(mesActual());
  const [editando, setEditando] = useState<Agencia | null>(null);
  const agencias = useQuery({ queryKey: ['agencias'], queryFn: async () => (await datos(api.GET('/admin/agencias'))).data as unknown as Agencia[] });
  const reporte = useQuery({
    queryKey: ['agencias', 'reporte', mes],
    enabled: /^\d{4}-\d{2}$/.test(mes),
    queryFn: async () => (await datos(api.GET('/admin/agencias/reporte', { params: { query: { mes } as never } }))).data as unknown as Reporte,
  });
  return (
    <div className="space-y-4">
      <Panel titulo="Comisión por agencia">
        {agencias.isLoading ? (
          <Cargando />
        ) : (
          <Tabla
            filas={agencias.data ?? []}
            clave={(a) => a.id}
            vacio="No hay sucursales de tipo agencia."
            columnas={[
              {
                titulo: 'Agencia',
                celda: (a) => (
                  <div>
                    <b>{a.nombre}</b> <span className="text-xs text-tenue">{a.abreviatura}</span>
                    {!a.activa && <Insignia tono="gris">Inactiva</Insignia>}
                  </div>
                ),
              },
              { titulo: 'Comisión vigente', celda: (a) => comisionTexto(a.comision_vigente) },
              { titulo: 'Desde', celda: (a) => fecha(a.comision_vigente?.vigente_desde ?? null) },
              {
                titulo: '',
                celda: (a) => (
                  <Boton variante="fantasma" icono="edit" onClick={() => setEditando(a)}>
                    Cambiar comisión
                  </Boton>
                ),
              },
            ]}
          />
        )}
      </Panel>
      <Panel
        titulo="Reporte mensual"
        subtitulo={reporte.data?.nota}
        accion={
          <div className="w-44">
            <Campo etiqueta="Mes" type="month" value={mes} onChange={(e) => setMes(e.target.value)} />
          </div>
        }
      >
        {reporte.isLoading || !reporte.data ? (
          <Cargando />
        ) : (
          <>
            <Tabla
              filas={reporte.data.agencias}
              clave={(a) => a.sucursal_id}
              vacio="Ninguna agencia registró guías ese mes."
              columnas={[
                { titulo: 'Agencia', celda: (a) => `${a.abreviatura} · ${a.nombre}` },
                { titulo: 'Guías', celda: (a) => entero(a.guias), className: 'text-right' },
                { titulo: 'Ventas', celda: (a) => bs(a.ventas), className: 'text-right' },
                { titulo: 'Comisión', celda: (a) => <b>{bs(a.comision)}</b>, className: 'text-right' },
              ]}
            />
            <p className="mt-3 text-right text-sm">
              Total de comisiones: <b>{bs(reporte.data.total_comision)}</b>
            </p>
          </>
        )}
      </Panel>
      {editando && <FormComision agencia={editando} onCerrar={() => setEditando(null)} />}
    </div>
  );
}

function FormComision({ agencia, onCerrar }: { agencia: Agencia; onCerrar: () => void }) {
  const [f, setF] = useState({ porcentaje: '', monto_por_guia: '', vigente_desde: hoy(), vigente_hasta: '' });
  const guardar = useGuardar(
    async () =>
      datos(
        api.POST('/admin/agencias/{sucursal}/comisiones', {
          params: { path: { sucursal: agencia.id } as never },
          body: {
            porcentaje: f.porcentaje === '' ? null : Number(f.porcentaje),
            monto_por_guia: f.monto_por_guia === '' ? null : Number(f.monto_por_guia),
            vigente_desde: f.vigente_desde,
            vigente_hasta: f.vigente_hasta || null,
          } as never,
        }),
      ),
    { invalidar: [['agencias']], exito: 'Comisión registrada.', alTerminar: onCerrar },
  );
  const e = guardar.errores;
  return (
    <Modal
      abierto
      titulo={`Comisión de ${agencia.nombre}`}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} disabled={f.porcentaje === '' && f.monto_por_guia === ''} onClick={() => guardar.mutate(undefined)}>
          Guardar comisión
        </Boton>
      }
    >
      <div className="space-y-4">
        <p className="text-sm text-tenue">La comisión vigente se cierra el día anterior a la nueva. Se puede combinar porcentaje y monto por guía.</p>
        <Grilla>
          <Campo
            etiqueta="Porcentaje de la venta"
            type="number"
            min={0}
            max={100}
            step="0.1"
            value={f.porcentaje}
            onChange={(ev) => setF({ ...f, porcentaje: ev.target.value })}
            error={e.porcentaje}
          />
          <Campo etiqueta="Monto por guía (Bs)" type="number" min={0} step="0.5" value={f.monto_por_guia} onChange={(ev) => setF({ ...f, monto_por_guia: ev.target.value })} error={e.monto_por_guia} />
          <Campo etiqueta="Vigente desde *" type="date" value={f.vigente_desde} onChange={(ev) => setF({ ...f, vigente_desde: ev.target.value })} error={e.vigente_desde} />
          <Campo etiqueta="Vigente hasta" type="date" value={f.vigente_hasta} onChange={(ev) => setF({ ...f, vigente_hasta: ev.target.value })} error={e.vigente_hasta} />
        </Grilla>
        {agencia.historial.length > 0 && (
          <div>
            <h3 className="mb-2 text-sm font-bold">Historial</h3>
            <ul className="space-y-1 text-sm">
              {agencia.historial.map((c) => (
                <li key={c.id} className="flex justify-between gap-2">
                  <span>{comisionTexto(c)}</span>
                  <span className="text-tenue">
                    {fecha(c.vigente_desde)} – {c.vigente_hasta ? fecha(c.vigente_hasta) : 'vigente'}
                  </span>
                </li>
              ))}
            </ul>
          </div>
        )}
      </div>
    </Modal>
  );
}

function RegistroEnOrigen() {
  const [mes, setMes] = useState(mesActual());
  const q = useQuery({
    queryKey: ['talonarios', 'indicador', mes],
    enabled: /^\d{4}-\d{2}$/.test(mes),
    queryFn: async () => (await datos(api.GET('/admin/talonarios/indicador', { params: { query: { mes } as never } }))).data as unknown as Indicador,
  });
  return (
    <Panel
      titulo="Registro en origen"
      subtitulo="Guías registradas en la sucursal de origen frente a bultos que llegaron sin guía, y por qué canal se registraron."
      accion={
        <div className="w-44">
          <Campo etiqueta="Mes" type="month" value={mes} onChange={(e) => setMes(e.target.value)} />
        </div>
      }
    >
      {q.isLoading || !q.data ? (
        <Cargando />
      ) : (
        <Tabla
          filas={q.data.sucursales}
          clave={(s) => s.sucursal_id}
          vacio="Sin guías registradas ese mes."
          columnas={[
            { titulo: 'Sucursal', celda: (s) => `${s.abreviatura} · ${s.nombre}` },
            { titulo: 'Guías', celda: (s) => entero(s.guias), className: 'text-right' },
            { titulo: 'App de mostrador', celda: (s) => entero(s.por_canal.mostrador_movil), className: 'text-right' },
            { titulo: 'Talonario', celda: (s) => entero(s.por_canal.talonario), className: 'text-right' },
            { titulo: 'Importación', celda: (s) => entero(s.por_canal.importacion), className: 'text-right' },
            { titulo: 'Otros', celda: (s) => entero(s.por_canal.otros), className: 'text-right' },
            { titulo: 'Sin guía', celda: (s) => entero(s.bultos_sin_guia), className: 'text-right' },
            {
              titulo: 'Registro en origen',
              celda: (s) =>
                s.registro_en_origen_pct == null ? (
                  '—'
                ) : (
                  <Insignia tono={s.registro_en_origen_pct >= 95 ? 'verde' : s.registro_en_origen_pct >= 80 ? 'amarillo' : 'rojo'}>{pct(s.registro_en_origen_pct)}</Insignia>
                ),
            },
          ]}
        />
      )}
    </Panel>
  );
}
