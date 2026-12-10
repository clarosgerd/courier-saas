import { useState, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { momento } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';

type Key = { id: string; nombre: string; prefijo: string | null; creada_en: string | null; ultimo_uso: string | null };
type Datos = { api_keys: Key[]; webhook_url: string | null; api_base: string };

/**
 * Integraciones (administrador): API keys para conectar una tienda o sistema (el token se ve una sola
 * vez) y el webhook que recibe los cambios de estado de las guías, con "Probar".
 */
export function Integraciones() {
  const qc = useQueryClient();
  const avisar = useAviso();
  const q = useQuery({ queryKey: ['integraciones'], queryFn: async () => (await datos(api.GET('/cli/integraciones'))).data as unknown as Datos });
  const [creando, setCreando] = useState(false);
  const [nueva, setNueva] = useState<(Key & { token: string }) | null>(null);
  const [revocando, setRevocando] = useState<Key | null>(null);
  const [url, setUrl] = useState('');
  const [prueba, setPrueba] = useState<{ ok: boolean; detalle: string } | null>(null);

  const [urlGuardada, setUrlGuardada] = useState<string | null>();
  if (q.data && q.data.webhook_url !== urlGuardada) {
    setUrlGuardada(q.data.webhook_url);
    setUrl(q.data.webhook_url ?? '');
  }

  const revocar = useGuardar(async (k: Key) => datos(api.DELETE('/cli/integraciones/api-keys/{key}', { params: { path: { key: Number(k.id) } } })), {
    invalidar: [['integraciones']],
    exito: 'API key revocada',
    alTerminar: () => setRevocando(null),
  });
  const webhook = useGuardar(async () => datos(api.PUT('/cli/integraciones/webhook', { body: { url: url.trim() || null } as never })), {
    exito: () => (url.trim() ? 'Webhook guardado' : 'Quitamos el webhook'),
    alTerminar: (r) => {
      qc.setQueryData(['integraciones'], (r as { data: Datos }).data);
      setPrueba(null);
    },
  });
  const probar = useGuardar(async () => (await datos(api.POST('/cli/integraciones/webhook/probar'))) as unknown as { data: { ok: boolean; detalle: string } }, {
    alTerminar: (r) => setPrueba(r.data),
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const d = q.data;
  const copiar = (texto: string) =>
    navigator.clipboard
      ?.writeText(texto)
      .then(() => avisar('Copiado'))
      .catch(() => avisar('No se pudo copiar', 'peligro'));
  const guardarWebhook = (ev: FormEvent) => {
    ev.preventDefault();
    webhook.mutate(undefined);
  };

  return (
    <div className="space-y-5">
      <Panel
        titulo="API keys"
        subtitulo="Para conectar tu tienda en línea o tu sistema y crear envíos automáticamente"
        accion={
          <Boton icono="key" onClick={() => setCreando(true)}>
            Nueva API key
          </Boton>
        }
      >
        <p className="mb-3 text-sm text-tenue">
          Base de la API: <code className="rounded bg-fondo px-1.5 py-0.5">{d.api_base}</code>. La key va como{' '}
          <code className="rounded bg-fondo px-1.5 py-0.5 whitespace-nowrap">Authorization: Bearer …</code>.
        </p>
        {d.api_keys.length === 0 ? (
          <Vacio icono="key_off" texto="No tienes API keys." />
        ) : (
          <ul className="divide-y divide-borde" aria-label="API keys">
            {d.api_keys.map((k) => (
              <li key={k.id} className="flex items-center gap-3 py-3 text-sm">
                <Icono nombre="key" className="text-tenue" />
                <span className="min-w-0 flex-1">
                  <b className="block">{k.nombre}</b>
                  <small className="text-tenue">
                    {k.prefijo && <code>{k.prefijo}</code>} · creada el {momento(k.creada_en)} · {k.ultimo_uso ? `último uso ${momento(k.ultimo_uso)}` : 'sin usar'}
                  </small>
                </span>
                <Boton variante="secundario" icono="delete" onClick={() => setRevocando(k)} aria-label={`Revocar ${k.nombre}`}>
                  Revocar
                </Boton>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      <Panel titulo="Webhook" subtitulo="Te avisamos a esta URL cada vez que una de tus guías cambia de estado">
        <form onSubmit={guardarWebhook} className="space-y-3">
          <Campo
            etiqueta="URL del webhook"
            name="webhook_url"
            type="url"
            placeholder="https://mitienda.com/webhooks/courier"
            value={url}
            onChange={(ev) => setUrl(ev.target.value)}
            error={webhook.errores.url}
          />
          <div className="flex flex-wrap gap-2">
            <Boton type="submit" icono="save" cargando={webhook.isPending} disabled={url.trim() === (d.webhook_url ?? '')}>
              Guardar
            </Boton>
            {d.webhook_url && (
              <Boton type="button" variante="secundario" icono="send" cargando={probar.isPending} onClick={() => probar.mutate(undefined)}>
                Probar
              </Boton>
            )}
          </div>
          {probar.errores.url && <Aviso>{probar.errores.url}</Aviso>}
          {prueba && (
            <Aviso tono={prueba.ok ? 'exito' : 'peligro'}>
              {prueba.ok ? 'Tu webhook respondió bien' : 'Tu webhook no respondió bien'} ({prueba.detalle}).
            </Aviso>
          )}
        </form>
      </Panel>

      {creando && (
        <NuevaKey
          onCerrar={() => setCreando(false)}
          onCreada={(k) => {
            setCreando(false);
            setNueva(k);
            qc.invalidateQueries({ queryKey: ['integraciones'] });
          }}
        />
      )}
      {nueva && (
        <Modal abierto titulo="Tu nueva API key" onCerrar={() => setNueva(null)} pie={<Boton onClick={() => setNueva(null)}>Ya la guardé</Boton>}>
          <Aviso tono="alerta">Cópiala ahora: no la vas a poder ver de nuevo. Si la pierdes, revócala y crea otra.</Aviso>
          <div className="mt-3 flex items-center gap-2 rounded-marca border border-borde bg-fondo p-3">
            <code className="min-w-0 flex-1 text-sm break-all">{nueva.token}</code>
            <Boton variante="secundario" icono="content_copy" onClick={() => copiar(nueva.token)}>
              Copiar
            </Boton>
          </div>
        </Modal>
      )}
      {revocando && (
        <Modal
          abierto
          titulo={`Revocar ${revocando.nombre}`}
          onCerrar={() => setRevocando(null)}
          pie={
            <>
              <Boton variante="secundario" onClick={() => setRevocando(null)}>
                Cancelar
              </Boton>
              <Boton variante="peligro" cargando={revocar.isPending} onClick={() => revocar.mutate(revocando)}>
                Revocar
              </Boton>
            </>
          }
        >
          <p className="text-sm">Lo que use esta key deja de funcionar enseguida. No se puede deshacer.</p>
        </Modal>
      )}
    </div>
  );
}

function NuevaKey({ onCerrar, onCreada }: { onCerrar: () => void; onCreada: (k: Key & { token: string }) => void }) {
  const [nombre, setNombre] = useState('');
  const crear = useGuardar(async () => (await datos(api.POST('/cli/integraciones/api-keys', { body: { nombre } as never }))) as unknown as { data: Key & { token: string } }, {
    alTerminar: (r) => onCreada(r.data),
  });
  const enviar = (ev: FormEvent) => {
    ev.preventDefault();
    crear.mutate(undefined);
  };
  return (
    <Modal
      abierto
      titulo="Nueva API key"
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="secundario" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton type="submit" form="form-key" cargando={crear.isPending} disabled={!nombre.trim()}>
            Crear
          </Boton>
        </>
      }
    >
      <form id="form-key" onSubmit={enviar}>
        <Campo etiqueta="Nombre" name="nombre_key" placeholder="Tienda Shopify" value={nombre} onChange={(ev) => setNombre(ev.target.value)} error={crear.errores.nombre} autoFocus />
      </form>
    </Modal>
  );
}
