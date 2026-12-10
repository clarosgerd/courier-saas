import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, descargar } from '@/api/cliente';
import { ESTADOS_TRACKING, useServicios, useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { bs, entero, hoy, restarDias } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type Columna = { clave: string; titulo: string };
type Reporte = { clave: string; nombre: string; descripcion: string; columnas: Columna[]; filtros: string[] };
type Vista = { reporte: string; columnas: Columna[]; filas: Record<string, unknown>[]; hay_mas: boolean; resumen: Record<string, unknown> };
type Programado = {
  id: number;
  reporte: string;
  nombre: string | null;
  filtros: Record<string, string | number>;
  formato: 'xlsx' | 'pdf';
  frecuencia: 'DIARIA' | 'SEMANAL' | 'MENSUAL';
  dia: number | null;
  destinatarios: string[];
  activo: boolean;
  periodo_proximo_envio: { desde: string; hasta: string };
  ultimo_envio_en: string | null;
  ultimo_error: string | null;
};
type Filtros = Record<string, string>;

const MEDIOS = ['EFECTIVO', 'QR', 'TRANSFERENCIA', 'TARJETA', 'CUPON', 'SALDO_FAVOR'];
const CONCEPTOS = ['FLETE', 'COD', 'ABONO_CC', 'ALMACENAJE', 'VENTA_CUPON', 'DEVOLUCION', 'CAMBIO_ENTREGA'];
const DIAS_SEMANA = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
const FRECUENCIAS = [
  { valor: 'DIARIA', texto: 'Diaria (el día anterior)' },
  { valor: 'SEMANAL', texto: 'Semanal (la semana anterior)' },
  { valor: 'MENSUAL', texto: 'Mensual (el mes anterior)' },
];
const textoFrecuencia = (p: Programado) =>
  p.frecuencia === 'DIARIA' ? 'Todos los días' : p.frecuencia === 'SEMANAL' ? `Cada ${DIAS_SEMANA[(p.dia ?? 1) - 1]?.toLowerCase()}` : `El día ${p.dia} de cada mes`;
const sinVacios = (f: Filtros) => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));

function useCatalogoReportes() {
  return useQuery({
    queryKey: ['reportes', 'catalogo'],
    queryFn: async () => (await datos(api.GET('/admin/reportes'))).data as unknown as Reporte[],
    staleTime: 10 * 60_000,
  });
}

type Seccion = 'reportes' | 'programados';

/** ADM-17 Reportes: vista previa con filtros, exportar a Excel o PDF y envíos programados por correo. */
export function Reportes() {
  const [seccion, setSeccion] = useState<Seccion>('reportes');
  const [programar, setProgramar] = useState<Partial<Programado> | null>(null);
  return (
    <>
      <Encabezado titulo="Reportes" subtitulo="Elegí un reporte, ajustá los filtros y descargalo, o programalo para que llegue por correo." />
      <Pestanas
        pestanas={[
          { valor: 'reportes', texto: 'Reportes' },
          { valor: 'programados', texto: 'Envíos programados' },
        ]}
        actual={seccion}
        onCambiar={setSeccion}
      />
      <div className="mt-4">{seccion === 'reportes' ? <Explorador onProgramar={setProgramar} /> : <Programados onEditar={setProgramar} />}</div>
      {programar && (
        <EditorProgramado
          programado={programar}
          onCerrar={() => setProgramar(null)}
          onGuardado={() => {
            setProgramar(null);
            setSeccion('programados');
          }}
        />
      )}
    </>
  );
}

