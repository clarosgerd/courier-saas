import { useState, type FormEvent, type ReactNode } from 'react';
import { Link, useParams } from 'react-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, descargar, enviarFormulario } from '@/api/cliente';
import { fechaHora } from '@/pantallas/pagos/util';
import { ElegirArchivos, errorDe } from '@/ui/Archivos';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto } from '@comun/ui/campos';
import { bs, diaCorto } from '@comun/ui/formato';
import { EstadoReclamoInsignia, type ReclamoDetalle } from './tipos';

/** CLI-16 · Un reclamo: estado, montos, plazo, la conversación con la empresa (con adjuntos) y responder. */
export function DetalleReclamo() {
  const { id = '' } = useParams();
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ['reclamo', id],
    queryFn: async () => (await datos(api.GET('/cli/reclamos/{reclamo}', { params: { path: { reclamo: Number(id) } } }))).data as unknown as ReclamoDetalle,
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const r = q.data;
  const abierto = r.estado.codigo !== 'PAGADO' && r.estado.codigo !== 'RECHAZADO';

  return (
    <div className="space-y-5">
      <Link to="/reclamos" className="inline-flex items-center gap-1 text-sm font-semibold text-marca-texto hover:underline">
        <Icono nombre="arrow_back" /> Mis reclamos
      </Link>
      <div>
        <h1 className="flex flex-wrap items-center gap-2 text-2xl font-bold">
          Reclamo N.º {r.numero} <EstadoReclamoInsignia r={r} />
        </h1>
        <p className="text-sm text-tenue">
          {r.tipo.nombre} · guía{' '}
          {r.guia ? (
            <Link to={`/envios/${r.guia.id}`} className="font-semibold text-marca-texto hover:underline">
              {r.guia.numero}
            </Link>
          ) : (
            '—'
          )}{' '}
          · {fechaHora(r.creado_en)}
        </p>
      </div>

      {r.plazo_vencido && <Aviso tono="alerta">Se pasó el plazo de respuesta. Ya avisamos a la empresa.</Aviso>}
      {r.estado.codigo === 'APROBADO' && <Aviso tono="exito">Aprobamos tu reclamo por {bs(r.monto_aprobado)}. Te avisamos cuando hagamos el depósito.</Aviso>}
      {r.estado.codigo === 'PAGADO' && (
        <Aviso tono="exito">
          Te pagamos {bs(r.monto_aprobado)}
          {r.pagado_en && ` el ${fechaHora(r.pagado_en)}`}.
        </Aviso>
      )}

      <div className="grid gap-5 lg:grid-cols-[2fr_1fr]">
        <Panel titulo="Conversación">
          <Conversacion r={r} />
          {abierto && <Responder id={r.id} onEnviado={(nuevo) => qc.setQueryData(['reclamo', id], nuevo)} />}
        </Panel>

        <div className="space-y-5">
          <Panel titulo="Resumen">
            <dl className="space-y-2 text-sm">
              <Fila etiqueta="Monto reclamado">{r.monto_reclamado > 0 ? bs(r.monto_reclamado) : '—'}</Fila>
              {r.tope_asegurado != null && <Fila etiqueta="Tope asegurado">{bs(r.tope_asegurado)}</Fila>}
              {r.monto_aprobado != null && (
                <Fila etiqueta="Monto aprobado">
                  <b>{bs(r.monto_aprobado)}</b>
                </Fila>
              )}
              {r.plazo_respuesta && abierto && <Fila etiqueta="Respuesta hasta">{diaCorto(r.plazo_respuesta)}</Fila>}
            </dl>
            <p className="mt-4 text-sm whitespace-pre-line">{r.descripcion}</p>
            {r.resolucion && (
              <div className="mt-4 rounded-marca bg-fondo p-3 text-sm">
                <b className="block">Respuesta de la empresa</b>
                {r.resolucion}
              </div>
            )}
          </Panel>
          {r.datos_bancarios && Object.values(r.datos_bancarios).some(Boolean) && (
            <Panel titulo="Cuenta para el depósito">
              <dl className="space-y-2 text-sm">
                {r.datos_bancarios.banco && <Fila etiqueta="Banco">{r.datos_bancarios.banco}</Fila>}
                {r.datos_bancarios.cuenta && <Fila etiqueta="Cuenta">{r.datos_bancarios.cuenta}</Fila>}
                {r.datos_bancarios.titular && <Fila etiqueta="Titular">{r.datos_bancarios.titular}</Fila>}
                {r.datos_bancarios.documento && <Fila etiqueta="Documento">{r.datos_bancarios.documento}</Fila>}
              </dl>
            </Panel>
          )}
        </div>
      </div>
    </div>
  );
}

