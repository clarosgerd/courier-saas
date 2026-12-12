import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, diaCorto, fechaHora } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Paginador } from '@comun/ui/Paginador';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { ESTADO_FACTURA } from '../cuentas/CuentasCorrientes';
import type { Talonario } from './TalonariosCafc';

type Factura = {
  id: number;
  tipo: 'INDIVIDUAL' | 'AGRUPADA' | 'NOTA_DEBITO' | 'NOTA_CREDITO';
  guias: (string | number)[];
  cliente: { id: number; codigo: string | null; nombre: string } | null;
  sucursal: { id: number; abreviatura: string } | null;
  nit_ci: string | null;
  razon_social: string | null;
  importe: number;
  estado: keyof typeof ESTADO_FACTURA;
  numero: string | null;
  cuf: string | null;
  tiene_pdf: boolean;
  intentos: number;
  ultimo_error: string | null;
  error_tipo: 'CONEXION' | 'CONFIGURACION' | 'RECHAZO' | 'INTERNO' | null;
  emitida_en: string | null;
  anulada_en: string | null;
  motivo_anulacion: string | null;
  codigo_motivo_anulacion: number | null;
  con_excepcion: boolean;
  nit_invalido: boolean;
  contingencia: { cafc: string; numero: number; fecha: string | null } | null;
  fecha: string | null;
};
type Motivo = { codigo: number; descripcion: string };
type ResultadoNit = { estado: 'VALIDO' | 'INVALIDO' | 'NO_DISPONIBLE'; mensaje: string };
const TONO_NIT = { VALIDO: 'exito', INVALIDO: 'peligro', NO_DISPONIBLE: 'info' } as const;
type DatosComprador = { nit_ci: string; razon_social: string; tipo_documento: string; complemento: string; correo: string };
type FichaDatos = Factura & {
  url_pdf: string | null;
  url_xml: string | null;
  erp_respuesta: unknown;
  tipo_documento: string | null;
  complemento: string | null;
  correo: string | null;
  medio_pago: string | null;
  id_transaccion: string;
  detalle: { nro: number; concepto: string; descripcion: string; cantidad: number; precio_unitario: number; subtotal: number }[];
  faltantes_sin: string[];
  llamadas: { operacion: string; ok: boolean; http_status: number | null; codigo: string | null; descripcion: string | null; ms: number; fecha: string | null }[];
};
const TIPOS_DOCUMENTO = [
  { valor: 'CI', texto: 'Cédula de identidad' },
  { valor: 'NIT', texto: 'NIT' },
  { valor: 'PAS', texto: 'Pasaporte' },
  { valor: 'CEX', texto: 'Cédula de extranjero' },
  { valor: 'OD', texto: 'Otro documento' },
];
type Meta = {
  current_page: number;
  last_page: number;
  total: number;
  facturador: string;
  en_cola: number;
  con_error: number;
  rechazadas: number;
  erp_con_problemas: boolean;
  sin_fuera_de_linea: boolean;
  sin_estado: { mensaje: string; desde: string; consultado_en: string } | null;
};
/** Ahora en La Paz, como valor de un campo datetime-local (sin zona = hora de La Paz). */
const ahoraLaPaz = () => new Date().toLocaleString('sv-SE', { timeZone: 'America/La_Paz' }).slice(0, 16).replace(' ', 'T');
const TIPO: Record<string, string> = { INDIVIDUAL: 'Por envío', AGRUPADA: 'Corte mensual', NOTA_DEBITO: 'Nota de débito', NOTA_CREDITO: 'Nota de crédito' };

