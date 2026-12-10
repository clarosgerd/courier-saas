import { useState, type FormEvent } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos, enviarFormulario } from '@/api/cliente';
import { ElegirArchivos, errorDe } from '@/ui/Archivos';
import { EstadoGuia } from '@/ui/estado';
import { Encabezado } from '@/ui/Shell';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla } from '@comun/ui/campos';
import { bs } from '@comun/ui/formato';
import { TIPOS, type ReclamoDetalle } from './tipos';

type GuiaElegida = { id: string; numero: string; destinatario?: string | null; seguro?: number };
type Banco = { banco: string; cuenta: string; titular: string; documento: string };

/**
 * CLI-16 · Nuevo reclamo sobre una guía (viene elegida desde el detalle del envío, o se busca por
 * número): motivo, qué pasó, monto, fotos y documentos, y la cuenta para depositar si se aprueba.
 */
export function NuevoReclamo() {
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const desdeEnvio = params.get('guia');
  const envio = useQuery({
    queryKey: ['envio', desdeEnvio],
    enabled: !!desdeEnvio,
    queryFn: async () => (await datos(api.GET('/cli/envios/{guia}', { params: { path: { guia: desdeEnvio! } } }))).data as unknown as GuiaElegida & { importes: { seguro: number } },
  });
  const [elegida, setElegida] = useState<GuiaElegida | null>(null);
  const guia = elegida ?? (envio.data ? { ...envio.data, seguro: envio.data.importes.seguro } : null);

  const [tipo, setTipo] = useState('');
  const [descripcion, setDescripcion] = useState('');
  const [monto, setMonto] = useState('');
  const [fotos, setFotos] = useState<File[]>([]);
  const [documentos, setDocumentos] = useState<File[]>([]);
  const [conBanco, setConBanco] = useState(false);
  const [banco, setBanco] = useState<Banco>({ banco: '', cuenta: '', titular: '', documento: '' });

  const presentar = useGuardar(
    async () =>
      enviarFormulario<{ data: ReclamoDetalle }>('/cli/reclamos', {
        guia_id: guia?.id,
        tipo,
        descripcion,
        monto_reclamado: monto ? monto.replace(',', '.') : null,
        fotos,
        documentos,
        ...(conBanco ? Object.fromEntries(Object.entries(banco).map(([k, v]) => [`datos_bancarios[${k}]`, v || null])) : {}),
      }),
    { invalidar: [['reclamos'], ['envio']], exito: (r) => `Reclamo N.º ${r.data.numero} enviado`, alTerminar: (r) => navigate(`/reclamos/${r.data.id}`, { replace: true }) },
  );
  const e = presentar.errores;
  const enviar = (ev: FormEvent) => {
    ev.preventDefault();
    presentar.mutate(undefined);
  };

  return (
    <div className="mx-auto max-w-3xl space-y-5">
      <Link to="/reclamos" className="inline-flex items-center gap-1 text-sm font-semibold text-marca-texto hover:underline">
        <Icono nombre="arrow_back" /> Mis reclamos
      </Link>
      <Encabezado titulo="Nuevo reclamo" subtitulo="Cuéntanos qué pasó: te respondemos dentro del plazo y te avisamos por WhatsApp" />

      <form onSubmit={enviar} className="space-y-5" noValidate>
        <Panel titulo="Envío">
          {desdeEnvio && envio.isPending ? (
            <Cargando />
          ) : guia ? (
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
              <span>
                Guía <b>{guia.numero}</b>
                {guia.destinatario && ` · para ${guia.destinatario}`}
                {!!guia.seguro && <small className="block text-tenue">Va asegurada: puedes reclamar hasta el monto asegurado.</small>}
              </span>
              {!desdeEnvio && (
                <button type="button" className="font-semibold text-marca-texto hover:underline" onClick={() => setElegida(null)}>
                  Cambiar
                </button>
              )}
            </div>
          ) : (
            <BuscarGuia onElegir={setElegida} />
          )}
          {errorDe(e, 'guia_id') && <p className="mt-1 text-xs text-peligro">{errorDe(e, 'guia_id')}</p>}
        </Panel>

        <Panel titulo="¿Qué pasó?">
          <div className="space-y-4">
            <fieldset>
              <legend className="mb-2 text-sm font-medium">Motivo</legend>
              <div className="grid gap-2 sm:grid-cols-2">
                {TIPOS.map((t) => (
                  <label key={t.codigo} className={`flex cursor-pointer items-start gap-3 rounded-marca border p-3 text-sm ${tipo === t.codigo ? 'border-marca bg-marca/5' : 'border-borde'}`}>
                    <input type="radio" name="tipo" value={t.codigo} checked={tipo === t.codigo} onChange={() => setTipo(t.codigo)} className="mt-1" />
                    <span>
                      <b className="block">{t.nombre}</b>
                      <small className="text-tenue">{t.detalle}</small>
                    </span>
                  </label>
                ))}
              </div>
              {e.tipo && <p className="mt-1 text-xs text-peligro">{e.tipo}</p>}
            </fieldset>
            <AreaTexto etiqueta="Descripción" name="descripcion" rows={4} value={descripcion} onChange={(ev) => setDescripcion(ev.target.value)} error={e.descripcion} maxLength={2000} />
            <Campo
              etiqueta="Monto que reclamas (Bs, opcional)"
              name="monto_reclamado"
              inputMode="decimal"
              value={monto}
              onChange={(ev) => setMonto(ev.target.value)}
              error={e.monto_reclamado}
              ayuda="El valor de lo perdido o dañado, o lo que te cobraron de más."
            />
          </div>
        </Panel>

        <Panel titulo="Respaldos">
          <div className="grid gap-5 sm:grid-cols-2">
            <ElegirArchivos
              etiqueta="Fotos"
              ayuda="JPG, PNG o WEBP de hasta 5 MB (máx. 10). Para un daño, al menos una."
              aceptar="image/jpeg,image/png,image/webp"
              maximo={10}
              archivos={fotos}
              onChange={setFotos}
              error={errorDe(e, 'fotos')}
            />
            <ElegirArchivos
              etiqueta="Documentos"
              ayuda="Factura de compra u otros, PDF o imagen de hasta 10 MB (máx. 5)."
              aceptar="application/pdf,image/jpeg,image/png,image/webp"
              maximo={5}
              archivos={documentos}
              onChange={setDocumentos}
              error={errorDe(e, 'documentos')}
            />
          </div>
        </Panel>

        <Panel titulo="Cuenta para el depósito" subtitulo="Si aprobamos el reclamo, depositamos el monto en esta cuenta">
          <label className="mb-3 flex items-center gap-2 text-sm">
            <input type="checkbox" checked={conBanco} onChange={(ev) => setConBanco(ev.target.checked)} /> Agregar mi cuenta bancaria
          </label>
          {conBanco && (
            <Grilla>
              <Campo etiqueta="Banco" name="banco" value={banco.banco} onChange={(ev) => setBanco({ ...banco, banco: ev.target.value })} error={e['datos_bancarios.banco']} />
              <Campo etiqueta="Número de cuenta" name="cuenta" value={banco.cuenta} onChange={(ev) => setBanco({ ...banco, cuenta: ev.target.value })} error={e['datos_bancarios.cuenta']} />
              <Campo etiqueta="Titular" name="titular" value={banco.titular} onChange={(ev) => setBanco({ ...banco, titular: ev.target.value })} error={e['datos_bancarios.titular']} />
              <Campo
                etiqueta="CI o NIT del titular"
                name="documento"
                value={banco.documento}
                onChange={(ev) => setBanco({ ...banco, documento: ev.target.value })}
                error={e['datos_bancarios.documento']}
              />
            </Grilla>
          )}
        </Panel>

        <div className="flex justify-end">
          <Boton type="submit" icono="send" cargando={presentar.isPending} disabled={!guia}>
            Enviar reclamo
          </Boton>
        </div>
      </form>
    </div>
  );
}