function Explorador({ onProgramar }: { onProgramar: (p: Partial<Programado>) => void }) {
  const avisar = useAviso();
  const catalogo = useCatalogoReportes();
  const [clave, setClave] = useState<string | null>(null);
  const [filtros, setFiltros] = useState<Filtros>(() => ({ desde: restarDias(hoy(), 29), hasta: hoy() }));
  const [bajando, setBajando] = useState<string | null>(null);
  const reporte = catalogo.data?.find((r) => r.clave === (clave ?? catalogo.data?.[0]?.clave));
  const query = reporte ? sinVacios(Object.fromEntries(Object.entries(filtros).filter(([k]) => reporte.filtros.includes(k)))) : {};
  const vista = useQuery({
    queryKey: ['reportes', reporte?.clave, query],
    enabled: !!reporte,
    queryFn: async () => (await datos(api.GET('/admin/reportes/{clave}', { params: { path: { clave: reporte!.clave } as never, query: query as never } }))).data as unknown as Vista,
  });

  const exportar = async (formato: 'xlsx' | 'pdf') => {
    if (!reporte) return;
    setBajando(formato);
    try {
      const qs = new URLSearchParams({ ...query, formato }).toString();
      await descargar(`/admin/reportes/${reporte.clave}/exportar?${qs}`, `${reporte.clave}-${filtros.desde}-${filtros.hasta}.${formato}`);
    } catch (e) {
      avisar((e as Error).message, 'peligro');
    } finally {
      setBajando(null);
    }
  };

  if (catalogo.isLoading || !catalogo.data) return <Cargando />;
  return (
    <div className="grid gap-4 lg:grid-cols-[260px_minmax(0,1fr)]">
      <nav className="space-y-1" aria-label="Reportes disponibles">
        {catalogo.data.map((r) => (
          <button
            key={r.clave}
            type="button"
            aria-current={r.clave === reporte?.clave}
            onClick={() => setClave(r.clave)}
            className={`block w-full rounded-marca px-3 py-2 text-left ${r.clave === reporte?.clave ? 'bg-marca/10 text-marca-texto' : 'hover:bg-superficie'}`}
          >
            <b className="block text-sm">{r.nombre}</b>
            <span className="text-xs text-tenue">{r.descripcion}</span>
          </button>
        ))}
      </nav>
      {reporte && (
        <div className="min-w-0 space-y-4">
          <Panel
            titulo={reporte.nombre}
            subtitulo={reporte.descripcion}
            accion={
              <div className="flex flex-wrap gap-2">
                <Boton variante="secundario" icono="table_view" cargando={bajando === 'xlsx'} onClick={() => exportar('xlsx')}>
                  Excel
                </Boton>
                <Boton variante="secundario" icono="picture_as_pdf" cargando={bajando === 'pdf'} onClick={() => exportar('pdf')}>
                  PDF
                </Boton>
                <Boton
                  variante="secundario"
                  icono="schedule_send"
                  onClick={() => {
                    const resto = Object.fromEntries(Object.entries(query).filter(([k]) => k !== 'desde' && k !== 'hasta'));
                    onProgramar({ reporte: reporte.clave, filtros: resto, frecuencia: 'SEMANAL', dia: 1, formato: 'xlsx', destinatarios: [], activo: true });
                  }}
                >
                  Programar
                </Boton>
              </div>
            }
          >
            <FiltrosReporte reporte={reporte} valor={filtros} onCambiar={setFiltros} />
          </Panel>
          {vista.isLoading ? (
            <Cargando />
          ) : vista.error ? (
            <Aviso>{(vista.error as Error).message}</Aviso>
          ) : (
            vista.data && (
              <>
                <Resumen resumen={vista.data.resumen} />
                <Panel titulo="Vista previa" subtitulo={vista.data.hay_mas ? 'Se muestran las primeras 100 filas; el Excel trae todas.' : `${entero(vista.data.filas.length)} fila(s).`}>
                  {vista.data.filas.length === 0 ? (
                    <Vacio icono="analytics" texto="No hay datos en este período." />
                  ) : (
                    <div className="overflow-x-auto">
                      <Tabla
                        filas={vista.data.filas}
                        clave={(f) => vista.data!.filas.indexOf(f)}
                        columnas={vista.data.columnas.map((c) => ({
                          titulo: c.titulo,
                          className: typeof vista.data!.filas[0]?.[c.clave] === 'number' ? 'text-right' : undefined,
                          celda: (f: Record<string, unknown>) => celda(f[c.clave], c.titulo),
                        }))}
                      />
                    </div>
                  )}
                </Panel>
              </>
            )
          )}
        </div>
      )}
    </div>
  );
}