/** ADM-13 Facturación ERPbo: seguimiento de las facturas electrónicas (cola, rechazos, anulación). */
export function Facturas() {
  const sucursales = useSucursales();
  const [filtro, setFiltro] = useState({ q: '', estado: '', sucursal_id: '', desde: '', hasta: '' });
  const [page, setPage] = useState(1);
  const [abierta, setAbierta] = useState<number | null>(null);
  const q = useQuery({
    queryKey: ['facturas', { ...filtro, page }],
    placeholderData: keepPreviousData,
    queryFn: async () => {
      const query = { ...Object.fromEntries(Object.entries(filtro).filter(([, v]) => v)), page };
      return (await datos(api.GET('/facturas', { params: { query: query as never } }))) as unknown as { data: Factura[]; meta: Meta };
    },
  });
  const set = (k: keyof typeof filtro) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
    setFiltro({ ...filtro, [k]: e.target.value });
    setPage(1);
  };
  const m = q.data?.meta;

  return (
    <>
      <Encabezado titulo="Facturación ERPbo" subtitulo={`Facturas electrónicas que se generan al cobrar y se envían en cola${m ? ` a ${m.facturador}` : ''}.`} />
      {m?.sin_fuera_de_linea && m.sin_estado ? (
        <div className="mb-5">
          <Aviso tono="alerta">
            No se puede facturar en línea desde {fechaHora(m.sin_estado.desde)}: {m.sin_estado.mensaje} Las facturas quedan en cola y se envían solas cuando vuelva. Si entregaste facturas manuales,
            registralas en cada factura pendiente con «Factura manual (CAFC)».
          </Aviso>
        </div>
      ) : (
        m?.erp_con_problemas && (
          <div className="mb-5">
            <Aviso tono="alerta">ERPbo no está respondiendo. Las facturas se encolan y se van a enviar solas cuando vuelva.</Aviso>
          </div>
        )
      )}
      {m && (
        <div className="mb-5 grid gap-4 sm:grid-cols-3">
          <Kpi icono="schedule_send" etiqueta="En cola" valor={String(m.en_cola)} />
          <Kpi icono="sync_problem" etiqueta="Con error de envío" valor={String(m.con_error)} tono={m.con_error ? 'naranja' : 'verde'} />
          <Kpi icono="block" etiqueta="Rechazadas" valor={String(m.rechazadas)} tono={m.rechazadas ? 'rojo' : 'verde'} detalle={m.rechazadas ? 'Corregí el NIT y reintentá' : undefined} />
        </div>
      )}
      <Panel>
        <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_10rem_9rem_10rem_10rem]">
          <Campo etiqueta="Buscar" placeholder="NIT, razón social o número" value={filtro.q} onChange={set('q')} />
          <Selector etiqueta="Estado" value={filtro.estado} vacio="Todos" onChange={set('estado')} opciones={Object.entries(ESTADO_FACTURA).map(([valor, [, texto]]) => ({ valor, texto }))} />
          <Selector etiqueta="Sucursal" value={filtro.sucursal_id} vacio="Todas" onChange={set('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: s.abreviatura }))} />
          <Campo etiqueta="Desde" type="date" value={filtro.desde} onChange={set('desde')} />
          <Campo etiqueta="Hasta" type="date" value={filtro.hasta} onChange={set('hasta')} />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <>
            <Tabla
              filas={q.data.data}
              clave={(f) => f.id}
              onFila={(f) => setAbierta(f.id)}
              vacio="No hay facturas con esos filtros."
              columnas={[
                {
                  titulo: 'Factura',
                  celda: (f) => (
                    <div>
                      <b>{f.numero ?? `#${f.id}`}</b>
                      <small className="block text-tenue">{[TIPO[f.tipo], f.fecha && diaCorto(f.fecha), f.sucursal?.abreviatura].filter(Boolean).join(' · ')}</small>
                    </div>
                  ),
                },
                {
                  titulo: 'Cliente',
                  celda: (f) => (
                    <div>
                      {f.razon_social ?? '—'}
                      <small className="block text-tenue">NIT/CI {f.nit_ci ?? '—'}</small>
                    </div>
                  ),
                },
                { titulo: 'Guías', celda: (f) => <span className="text-sm">{f.guias.length > 2 ? `${f.guias.slice(0, 2).join(', ')} +${f.guias.length - 2}` : f.guias.join(', ') || '—'}</span> },
                { titulo: 'Importe', className: 'text-right', celda: (f) => bs(f.importe) },
                {
                  titulo: 'Estado',
                  celda: (f) => (
                    <div className="flex flex-wrap items-center gap-1" title={f.ultimo_error ?? undefined}>
                      <Insignia tono={ESTADO_FACTURA[f.estado]?.[0] ?? 'gris'}>{ESTADO_FACTURA[f.estado]?.[1] ?? f.estado}</Insignia>
                      {f.estado === 'PENDIENTE' && f.ultimo_error && <Icono nombre="error" className="text-base text-peligro" />}
                    </div>
                  ),
                },
              ]}
            />
            <Paginador meta={q.data.meta} pagina={page} onPagina={setPage} nombre="facturas" />
          </>
        )}
      </Panel>
      {abierta && <FichaFactura id={abierta} onCerrar={() => setAbierta(null)} />}
    </>
  );
}

