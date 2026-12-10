import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { ESTADOS_TRACKING, useRoles, useUsuariosActivos } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { entero } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type Parametros = { horas?: number; estados?: string[]; umbral_pct?: number };
export type TipoRegla = { codigo: string; descripcion: string; evaluable: boolean; parametros: Parametros };
type Regla = {
  id: number;
  codigo: string;
  tipo: string;
  descripcion: string;
  parametros: Parametros;
  condicion_texto: string;
  evaluable: boolean;
  severidad: 'BAJA' | 'MEDIA' | 'ALTA';
  rol_notificar: string | null;
  responsable: { id: number; nombre: string } | null;
  activa: boolean;
  excepciones_abiertas: number;
};
type Lista = { data: Regla[]; tipos: TipoRegla[] };
type Sla = {
  umbral_riesgo_pct: number | null;
  servicios: { id: number; codigo: string; nombre: string; horas_compromiso: number | null; activo: boolean; alertar_a_las_horas: number | null }[];
  excepciones_abiertas: number;
};
type Evaluacion = { nuevas: number; escaladas: number; cerradas: number };

export const SEVERIDADES = [
  { valor: 'ALTA', texto: 'Alta' },
  { valor: 'MEDIA', texto: 'Media' },
  { valor: 'BAJA', texto: 'Baja' },
];
export const TONO_SEVERIDAD = { ALTA: 'rojo', MEDIA: 'amarillo', BAJA: 'gris' } as const;
export const Severidad = ({ s }: { s: Regla['severidad'] }) => <Insignia tono={TONO_SEVERIDAD[s]}>{SEVERIDADES.find((x) => x.valor === s)?.texto ?? s}</Insignia>;

export function useReglas() {
  return useQuery({
    queryKey: ['reglas-excepcion'],
    queryFn: async () => (await datos(api.GET('/admin/reglas-excepcion'))) as unknown as Lista,
  });
}

type Seccion = 'reglas' | 'sla';

/** ADM-16 Reglas de excepción y SLA: qué se detecta como excepción, con qué severidad y a quién se avisa. */
export function Reglas() {
  const [seccion, setSeccion] = useState<Seccion>('reglas');
  return (
    <>
      <Encabezado titulo="Excepciones y SLA" subtitulo="Las reglas se evalúan cada 15 minutos; lo que detectan va a la bandeja de excepciones." />
      <Pestanas
        pestanas={[
          { valor: 'reglas', texto: 'Reglas' },
          { valor: 'sla', texto: 'SLA por servicio' },
        ]}
        actual={seccion}
        onCambiar={setSeccion}
      />
      <div className="mt-4">{seccion === 'reglas' ? <ListaReglas /> : <SlaServicios />}</div>
    </>
  );
}

function ListaReglas() {
  const lista = useReglas();
  const [editando, setEditando] = useState<Regla | 'nueva' | null>(null);
  const [evaluacion, setEvaluacion] = useState<Evaluacion | null>(null);
  const predeterminadas = useGuardar(async () => ((await datos(api.POST('/admin/reglas-excepcion/predeterminadas'))) as unknown as { data: { creadas: number } }).data, {
    invalidar: [['reglas-excepcion']],
    exito: (r) => (r.creadas ? `Se cargaron ${r.creadas} reglas.` : 'Ya estaban todas las reglas predeterminadas.'),
  });
  const evaluar = useGuardar(async () => (await datos(api.POST('/admin/reglas-excepcion/evaluar'))).data as unknown as Evaluacion, {
    invalidar: [['reglas-excepcion'], ['excepciones']],
    alTerminar: setEvaluacion,
  });
  if (lista.isLoading || !lista.data) return <Cargando />;
  const reglas = lista.data.data;
  return (
    <div className="space-y-4">
      {evaluacion && (
        <Aviso tono="info">
          Evaluación hecha: {entero(evaluacion.nuevas)} nuevas, {entero(evaluacion.escaladas)} escaladas y {entero(evaluacion.cerradas)} cerradas solas.
        </Aviso>
      )}
      <Panel
        titulo="Reglas"
        accion={
          <div className="flex flex-wrap gap-2">
            <Boton variante="secundario" icono="playlist_add" cargando={predeterminadas.isPending} onClick={() => predeterminadas.mutate(undefined)}>
              Cargar predeterminadas
            </Boton>
            <Boton variante="secundario" icono="play_arrow" cargando={evaluar.isPending} disabled={!reglas.some((r) => r.activa)} onClick={() => evaluar.mutate(undefined)}>
              Evaluar ahora
            </Boton>
            <Boton icono="add" onClick={() => setEditando('nueva')}>
              Nueva regla
            </Boton>
          </div>
        }
      >
        <Tabla
          filas={reglas}
          clave={(r) => r.id}
          onFila={setEditando}
          vacio="No hay reglas. Cargá las predeterminadas para empezar."
          columnas={[
            {
              titulo: 'Regla',
              celda: (r) => (
                <div>
                  <b className="font-mono text-xs">{r.codigo}</b> {r.descripcion}
                  <div className="text-xs text-tenue">{r.condicion_texto}</div>
                </div>
              ),
            },
            { titulo: 'Severidad', celda: (r) => <Severidad s={r.severidad} /> },
            { titulo: 'Avisa a', celda: (r) => r.rol_notificar ?? '—' },
            { titulo: 'Responsable', celda: (r) => r.responsable?.nombre ?? '—' },
            { titulo: 'Abiertas', className: 'text-right', celda: (r) => (r.excepciones_abiertas ? <b>{entero(r.excepciones_abiertas)}</b> : '0') },
            { titulo: 'Estado', celda: (r) => (r.activa ? <Insignia tono="verde">Activa</Insignia> : <Insignia>Inactiva</Insignia>) },
          ]}
        />
      </Panel>
      {editando && <EditorRegla regla={editando === 'nueva' ? null : editando} tipos={lista.data.tipos} onCerrar={() => setEditando(null)} />}
    </div>
  );
}