/** Un valor de la vista previa: los importes en Bs, los números con separador de miles. */
function celda(v: unknown, titulo: string) {
  if (v == null || v === '') return '—';
  if (typeof v === 'number') return titulo.includes('(Bs)') ? bs(v) : titulo.includes('%') ? `${v} %` : entero(v);
  if (typeof v === 'boolean') return v ? 'Sí' : 'No';
  return String(v);
}

const etiquetaResumen = (k: string) => k.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());

/** El resumen del reporte: los números sueltos como cifras, y las listas como tablas chicas. */
function Resumen({ resumen }: { resumen: Record<string, unknown> }) {
  const cifras = Object.entries(resumen).filter(([, v]) => typeof v === 'number' || typeof v === 'string');
  const listas = Object.entries(resumen).filter(([, v]) => Array.isArray(v) && v.length > 0) as [string, Record<string, unknown>[]][];
  if (!cifras.length && !listas.length) return null;
  return (
    <div className="space-y-3">
      {cifras.length > 0 && (
        <div className="flex flex-wrap gap-3" data-testid="resumen">
          {cifras.map(([k, v]) => (
            <div key={k} className="rounded-marca border border-borde bg-superficie px-4 py-2">
              <span className="block text-xs text-tenue">{etiquetaResumen(k)}</span>
              <b className="text-lg">{typeof v === 'number' ? (/total|importe|monto/.test(k) ? bs(v) : /pct|porcentaje/.test(k) ? `${v} %` : entero(v)) : String(v)}</b>
            </div>
          ))}
        </div>
      )}
      {listas.map(([k, filas]) => (
        <Panel key={k} titulo={etiquetaResumen(k)}>
          <Tabla
            filas={filas}
            clave={(f) => filas.indexOf(f)}
            columnas={Object.keys(filas[0]).map((c) => ({
              titulo: etiquetaResumen(c),
              celda: (f: Record<string, unknown>) => (typeof f[c] === 'number' && /total|importe|monto/.test(c) ? bs(f[c] as number) : celda(f[c], c)),
            }))}
          />
        </Panel>
      ))}
    </div>
  );
}

