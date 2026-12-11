import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla } from '@comun/ui/campos';
import { fechaHora } from '@comun/ui/formato';
import { EstadoIntegracion } from './Empresa';

type Prueba = { estado: string; detalle: string; latencia_ms: number; probado_en: string; probado_por: string | null };
type Integracion = { codigo: 'facturacion' | 'qr' | 'whatsapp' | 'mapas'; nombre: string; configurada: boolean; ultima_prueba: Prueba | null };

const ICONOS = { facturacion: 'receipt_long', qr: 'qr_code_2', whatsapp: 'forum', mapas: 'map' };

/** ADM-02 pestaña Integraciones: estado, "Probar conexión" y la configuración de la facturación (ERPbo) y del cobro con QR. */
export function Integraciones() {
  const q = useQuery({ queryKey: ['integraciones'], queryFn: async () => (await datos(api.GET('/admin/empresa/integraciones'))).data as unknown as Integracion[] });
  const probar = useGuardar((codigo: Integracion['codigo']) => datos(api.POST('/admin/empresa/integraciones/{integracion}/probar', { params: { path: { integracion: codigo } } })), {
    invalidar: [['integraciones']],
    exito: (r) => `${r.data.nombre}: ${r.data.detalle}`,
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  return (
    <div className="space-y-5">
      <div className="grid gap-4 lg:grid-cols-2">
        {q.data.map((i) => (
          <Panel key={i.codigo}>
            <div className="flex items-start gap-4">
              <span className="grid size-11 shrink-0 place-items-center rounded-marca bg-marca/10 text-marca-texto">
                <Icono nombre={ICONOS[i.codigo]} className="text-2xl" />
              </span>
              <div className="min-w-0 flex-1 space-y-1">
                <div className="flex flex-wrap items-center gap-2">
                  <b>{i.nombre}</b>
                  <EstadoIntegracion estado={i.ultima_prueba?.estado ?? (i.configurada ? undefined : 'NO_CONFIGURADA')} />
                </div>
                {i.ultima_prueba ? (
                  <>
                    <p className="text-sm">{i.ultima_prueba.detalle}</p>
                    <p className="text-xs text-tenue">
                      Probada {fechaHora(i.ultima_prueba.probado_en, { anio: true })}
                      {i.ultima_prueba.probado_por && ` por ${i.ultima_prueba.probado_por}`} · {i.ultima_prueba.latencia_ms} ms
                    </p>
                  </>
                ) : (
                  <p className="text-sm text-tenue">Todavía no se probó.</p>
                )}
              </div>
              <Boton variante="secundario" icono="network_check" cargando={probar.isPending && probar.variables === i.codigo} onClick={() => probar.mutate(i.codigo)}>
                Probar
              </Boton>
            </div>
          </Panel>
        ))}
      </div>
      <FacturacionErpbo />
      <CobroQr />
    </div>
  );
}

type ConfigQr = {
  configurada: boolean;
  proveedor: string | null;
  proveedor_nombre?: string;
  username?: string | null;
  callback_usuario?: string | null;
  secretos?: Record<'password' | 'apikey' | 'apikey_servicio' | 'callback_password', boolean>;
  driver: string;
  callback_url: string | null;
};

const SECRETOS = [
  ['password', 'Contraseña de SIP'],
  ['apikey', 'API key de autenticación'],
  ['apikey_servicio', 'API key del servicio'],
] as const;

function CobroQr() {
  const q = useQuery({ queryKey: ['integraciones', 'qr'], queryFn: async () => (await datos(api.GET('/admin/empresa/integraciones/qr'))).data as unknown as ConfigQr });
  const [f, setF] = useState<Record<string, string>>({});
  const guardar = useGuardar((body: Record<string, string>) => datos(api.PUT('/admin/empresa/integraciones/qr', { body: body as never })), {
    invalidar: [['integraciones']],
    exito: 'Cobro con QR guardado',
    alTerminar: () => setF({}),
  });
  const quitar = useGuardar(() => datos(api.DELETE('/admin/empresa/integraciones/qr')), { invalidar: [['integraciones']], exito: 'Credenciales quitadas' });

  if (!q.data) return null;
  const c = q.data;
  const valor = (k: string, actual?: string | null) => f[k] ?? actual ?? '';

  return (
    <Panel titulo="Cobro con QR · SIP (MC4)" subtitulo="Los cobros entran a la cuenta de la empresa. Las claves se guardan encriptadas y no se vuelven a mostrar.">
      {c.driver !== 'sip' && <Aviso tono="alerta">La plataforma está en modo de QR simulado: podés cargar las credenciales, pero los QR no cobran hasta que se active SIP.</Aviso>}
      <form
        className="mt-4 space-y-4"
        onSubmit={(ev) => {
          ev.preventDefault();
          const body = Object.fromEntries(Object.entries({ proveedor: 'SIP', username: valor('username', c.username), callback_usuario: valor('callback_usuario', c.callback_usuario), ...f }).filter(([, v]) => v !== ''));
          guardar.mutate(body as Record<string, string>);
        }}
      >
        <Grilla>
          <Campo etiqueta="Usuario de SIP *" name="username" required value={valor('username', c.username)} onChange={(e) => setF({ ...f, username: e.target.value })} error={guardar.errores.username} />
          {SECRETOS.map(([k, etiqueta]) => (
            <Campo
              key={k}
              etiqueta={c.secretos?.[k] ? `${etiqueta} (cargada)` : `${etiqueta} *`}
              name={k}
              type="password"
              autoComplete="new-password"
              placeholder={c.secretos?.[k] ? 'Dejalo vacío para mantenerla' : ''}
              value={f[k] ?? ''}
              onChange={(e) => setF({ ...f, [k]: e.target.value })}
              error={guardar.errores[k]}
            />
          ))}
          <Campo etiqueta="Usuario del aviso de pago (opcional)" name="callback_usuario" value={valor('callback_usuario', c.callback_usuario)} onChange={(e) => setF({ ...f, callback_usuario: e.target.value })} ayuda="El Basic Auth que configuraron en MC4." />
          <Campo
            etiqueta={c.secretos?.callback_password ? 'Contraseña del aviso (cargada)' : 'Contraseña del aviso'}
            name="callback_password"
            type="password"
            autoComplete="new-password"
            value={f.callback_password ?? ''}
            onChange={(e) => setF({ ...f, callback_password: e.target.value })}
            error={guardar.errores.callback_password}
          />
        </Grilla>
        {c.callback_url && (
          <p className="text-xs break-all text-tenue">
            Aviso de pago: <code>{c.callback_url}</code>
          </p>
        )}
        <div className="flex justify-end gap-2">
          {c.configurada && (
            <Boton type="button" variante="fantasma" icono="delete" cargando={quitar.isPending} onClick={() => confirm('¿Quitar las credenciales de SIP? Sin ellas no se emiten QR.') && quitar.mutate(undefined)}>
              Quitar
            </Boton>
          )}
          <Boton type="submit" icono="save" cargando={guardar.isPending}>
            Guardar
          </Boton>
        </div>
      </form>
    </Panel>
  );
}

type ConfigErpbo = {
  configurada: boolean;
  nit: string | null;
  usuario: string | null;
  imeimac: string | null;
  usuario_factura: string | null;
  password_cargada: boolean;
  driver: string;
  url: string;
};

const CAMPOS_ERPBO = ['nit', 'usuario', 'imeimac', 'usuario_factura'] as const;

function FacturacionErpbo() {
  const q = useQuery({ queryKey: ['integraciones', 'facturacion'], queryFn: async () => (await datos(api.GET('/admin/empresa/integraciones/facturacion'))).data as unknown as ConfigErpbo });
  const [f, setF] = useState<Record<string, string>>({});
  const guardar = useGuardar((body: Record<string, string>) => datos(api.PUT('/admin/empresa/integraciones/facturacion', { body: body as never })), {
    invalidar: [['integraciones']],
    exito: 'Credenciales de ERPbo guardadas',
    alTerminar: () => setF({}),
  });
  const quitar = useGuardar(() => datos(api.DELETE('/admin/empresa/integraciones/facturacion')), { invalidar: [['integraciones']], exito: 'Credenciales quitadas' });

  if (!q.data) return null;
  const c = q.data;
  const valor = (k: (typeof CAMPOS_ERPBO)[number]) => f[k] ?? c[k] ?? '';

  return (
    <Panel titulo="Facturación electrónica · ERPbo" subtitulo="Las facturas salen con el NIT de la empresa. La contraseña se guarda encriptada y no se vuelve a mostrar.">
      {c.driver !== 'erpbo' && <Aviso tono="alerta">La plataforma está en modo de facturas simuladas (SIM-…): podés cargar las credenciales, pero no se emiten facturas reales hasta que se active ERPbo.</Aviso>}
      <form
        className="mt-4 space-y-4"
        onSubmit={(ev) => {
          ev.preventDefault();
          const body = { ...Object.fromEntries(CAMPOS_ERPBO.map((k) => [k, valor(k)])), ...(f.password ? { password: f.password } : {}) };
          guardar.mutate(body);
        }}
      >
        <Grilla>
          <Campo etiqueta="NIT de la empresa *" name="nit" required inputMode="numeric" value={valor('nit')} onChange={(e) => setF({ ...f, nit: e.target.value })} error={guardar.errores.nit} />
          <Campo etiqueta="Usuario de ERPbo *" name="usuario" required value={valor('usuario')} onChange={(e) => setF({ ...f, usuario: e.target.value })} error={guardar.errores.usuario} />
          <Campo
            etiqueta={c.password_cargada ? 'Contraseña (cargada)' : 'Contraseña *'}
            name="password"
            type="password"
            autoComplete="new-password"
            placeholder={c.password_cargada ? 'Dejala vacía para mantenerla' : ''}
            value={f.password ?? ''}
            onChange={(e) => setF({ ...f, password: e.target.value })}
            error={guardar.errores.password}
          />
          <Campo etiqueta="IMEI o MAC registrado *" name="imeimac" required value={valor('imeimac')} onChange={(e) => setF({ ...f, imeimac: e.target.value })} error={guardar.errores.imeimac} ayuda="El identificador de equipo que ERPbo tiene registrado para la empresa." />
          <Campo etiqueta="Usuario en la factura (opcional)" name="usuario_factura" value={valor('usuario_factura')} onChange={(e) => setF({ ...f, usuario_factura: e.target.value })} error={guardar.errores.usuario_factura} ayuda="Lo que figura como usuario en cada factura. Si queda vacío, el usuario de ERPbo." />
        </Grilla>
        <p className="text-xs break-all text-tenue">
          Servidor de ERPbo: <code>{c.url}</code>
        </p>
        <div className="flex justify-end gap-2">
          {c.configurada && (
            <Boton type="button" variante="fantasma" icono="delete" cargando={quitar.isPending} onClick={() => confirm('¿Quitar las credenciales de ERPbo? Sin ellas no se emiten facturas.') && quitar.mutate(undefined)}>
              Quitar
            </Boton>
          )}
          <Boton type="submit" icono="save" cargando={guardar.isPending}>
            Guardar
          </Boton>
        </div>
      </form>
    </Panel>
  );
}