function EditorRegla({ regla, tipos, onCerrar }: { regla: Regla | null; tipos: TipoRegla[]; onCerrar: () => void }) {
  const { puede } = useSesion();
  const roles = useRoles(puede('usuario.gestionar'));
  const usuarios = useUsuariosActivos(puede('usuario.gestionar'));
  const [f, setF] = useState({
    codigo: regla?.codigo ?? '',
    tipo: regla?.tipo ?? tipos[0]?.codigo ?? '',
    descripcion: regla?.descripcion ?? '',
    severidad: regla?.severidad ?? 'MEDIA',
    rol_notificar: regla?.rol_notificar ?? '',
    responsable_id: regla?.responsable ? String(regla.responsable.id) : '',
    activa: regla?.activa ?? true,
  });
  const tipo = tipos.find((t) => t.codigo === f.tipo);
  const defectos = tipo?.parametros ?? {};
  const [param, setParam] = useState<Parametros>(() => ({ ...defectos, ...(regla?.parametros ?? {}) }));
  const usa = (k: keyof Parametros) => k in defectos;

  const cambiarTipo = (codigo: string) => {
    setF({ ...f, tipo: codigo });
    setParam({ ...(tipos.find((t) => t.codigo === codigo)?.parametros ?? {}) });
  };
  const alternarEstado = (codigo: string) => {
    const actuales = param.estados ?? [];
    setParam({ ...param, estados: actuales.includes(codigo) ? actuales.filter((e) => e !== codigo) : [...actuales, codigo] });
  };

  const g = useGuardar(
    async () => {
      const body = {
        ...f,
        rol_notificar: f.rol_notificar || null,
        responsable_id: f.responsable_id ? Number(f.responsable_id) : null,
        parametros: Object.fromEntries(Object.entries(param).filter(([k]) => usa(k as keyof Parametros))),
      };
      return regla
        ? datos(api.PATCH('/admin/reglas-excepcion/{regla}', { params: { path: { regla: regla.id } as never }, body: body as never }))
        : datos(api.POST('/admin/reglas-excepcion', { body: body as never }));
    },
    { invalidar: [['reglas-excepcion']], exito: regla ? 'Regla guardada.' : 'Regla creada.', alTerminar: onCerrar },
  );

  return (
    <Modal
      abierto
      lateral
      titulo={regla ? `Regla ${regla.codigo}` : 'Nueva regla'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {regla ? 'Guardar regla' : 'Crear regla'}
        </Boton>
      }
    >
      <div className="space-y-4">
        <Grilla>
          <Campo etiqueta="Código *" value={f.codigo} onChange={(e) => setF({ ...f, codigo: e.target.value.toUpperCase() })} error={g.errores.codigo} placeholder="SIN-LECT-12" />
          <Selector etiqueta="Severidad *" opciones={SEVERIDADES} value={f.severidad} onChange={(e) => setF({ ...f, severidad: e.target.value as Regla['severidad'] })} />
        </Grilla>
        <Selector etiqueta="Tipo *" opciones={tipos.map((t) => ({ valor: t.codigo, texto: t.descripcion }))} value={f.tipo} onChange={(e) => cambiarTipo(e.target.value)} error={g.errores.tipo} />
        {tipo && !tipo.evaluable && <Aviso tono="info">Este tipo no lo detecta el motor automático: se registra a mano en la bandeja.</Aviso>}
        <Campo etiqueta="Descripción *" value={f.descripcion} onChange={(e) => setF({ ...f, descripcion: e.target.value })} error={g.errores.descripcion} />

        {(usa('horas') || usa('umbral_pct') || usa('estados')) && (
          <div className="space-y-3 rounded-marca bg-fondo p-3">
            <b className="text-sm">Condición</b>
            {g.errores.parametros && <Aviso>{g.errores.parametros}</Aviso>}
            {usa('horas') && (
              <Campo etiqueta="Horas" type="number" min={1} max={720} value={param.horas ?? ''} onChange={(e) => setParam({ ...param, horas: Number(e.target.value) })} error={g.errores['parametros.horas']} />
            )}
            {usa('umbral_pct') && (
              <Campo
                etiqueta="Alertar al % del plazo"
                type="number"
                min={1}
                max={100}
                value={param.umbral_pct ?? ''}
                onChange={(e) => setParam({ ...param, umbral_pct: Number(e.target.value) })}
                error={g.errores['parametros.umbral_pct']}
              />
            )}
            {usa('estados') && (
              <fieldset className="space-y-1">
                <legend className="text-sm font-medium">En estos estados</legend>
                <div className="grid grid-cols-2 gap-1 sm:grid-cols-3">
                  {ESTADOS_TRACKING.map((e) => (
                    <label key={e.codigo} className="flex items-center gap-2 text-sm">
                      <input type="checkbox" checked={(param.estados ?? []).includes(e.codigo)} onChange={() => alternarEstado(e.codigo)} />
                      <span>
                        <span className="font-mono text-xs">{e.codigo}</span> {e.nombre}
                      </span>
                    </label>
                  ))}
                </div>
                {g.errores['parametros.estados'] && <span className="text-xs text-peligro">{g.errores['parametros.estados']}</span>}
              </fieldset>
            )}
          </div>
        )}

        <Grilla>
          {roles.data ? (
            <Selector
              etiqueta="Avisar por correo al rol"
              vacio="No avisar"
              opciones={roles.data.filter((r) => !['cliente', 'merchant'].includes(r.codigo)).map((r) => ({ valor: r.codigo, texto: r.nombre }))}
              value={f.rol_notificar}
              onChange={(e) => setF({ ...f, rol_notificar: e.target.value })}
              error={g.errores.rol_notificar}
            />
          ) : (
            <Campo etiqueta="Avisar por correo al rol" value={f.rol_notificar} onChange={(e) => setF({ ...f, rol_notificar: e.target.value })} error={g.errores.rol_notificar} placeholder="despachador" />
          )}
          {usuarios.data && (
            <Selector
              etiqueta="Responsable por defecto"
              vacio="Sin responsable"
              opciones={usuarios.data.map((u) => ({ valor: u.id, texto: u.name }))}
              value={f.responsable_id}
              onChange={(e) => setF({ ...f, responsable_id: e.target.value })}
              error={g.errores.responsable_id}
            />
          )}
        </Grilla>
        <Interruptor etiqueta="Activa" checked={f.activa} onChange={(v) => setF({ ...f, activa: v })} />
      </div>
    </Modal>
  );
}