/** Los filtros que admite el reporte (ver `filtros` en el catálogo); los catálogos se piden si hay permiso. */
function FiltrosReporte({ reporte, valor, onCambiar, sinFechas }: { reporte: Reporte; valor: Filtros; onCambiar: (f: Filtros) => void; sinFechas?: boolean }) {
  const { perfil, puede } = useSesion();
  const usa = (k: string) => reporte.filtros.includes(k);
  const propias = (perfil as unknown as { sucursales?: { id: number; abreviatura: string | null; nombre: string }[] } | null)?.sucursales ?? [];
  const verSucursales = usa('sucursal_id') && (propias.length > 0 || puede('empresa.configurar'));
  const sucursales = useSucursales(verSucursales && !propias.length);
  const servicios = useServicios(usa('servicio_id') && puede('tarifa.editar'));
  const [buscar, setBuscar] = useState('');
  const clientes = useQuery({
    queryKey: ['clientes', 'buscar', buscar],
    enabled: usa('cliente_id') && puede('cliente.gestionar') && buscar.trim().length >= 2,
    queryFn: async () => (await datos(api.GET('/admin/clientes', { params: { query: { q: buscar.trim() } as never } }))).data as unknown as { id: number; codigo: string; nombre: string }[],
  });
  const cambiar = (k: string, v: string) => onCambiar({ ...valor, [k]: v });
  const opcionesSucursal = propias.length ? propias.map((s) => ({ valor: s.id, texto: s.abreviatura ?? s.nombre })) : (sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }));

  return (
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      {!sinFechas && (
        <>
          <Campo etiqueta="Desde" type="date" value={valor.desde ?? ''} onChange={(e) => cambiar('desde', e.target.value)} />
          <Campo etiqueta="Hasta" type="date" value={valor.hasta ?? ''} onChange={(e) => cambiar('hasta', e.target.value)} />
        </>
      )}
      {verSucursales && <Selector etiqueta="Sucursal" vacio={propias.length === 1 ? undefined : 'Todas'} opciones={opcionesSucursal} value={valor.sucursal_id ?? ''} onChange={(e) => cambiar('sucursal_id', e.target.value)} />}
      {usa('servicio_id') && servicios.data && (
        <Selector etiqueta="Servicio" vacio="Todos" opciones={servicios.data.map((s) => ({ valor: s.id, texto: s.nombre }))} value={valor.servicio_id ?? ''} onChange={(e) => cambiar('servicio_id', e.target.value)} />
      )}
      {usa('cliente_id') && puede('cliente.gestionar') && (
        <div className="space-y-1">
          <Campo etiqueta="Cliente" placeholder="Buscar por nombre o código" value={buscar} onChange={(e) => setBuscar(e.target.value)} />
          {!!clientes.data?.length && (
            <Selector
              etiqueta="Elegí el cliente"
              vacio="Todos"
              opciones={clientes.data.map((c) => ({ valor: c.id, texto: `${c.codigo} · ${c.nombre}` }))}
              value={valor.cliente_id ?? ''}
              onChange={(e) => cambiar('cliente_id', e.target.value)}
            />
          )}
          {valor.cliente_id && (
            <button type="button" className="inline-flex items-center gap-1 text-xs text-tenue hover:text-tinta" onClick={() => cambiar('cliente_id', '')}>
              <Icono nombre="close" className="text-sm" /> Quitar filtro de cliente
            </button>
          )}
        </div>
      )}
      {usa('estado') && (
        <Selector etiqueta="Estado" vacio="Todos" opciones={ESTADOS_TRACKING.map((e) => ({ valor: e.codigo, texto: e.nombre }))} value={valor.estado ?? ''} onChange={(e) => cambiar('estado', e.target.value)} />
      )}
      {usa('medio') && <Selector etiqueta="Medio" vacio="Todos" opciones={MEDIOS.map((m) => ({ valor: m, texto: m.replace('_', ' ').toLowerCase() }))} value={valor.medio ?? ''} onChange={(e) => cambiar('medio', e.target.value)} />}
      {usa('concepto') && (
        <Selector etiqueta="Concepto" vacio="Todos" opciones={CONCEPTOS.map((c) => ({ valor: c, texto: c.replace('_', ' ').toLowerCase() }))} value={valor.concepto ?? ''} onChange={(e) => cambiar('concepto', e.target.value)} />
      )}
    </div>
  );
}