function FichaFactura({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const [anulando, setAnulando] = useState(false);
  const [codigoMotivo, setCodigoMotivo] = useState(1);
  const [confirmarExcepcion, setConfirmarExcepcion] = useState(false);
  const [confirmarReversion, setConfirmarReversion] = useState(false);
  const [nit, setNit] = useState<ResultadoNit | null>(null);
  const [contingencia, setContingencia] = useState(false);
  const motivos = useQuery({
    queryKey: ['facturas', 'motivos-anulacion'],
    enabled: anulando,
    staleTime: 10 * 60_000,
    queryFn: async () => (await datos(api.GET('/facturas/motivos-anulacion'))).data as unknown as Motivo[],
  });
  const q = useQuery({
    queryKey: ['facturas', 'ficha', id],
    queryFn: async () => (await datos(api.GET('/facturas/{factura}', { params: { path: { factura: id } as never } }))).data as unknown as FichaDatos,
  });
  const f = q.data;
  const [datosFact, setDatosFact] = useState<DatosComprador | null>(null);
  const valores: DatosComprador = datosFact ?? {
    nit_ci: f?.nit_ci ?? '',
    razon_social: f?.razon_social ?? '',
    tipo_documento: f?.tipo_documento ?? '',
    complemento: f?.complemento ?? '',
    correo: f?.correo ?? '',
  };
  const cuerpo = { ...valores, tipo_documento: valores.tipo_documento || null, complemento: valores.complemento || null, correo: valores.correo || null };
  const invalidar = [['facturas']];
  const corregir = useGuardar(() => datos(api.PATCH('/facturas/{factura}', { params: { path: { factura: id } as never }, body: cuerpo as never })), { invalidar, exito: 'Datos corregidos', alTerminar: () => setDatosFact(null) });
  const reintentar = useGuardar(
    (conExcepcion: boolean) =>
      datos(api.POST('/facturas/{factura}/reintentar', { params: { path: { factura: id } as never }, body: (conExcepcion ? { con_excepcion: true } : {}) as never })),
    { invalidar, exito: 'Factura enviada de nuevo a la cola', alTerminar: () => setConfirmarExcepcion(false) },
  );
  const anular = useGuardar(
    (motivo: string) => datos(api.POST('/facturas/{factura}/anular', { params: { path: { factura: id } as never }, body: { motivo, codigo_motivo: codigoMotivo } as never })),
    { invalidar, exito: 'Factura anulada en ERPbo', alTerminar: () => setAnulando(false) },
  );
  const revertir = useGuardar(() => datos(api.POST('/facturas/{factura}/revertir-anulacion', { params: { path: { factura: id } as never } })), {
    invalidar,
    exito: 'Anulación revertida: la factura vuelve a estar emitida',
    alTerminar: () => setConfirmarReversion(false),
  });
  const verificarNit = useGuardar(async () => setNit((await datos(api.POST('/facturas/verificar-nit', { body: { nit: valores.nit_ci } as never }))).data as unknown as ResultadoNit));
  const quitarContingencia = useGuardar(() => datos(api.DELETE('/facturas/{factura}/contingencia', { params: { path: { factura: id } as never } })), {
    invalidar,
    exito: 'Contingencia quitada: se emite en línea',
  });
  const editable = f && (f.estado === 'PENDIENTE' || f.estado === 'RECHAZADA');

  return (
    <Modal abierto lateral titulo={f ? `Factura ${f.numero ?? `#${f.id}`}` : 'Factura'} onCerrar={onCerrar}>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {f && (
        <>
          <div className="flex flex-wrap items-center gap-2">
            <Insignia tono={ESTADO_FACTURA[f.estado]?.[0] ?? 'gris'}>{ESTADO_FACTURA[f.estado]?.[1] ?? f.estado}</Insignia>
            <span className="text-sm text-tenue">
              {TIPO[f.tipo]} · {bs(f.importe)}
            </span>
            <span className="ml-auto flex items-center gap-3">
              {f.url_pdf && (
                <a href={f.url_pdf} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-sm font-semibold text-marca-texto hover:underline">
                  <Icono nombre="picture_as_pdf" /> Ver PDF
                </a>
              )}
              {f.url_xml && (
                <a href={f.url_xml} rel="noreferrer" className="inline-flex items-center gap-1 text-sm font-semibold text-marca-texto hover:underline">
                  <Icono nombre="code" /> XML
                </a>
              )}
            </span>
          </div>
          {f.ultimo_error && <Aviso tono={f.estado === 'RECHAZADA' ? 'peligro' : 'alerta'}>{f.ultimo_error}</Aviso>}
          {f.faltantes_sin.length > 0 && (
            <Aviso tono="alerta">
              Para emitirla falta configurar (Códigos SIN): {f.faltantes_sin.join(' ')}
            </Aviso>
          )}
          {f.nit_invalido && (
            <Aviso tono="alerta">
              <p>El SIN no reconoce el NIT {f.nit_ci}. Corregilo abajo o, si el comprador lo confirma, reenviala igual: sale con excepción (el SIN la acepta).</p>
              <div className="mt-2 flex flex-wrap gap-2">
                {confirmarExcepcion ? (
                  <>
                    <Boton variante="peligro" icono="send" cargando={reintentar.isPending} onClick={() => reintentar.mutate(true)}>
                      Sí, el comprador confirmó el NIT
                    </Boton>
                    <Boton variante="secundario" onClick={() => setConfirmarExcepcion(false)}>
                      Cancelar
                    </Boton>
                  </>
                ) : (
                  <Boton variante="secundario" icono="verified" onClick={() => setConfirmarExcepcion(true)}>
                    Reenviar con excepción
                  </Boton>
                )}
              </div>
            </Aviso>
          )}
          {f.contingencia && (
            <Aviso tono="info">
              <p>
                Factura manual de contingencia: CAFC <span className="font-mono">{f.contingencia.cafc}</span>, N° {f.contingencia.numero}
                {f.contingencia.fecha ? `, entregada el ${fechaHora(f.contingencia.fecha, { anio: true })}` : ''}.{' '}
                {f.estado === 'EMITIDA' ? 'Ya está regularizada en ERPbo.' : 'Se regulariza en ERPbo cuando se pueda facturar en línea.'}
              </p>
              {editable && (
                <div className="mt-2">
                  <Boton variante="secundario" icono="undo" cargando={quitarContingencia.isPending} onClick={() => quitarContingencia.mutate(undefined)}>
                    Quitar contingencia
                  </Boton>
                </div>
              )}
            </Aviso>
          )}
          {f.con_excepcion && f.estado === 'EMITIDA' && <Aviso tono="info">Emitida con excepción: el comprador confirmó un NIT que el SIN no reconoce.</Aviso>}
          {f.estado === 'ANULADA' && f.motivo_anulacion && <Aviso tono="info">Anulada: {f.motivo_anulacion}</Aviso>}
          <dl className="grid grid-cols-2 gap-3 text-sm">
            <div>
              <dt className="text-tenue">Cliente</dt>
              <dd>{f.cliente?.nombre ?? 'Sin cliente registrado'}</dd>
            </div>
            <div>
              <dt className="text-tenue">Guías</dt>
              <dd>{f.guias.join(', ') || '—'}</dd>
            </div>
            <div>
              <dt className="text-tenue">Emitida</dt>
              <dd>{f.emitida_en ? new Date(f.emitida_en).toLocaleString('es-BO', { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/La_Paz' }) : '—'}</dd>
            </div>
            <div>
              <dt className="text-tenue">Intentos de envío</dt>
              <dd>{f.intentos}</dd>
            </div>
            {f.cuf && (
              <div className="col-span-2">
                <dt className="text-tenue">CUF</dt>
                <dd className="font-mono text-xs break-all">{f.cuf}</dd>
              </div>
            )}
          </dl>
          <Panel titulo="Datos de facturación" subtitulo={editable ? 'Se pueden corregir mientras la factura no se emitió.' : undefined}>
            <Grilla>
              <Campo etiqueta="NIT / CI" value={valores.nit_ci} disabled={!editable} onChange={(e) => setDatosFact({ ...valores, nit_ci: e.target.value })} error={corregir.errores.nit_ci} />
              <Campo etiqueta="Razón social" value={valores.razon_social} disabled={!editable} onChange={(e) => setDatosFact({ ...valores, razon_social: e.target.value })} error={corregir.errores.razon_social} />
              <Selector
                etiqueta="Tipo de documento"
                vacio="Según el número"
                opciones={TIPOS_DOCUMENTO}
                value={valores.tipo_documento}
                disabled={!editable}
                onChange={(e) => setDatosFact({ ...valores, tipo_documento: e.target.value })}
                error={corregir.errores.tipo_documento}
              />
              <Campo etiqueta="Complemento del CI" value={valores.complemento} disabled={!editable} onChange={(e) => setDatosFact({ ...valores, complemento: e.target.value })} error={corregir.errores.complemento} />
              <Campo etiqueta="Correo para la factura" type="email" value={valores.correo} disabled={!editable} onChange={(e) => setDatosFact({ ...valores, correo: e.target.value })} error={corregir.errores.correo} />
            </Grilla>
            {nit && <Aviso tono={TONO_NIT[nit.estado]}>{nit.mensaje}</Aviso>}
            {editable && (
              <div className="mt-3 flex flex-wrap justify-end gap-2">
                <Boton variante="secundario" icono="travel_explore" cargando={verificarNit.isPending} disabled={!valores.nit_ci.trim()} onClick={() => verificarNit.mutate(undefined)}>
                  Verificar NIT en el SIN
                </Boton>
                <Boton variante="secundario" cargando={corregir.isPending} disabled={!datosFact} onClick={() => corregir.mutate(undefined)}>
                  Guardar corrección
                </Boton>
                {f.tipo !== 'NOTA_CREDITO' && (
                  <Boton variante="secundario" icono="receipt_long" onClick={() => setContingencia(true)}>
                    Factura manual (CAFC)
                  </Boton>
                )}
                <Boton icono="send" cargando={reintentar.isPending} onClick={() => reintentar.mutate(false)}>
                  Reintentar envío
                </Boton>
              </div>
            )}
          </Panel>
          <Panel titulo="Detalle">
            <table className="w-full text-sm">
              <tbody>
                {f.detalle.map((l) => (
                  <tr key={l.nro} className="border-t border-borde first:border-0">
                    <td className="py-1.5 pr-3">{l.descripcion}</td>
                    <td className="py-1.5 text-right whitespace-nowrap">{bs(l.subtotal)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
            <p className="mt-2 text-xs text-tenue">
              Pago: {f.medio_pago ?? 'sin indicar'} · Transacción <span className="font-mono">{f.id_transaccion}</span>
            </p>
          </Panel>
          {f.estado === 'EMITIDA' && (
            <div className="flex justify-end">
              <Boton variante="peligro" icono="cancel" onClick={() => setAnulando(true)}>
                Anular factura
              </Boton>
            </div>
          )}
          {f.estado === 'ANULADA' && (
            <div className="flex flex-wrap items-center justify-end gap-2">
              {revertir.errores.factura && <span className="text-sm text-peligro">{revertir.errores.factura}</span>}
              {confirmarReversion ? (
                <>
                  <span className="text-sm">¿Revertir la anulación? La factura vuelve a quedar emitida.</span>
                  <Boton icono="undo" cargando={revertir.isPending} onClick={() => revertir.mutate(undefined)}>
                    Sí, revertir
                  </Boton>
                  <Boton variante="secundario" onClick={() => setConfirmarReversion(false)}>
                    Cancelar
                  </Boton>
                </>
              ) : (
                <Boton variante="secundario" icono="undo" onClick={() => setConfirmarReversion(true)}>
                  Revertir anulación
                </Boton>
              )}
            </div>
          )}
          {f.llamadas.length > 0 && (
            <details className="rounded-marca border border-borde p-3 text-sm">
              <summary className="cursor-pointer font-semibold">Llamadas a ERPbo ({f.llamadas.length})</summary>
              <ul className="mt-2 space-y-1">
                {f.llamadas.map((l, i) => (
                  <li key={i} className="flex flex-wrap gap-2">
                    <Insignia tono={l.ok ? 'verde' : 'rojo'}>{l.operacion}</Insignia>
                    <span className="text-xs text-tenue">
                      {l.fecha ? fechaHora(l.fecha) : ''} · HTTP {l.http_status ?? '—'} {l.codigo ? `· ${l.codigo}` : ''} · {l.ms} ms
                    </span>
                    {l.descripcion && <span className="w-full text-xs">{l.descripcion}</span>}
                  </li>
                ))}
              </ul>
            </details>
          )}
          {f.erp_respuesta != null && (
            <details className="rounded-marca border border-borde p-3 text-sm">
              <summary className="cursor-pointer font-semibold">Respuesta de ERPbo</summary>
              <pre className="mt-2 max-h-72 overflow-auto rounded-marca bg-fondo p-3 text-xs">{JSON.stringify(f.erp_respuesta, null, 2)}</pre>
            </details>
          )}
          {contingencia && <DialogoContingencia factura={f} onCerrar={() => setContingencia(false)} />}
          {anulando && (
            <DialogoTexto
              titulo={`Anular la factura ${f.numero ?? ''}`}
              etiqueta="Detalle del motivo"
              textoBoton="Anular en ERPbo"
              obligatorio
              peligro
              cargando={anular.isPending}
              error={anular.errores.motivo ?? anular.errores.factura}
              onAceptar={(motivo) => anular.mutate(motivo)}
              onCerrar={() => setAnulando(false)}
            >
              <Selector
                etiqueta="Motivo ante el SIN"
                opciones={(motivos.data ?? []).map((m) => ({ valor: m.codigo, texto: m.descripcion }))}
                value={codigoMotivo}
                onChange={(e) => setCodigoMotivo(Number(e.target.value))}
                error={anular.errores.codigo_motivo}
              />
              <p className="text-sm text-tenue">La anulación se envía a ERPbo; si la acepta, la factura queda anulada. Abajo, el detalle para el registro interno.</p>
            </DialogoTexto>
          )}
        </>
      )}
    </Modal>
  );
}

/** Registrar la factura manual (talonario CAFC) que se entregó en lugar de esta; se regulariza en ERPbo. */
function DialogoContingencia({ factura, onCerrar }: { factura: FichaDatos; onCerrar: () => void }) {
  const talonarios = useQuery({ queryKey: ['facturas', 'cafc'], queryFn: async () => (await datos(api.GET('/facturas/cafc'))).data as unknown as Talonario[] });
  const [cafcId, setCafcId] = useState<number | null>(null);
  const [numero, setNumero] = useState('');
  const [fecha, setFecha] = useState(ahoraLaPaz);
  const lista = talonarios.data ?? [];
  const elegido = lista.find((t) => t.id === cafcId) ?? lista[0];
  const registrar = useGuardar(
    () =>
      datos(
        api.POST('/facturas/{factura}/contingencia', {
          params: { path: { factura: factura.id } as never },
          body: { cafc_id: elegido?.id, numero: Number(numero || elegido?.siguiente), fecha } as never,
        }),
      ),
    { invalidar: [['facturas']], exito: 'Factura manual registrada: se regulariza en ERPbo', alTerminar: onCerrar },
  );

  return (
    <Modal
      abierto
      titulo={`Factura manual para la #${factura.id}`}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="secundario" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="save" cargando={registrar.isPending} disabled={!elegido} onClick={() => registrar.mutate(undefined)}>
            Registrar
          </Boton>
        </>
      }
    >
      <div className="space-y-3">
        <p className="text-sm text-tenue">
          Si no se pudo facturar en línea y entregaste una factura manual de un talonario CAFC, registrá sus datos: la factura se regulariza sola en ERPbo con ese número.
        </p>
        {talonarios.isPending && <Cargando />}
        {talonarios.data && lista.length === 0 && <Aviso tono="alerta">No hay talonarios CAFC activos. Se cargan en Códigos SIN → Contingencia (CAFC).</Aviso>}
        {elegido && (
          <>
            <Selector
              etiqueta="Talonario CAFC"
              opciones={lista.map((t) => ({ valor: t.id, texto: `${t.codigo} · ${t.numero_desde} a ${t.numero_hasta}${t.sucursal ? ` · ${t.sucursal.abreviatura}` : ''}` }))}
              value={elegido.id}
              onChange={(e) => {
                setCafcId(Number(e.target.value));
                setNumero('');
              }}
              error={registrar.errores.cafc_id}
            />
            <Campo
              etiqueta="Número de la factura manual"
              inputMode="numeric"
              value={numero}
              placeholder={elegido.siguiente ? String(elegido.siguiente) : undefined}
              onChange={(e) => setNumero(e.target.value)}
              error={registrar.errores.numero}
              ayuda={elegido.siguiente ? `Vacío = el siguiente del talonario (${elegido.siguiente}).` : 'El talonario se terminó.'}
            />
            <Campo etiqueta="Fecha y hora en que se entregó" type="datetime-local" value={fecha} onChange={(e) => setFecha(e.target.value)} error={registrar.errores.fecha} />
          </>
        )}
        {(registrar.errores.factura ?? registrar.errores.estado) && <Aviso>{registrar.errores.factura ?? registrar.errores.estado}</Aviso>}
      </div>
    </Modal>
  );
}