function SlaServicios() {
  const sla = useQuery({
    queryKey: ['sla'],
    queryFn: async () => (await datos(api.GET('/admin/sla'))).data as unknown as Sla,
  });
  if (sla.isLoading || !sla.data) return <Cargando />;
  const d = sla.data;
  return (
    <div className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <Kpi icono="timer" etiqueta="Alerta de riesgo" valor={d.umbral_riesgo_pct ? `Al ${d.umbral_riesgo_pct} % del plazo` : 'Sin regla activa'} detalle="Regla de riesgo de SLA" tono="naranja" />
        <Kpi icono="report" etiqueta="Excepciones abiertas" valor={entero(d.excepciones_abiertas)} tono="rojo" />
      </div>
      {!d.umbral_riesgo_pct && <Aviso tono="alerta">No hay una regla de riesgo de SLA activa: los envíos no avisan antes de vencer. Creala en la pestaña Reglas.</Aviso>}
      <Panel titulo="Plazo comprometido por servicio" subtitulo="Las horas se configuran en cada servicio (Comercial → Servicios).">
        <Tabla
          filas={d.servicios}
          clave={(s) => s.id}
          columnas={[
            {
              titulo: 'Servicio',
              celda: (s) => (
                <span>
                  <b>{s.nombre}</b> <span className="font-mono text-xs text-tenue">{s.codigo}</span>
                </span>
              ),
            },
            { titulo: 'Plazo', className: 'text-right', celda: (s) => (s.horas_compromiso ? `${s.horas_compromiso} h` : 'Sin plazo') },
            { titulo: 'Alerta a las', className: 'text-right', celda: (s) => (s.alertar_a_las_horas ? `${s.alertar_a_las_horas} h` : '—') },
            { titulo: 'Estado', celda: (s) => (s.activo ? <Insignia tono="verde">Activo</Insignia> : <Insignia>Inactivo</Insignia>) },
          ]}
        />
      </Panel>
    </div>
  );
}