function Programados({ onEditar }: { onEditar: (p: Programado) => void }) {
  const lista = useQuery({
    queryKey: ['reportes', 'programados'],
    queryFn: async () => (await datos(api.GET('/admin/reportes/programados'))).data as unknown as Programado[],
  });
  const enviar = useGuardar(async (p: Programado) => datos(api.POST('/admin/reportes/programados/{programado}/enviar', { params: { path: { programado: p.id } as never } })), {
    invalidar: [['reportes', 'programados']],
    exito: 'Reporte enviado por correo.',
  });
  const [borrando, setBorrando] = useState<Programado | null>(null);
  const borrar = useGuardar(async (p: Programado) => datos(api.DELETE('/admin/reportes/programados/{programado}', { params: { path: { programado: p.id } as never } })), {
    invalidar: [['reportes', 'programados']],
    exito: 'Envío programado eliminado.',
    alTerminar: () => setBorrando(null),
  });

  if (lista.isLoading) return <Cargando />;
  return (
    <Panel titulo="Envíos programados" subtitulo="Llegan por correo con el período que corresponde a su frecuencia.">
      <Tabla
        filas={lista.data ?? []}
        clave={(p) => p.id}
        onFila={onEditar}
        vacio="No hay envíos programados. Programá uno desde un reporte."
        columnas={[
          {
            titulo: 'Reporte',
            celda: (p) => (
              <div>
                <b>{p.nombre ?? p.reporte}</b>
                <div className="text-xs text-tenue">{p.formato === 'pdf' ? 'PDF' : 'Excel'}</div>
              </div>
            ),
          },
          { titulo: 'Frecuencia', celda: (p) => textoFrecuencia(p) },
          { titulo: 'Para', celda: (p) => <span className="text-xs">{p.destinatarios.join(', ')}</span> },
          {
            titulo: 'Último envío',
            celda: (p) =>
              p.ultimo_error ? (
                <span className="text-xs text-peligro">{p.ultimo_error}</span>
              ) : p.ultimo_envio_en ? (
                `${p.ultimo_envio_en.slice(8, 10)}/${p.ultimo_envio_en.slice(5, 7)} ${p.ultimo_envio_en.slice(11, 16)}`
              ) : (
                <span className="text-tenue">Nunca</span>
              ),
          },
          { titulo: 'Estado', celda: (p) => (p.activo ? <Insignia tono="verde">Activo</Insignia> : <Insignia>Pausado</Insignia>) },
          {
            titulo: '',
            celda: (p) => (
              <div className="flex justify-end gap-1" onClick={(e) => e.stopPropagation()}>
                <Boton variante="fantasma" icono="send" cargando={enviar.isPending && enviar.variables?.id === p.id} onClick={() => enviar.mutate(p)}>
                  Enviar ahora
                </Boton>
                <Boton variante="fantasma" icono="delete" aria-label={`Eliminar ${p.nombre ?? p.reporte}`} onClick={() => setBorrando(p)} />
              </div>
            ),
          },
        ]}
      />
      {borrando && (
        <Modal
          abierto
          titulo="Eliminar envío programado"
          onCerrar={() => setBorrando(null)}
          pie={
            <Boton variante="peligro" icono="delete" cargando={borrar.isPending} onClick={() => borrar.mutate(borrando)}>
              Eliminar
            </Boton>
          }
        >
          <p className="text-sm">
            Deja de enviarse «{borrando.nombre ?? borrando.reporte}» a {borrando.destinatarios.join(', ')}.
          </p>
        </Modal>
      )}
    </Panel>
  );
}