/** Buscar una de mis guías por número, destinatario o celular. */
function BuscarGuia({ onElegir }: { onElegir: (g: GuiaElegida) => void }) {
  const [texto, setTexto] = useState('');
  const [buscado, setBuscado] = useState('');
  const q = useQuery({
    queryKey: ['envios', { q: buscado }, 1],
    enabled: buscado.length > 0,
    queryFn: () => datos(api.GET('/cli/envios', { params: { query: { q: buscado } as never } })),
  });
  const buscar = () => setBuscado(texto.trim());
  return (
    <div className="space-y-3">
      <div className="flex items-end gap-2">
        <div className="flex-1">
          <Campo
            etiqueta="Buscar la guía"
            name="buscar_guia"
            placeholder="Guía, destinatario o celular"
            value={texto}
            onChange={(ev) => setTexto(ev.target.value)}
            onKeyDown={(ev) => {
              if (ev.key === 'Enter') {
                ev.preventDefault();
                buscar();
              }
            }}
          />
        </div>
        <Boton type="button" variante="secundario" icono="search" onClick={buscar}>
          Buscar
        </Boton>
      </div>
      {q.isFetching && <Cargando />}
      {q.data && (
        <ul className="divide-y divide-borde rounded-marca border border-borde" aria-label="Guías encontradas">
          {q.data.data.length === 0 && <li className="p-3 text-sm text-tenue">No encontramos envíos con eso.</li>}
          {q.data.data.map((g) => (
            <li key={g.id}>
              <button
                type="button"
                className="flex w-full items-center justify-between gap-3 p-3 text-left text-sm hover:bg-fondo"
                onClick={() => onElegir({ id: String(g.id), numero: g.numero, destinatario: g.destinatario })}
              >
                <span>
                  <b>{g.numero}</b> · {g.destinatario ?? '—'}
                  <small className="block text-tenue">
                    {g.destino} · {bs(g.total)}
                  </small>
                </span>
                <EstadoGuia estado={g.estado} />
              </button>
            </li>
          ))}
        </ul>
      )}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
    </div>
  );
}