/** Mensajes y adjuntos de las dos partes (los míos a la derecha); los cambios de estado, al centro. */
function Conversacion({ r }: { r: ReclamoDetalle }) {
  const avisar = useAviso();
  const bajar = (doc: { id: string; archivo: { nombre: string } | null }) =>
    descargar(`/cli/reclamos/${r.id}/adjuntos/${doc.id}`, doc.archivo?.nombre ?? 'adjunto').catch((e: Error) => avisar(e.message, 'peligro'));
  return (
    <ol className="space-y-3" aria-label="Conversación">
      {r.timeline.map((t) => {
        if (t.tipo === 'ESTADO')
          return (
            <li key={t.id} className="text-center text-xs text-tenue">
              <span className="rounded-full bg-fondo px-3 py-1">
                {t.texto} · {fechaHora(t.fecha)}
              </span>
            </li>
          );
        const mio = t.autor === 'CLIENTE';
        return (
          <li key={t.id} className={`flex ${mio ? 'justify-end' : 'justify-start'}`}>
            <div className={`max-w-[85%] rounded-marca px-3 py-2 text-sm ${mio ? 'bg-marca/10' : 'border border-borde bg-superficie'}`}>
              <small className="mb-0.5 block text-xs font-semibold text-tenue">{mio ? 'Tú' : 'La empresa'}</small>
              {t.texto && <p className="whitespace-pre-line">{t.texto}</p>}
              {t.archivo && (
                <button type="button" onClick={() => bajar(t)} className="flex items-center gap-1 font-semibold text-marca-texto hover:underline">
                  <Icono nombre={t.tipo === 'FOTO' ? 'image' : 'description'} /> {t.archivo.nombre}
                </button>
              )}
              <small className="mt-0.5 block text-right text-[11px] text-tenue">{fechaHora(t.fecha)}</small>
            </div>
          </li>
        );
      })}
    </ol>
  );
}

function Responder({ id, onEnviado }: { id: string; onEnviado: (r: ReclamoDetalle) => void }) {
  const [texto, setTexto] = useState('');
  const [adjuntos, setAdjuntos] = useState<File[]>([]);
  const responder = useGuardar(async () => enviarFormulario<{ data: ReclamoDetalle }>(`/cli/reclamos/${id}/mensajes`, { texto: texto.trim() || null, adjuntos }), {
    invalidar: [['reclamos']],
    alTerminar: (r) => {
      setTexto('');
      setAdjuntos([]);
      onEnviado(r.data);
    },
  });
  const enviar = (ev: FormEvent) => {
    ev.preventDefault();
    responder.mutate(undefined);
  };
  return (
    <form onSubmit={enviar} className="mt-5 space-y-3 border-t border-borde pt-4">
      <AreaTexto etiqueta="Escribe a la empresa" name="texto" rows={3} value={texto} onChange={(ev) => setTexto(ev.target.value)} error={responder.errores.texto} maxLength={2000} />
      <div className="flex flex-wrap items-end justify-between gap-3">
        <ElegirArchivos
          etiqueta="Adjuntos"
          aceptar="application/pdf,image/jpeg,image/png,image/webp"
          maximo={5}
          archivos={adjuntos}
          onChange={setAdjuntos}
          error={errorDe(responder.errores, 'adjuntos')}
        />
        <Boton type="submit" icono="send" cargando={responder.isPending} disabled={!texto.trim() && adjuntos.length === 0}>
          Enviar
        </Boton>
      </div>
    </form>
  );
}

function Fila({ etiqueta, children }: { etiqueta: string; children: ReactNode }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="text-tenue">{etiqueta}</dt>
      <dd>{children}</dd>
    </div>
  );
}