function EditorProgramado({ programado, onCerrar, onGuardado }: { programado: Partial<Programado>; onCerrar: () => void; onGuardado: () => void }) {
  const catalogo = useCatalogoReportes();
  const [f, setF] = useState({
    reporte: programado.reporte ?? '',
    frecuencia: programado.frecuencia ?? 'SEMANAL',
    dia: String(programado.dia ?? 1),
    formato: programado.formato ?? 'xlsx',
    destinatarios: (programado.destinatarios ?? []).join(', '),
    activo: programado.activo ?? true,
  });
  const [filtros, setFiltros] = useState<Filtros>(() => Object.fromEntries(Object.entries(programado.filtros ?? {}).map(([k, v]) => [k, String(v)])));
  const reporte = catalogo.data?.find((r) => r.clave === (f.reporte || catalogo.data?.[0]?.clave));
  const g = useGuardar(
    async () => {
      const body = {
        reporte: reporte?.clave,
        frecuencia: f.frecuencia,
        dia: f.frecuencia === 'DIARIA' ? null : Number(f.dia),
        formato: f.formato,
        destinatarios: f.destinatarios
          .split(/[,;\s]+/)
          .map((d) => d.trim())
          .filter(Boolean),
        activo: f.activo,
        filtros: sinVacios(filtros),
      };
      return programado.id
        ? datos(api.PATCH('/admin/reportes/programados/{programado}', { params: { path: { programado: programado.id } as never }, body: body as never }))
        : datos(api.POST('/admin/reportes/programados', { body: body as never }));
    },
    { invalidar: [['reportes', 'programados']], exito: programado.id ? 'Envío programado guardado.' : 'Envío programado creado.', alTerminar: onGuardado },
  );
  const errorDestinatarios = g.errores.destinatarios ?? Object.entries(g.errores).find(([k]) => k.startsWith('destinatarios.'))?.[1];

  return (
    <Modal
      abierto
      lateral
      titulo={programado.id ? 'Envío programado' : 'Programar envío'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="schedule_send" cargando={g.isPending} disabled={!f.destinatarios.trim()} onClick={() => g.mutate(undefined)}>
          {programado.id ? 'Guardar' : 'Programar'}
        </Boton>
      }
    >
      {!catalogo.data ? (
        <Cargando />
      ) : (
        <div className="space-y-4">
          <Selector
            etiqueta="Reporte *"
            opciones={catalogo.data.map((r) => ({ valor: r.clave, texto: r.nombre }))}
            value={reporte?.clave ?? ''}
            onChange={(e) => {
              setF({ ...f, reporte: e.target.value });
              setFiltros({});
            }}
            error={g.errores.reporte}
          />
          <Grilla>
            <Selector etiqueta="Frecuencia *" opciones={FRECUENCIAS} value={f.frecuencia} onChange={(e) => setF({ ...f, frecuencia: e.target.value as Programado['frecuencia'] })} error={g.errores.frecuencia} />
            {f.frecuencia === 'SEMANAL' && (
              <Selector etiqueta="Día *" opciones={DIAS_SEMANA.map((d, i) => ({ valor: i + 1, texto: d }))} value={f.dia} onChange={(e) => setF({ ...f, dia: e.target.value })} error={g.errores.dia} />
            )}
            {f.frecuencia === 'MENSUAL' && (
              <Selector etiqueta="Día del mes *" opciones={Array.from({ length: 28 }, (_, i) => ({ valor: i + 1, texto: String(i + 1) }))} value={f.dia} onChange={(e) => setF({ ...f, dia: e.target.value })} error={g.errores.dia} />
            )}
          </Grilla>
          <Selector
            etiqueta="Formato"
            opciones={[
              { valor: 'xlsx', texto: 'Excel' },
              { valor: 'pdf', texto: 'PDF' },
            ]}
            value={f.formato}
            onChange={(e) => setF({ ...f, formato: e.target.value as Programado['formato'] })}
          />
          <AreaTexto etiqueta="Destinatarios *" placeholder="gerencia@empresa.com, ventas@empresa.com" value={f.destinatarios} onChange={(e) => setF({ ...f, destinatarios: e.target.value })} error={errorDestinatarios} rows={2} />
          {reporte && reporte.filtros.some((k) => k !== 'desde' && k !== 'hasta') && (
            <div className="space-y-2">
              <b className="text-sm">Filtros</b>
              <FiltrosReporte reporte={reporte} valor={filtros} onCambiar={setFiltros} sinFechas />
            </div>
          )}
          {programado.periodo_proximo_envio && (
            <p className="text-xs text-tenue">
              Si se enviara hoy, cubriría del {programado.periodo_proximo_envio.desde} al {programado.periodo_proximo_envio.hasta}.
            </p>
          )}
          <Interruptor etiqueta="Activo" ayuda="Pausado no se envía." checked={f.activo} onChange={(v) => setF({ ...f, activo: v })} />
        </div>
      )}
    </Modal>
  );
}
