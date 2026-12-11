import { useState, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { FormCodigo, mensajeError, type CodigoEnviado } from '@/pantallas/acceso/comun';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';

type DatosPerfil = paths['/cli/perfil']['get']['responses']['200']['content']['application/json']['data'];

const MODALIDAD: Record<string, string> = { CREDITO: 'A crédito', PREPAGO: 'De contado', CONTADO: 'De contado' };

/** Mis datos y, para el administrador, los de la cuenta y la factura. El celular se cambia con un código al nuevo. */
export function MiCuenta() {
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['perfil'], queryFn: async () => (await datos(api.GET('/cli/perfil'))).data as DatosPerfil });
  const [form, setForm] = useState({ nombre: '', email: '', cargo: '', cuenta_email: '', razon_social: '', nit: '' });
  const [cambiandoCelular, setCambiandoCelular] = useState(false);

  const [cargado, setCargado] = useState<DatosPerfil>();
  if (q.data && q.data !== cargado) {
    // Al llegar (o volver a llegar) los datos, el formulario arranca con ellos.
    const { usuario: u, cuenta: c, factura: f } = q.data;
    setCargado(q.data);
    setForm({ nombre: u.nombre ?? '', email: u.email ?? '', cargo: u.cargo ?? '', cuenta_email: c.email ?? '', razon_social: f.razon_social ?? '', nit: f.nit_ci ?? '' });
  }

  const guardar = useGuardar(
    async () => {
      const admin = q.data!.usuario.es_admin;
      const corporativo = q.data!.cuenta.tipo_persona === 'CORPORATIVO';
      const cuerpo = {
        nombre: form.nombre,
        email: form.email || null,
        cargo: form.cargo || null,
        ...(admin ? { cuenta: { email: form.cuenta_email || null, razon_social: form.razon_social || null, ...(corporativo ? {} : { nit: form.nit || null }) } } : {}),
      };
      return datos(api.PATCH('/cli/perfil', { body: cuerpo as never }));
    },
    {
      exito: 'Guardamos tus datos',
      alTerminar: (r) => {
        qc.setQueryData(['perfil'], (r as { data: DatosPerfil }).data);
        qc.invalidateQueries({ queryKey: ['me'] });
      },
    },
  );

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const { usuario, cuenta } = q.data;
  const corporativo = cuenta.tipo_persona === 'CORPORATIVO';
  const e = guardar.errores;
  const poner = (k: keyof typeof form) => (ev: { target: { value: string } }) => setForm({ ...form, [k]: ev.target.value });
  const enviar = (ev: FormEvent) => {
    ev.preventDefault();
    guardar.mutate(undefined);
  };

  return (
    <>
      <form onSubmit={enviar} className="space-y-5">
        {corporativo && (
          <div className="flex items-center gap-4 rounded-marca border border-borde bg-superficie p-4 shadow-tarjeta">
            <span className="grid size-12 place-items-center rounded-marca bg-marca/10 text-marca-texto">
              <Icono nombre="key" className="text-2xl" />
            </span>
            <div className="min-w-0 flex-1">
              <small className="text-xs font-semibold tracking-wider text-tenue">LLAVE DE LA CUENTA</small>
              <b className="block">NIT {q.data.factura.nit_ci}</b>
              <small className="text-tenue">Todos los usuarios operan bajo el mismo NIT y comparten direcciones, destinatarios y cuenta corriente.</small>
            </div>
            <Insignia tono="verde">Corporativa</Insignia>
          </div>
        )}

        <Panel titulo="Mis datos" accion={<Insignia tono="gris">{MODALIDAD[cuenta.modalidad_pago] ?? cuenta.modalidad_pago}</Insignia>}>
          <Grilla>
            <Campo etiqueta="Nombre" name="nombre" value={form.nombre} onChange={poner('nombre')} error={e.nombre} />
            <Campo etiqueta="Correo" name="email" type="email" value={form.email} onChange={poner('email')} error={e.email} />
            <Campo etiqueta="Cargo" name="cargo" value={form.cargo} onChange={poner('cargo')} error={e.cargo} />
            <div>
              <span className="mb-1 block text-sm font-medium">Celular</span>
              <div className="flex items-center justify-between gap-2 rounded-marca border border-borde bg-fondo px-3 py-2 text-sm">
                <span>{usuario.celular ?? '—'}</span>
                <button type="button" className="font-semibold text-marca-texto hover:underline" onClick={() => setCambiandoCelular(true)}>
                  Cambiar
                </button>
              </div>
              <small className="text-xs text-tenue">Con él ingresas: te mandamos el código por WhatsApp.</small>
            </div>
            {usuario.usuario && <Campo etiqueta="Usuario de ingreso" name="usuario" value={usuario.usuario} disabled />}
          </Grilla>
        </Panel>

        {usuario.es_admin ? (
          <Panel titulo="Datos de la cuenta y la factura">
            <Grilla>
              <Campo etiqueta="Correo de la cuenta" name="cuenta_email" type="email" value={form.cuenta_email} onChange={poner('cuenta_email')} error={e['cuenta.email']} />
              <Campo etiqueta="Razón social" name="razon_social" value={form.razon_social} onChange={poner('razon_social')} error={e['cuenta.razon_social']} />
              <Campo
                etiqueta={corporativo ? 'NIT' : 'NIT o CI para la factura'}
                name="nit"
                value={form.nit}
                onChange={poner('nit')}
                disabled={corporativo}
                error={e['cuenta.nit']}
                ayuda={corporativo ? 'El NIT es la llave de la cuenta: para cambiarlo, habla con la empresa.' : undefined}
              />
            </Grilla>
          </Panel>
        ) : (
          <Panel titulo="Datos para tu factura">
            <p className="text-sm">
              {q.data.factura.razon_social} · NIT/CI {q.data.factura.nit_ci ?? '—'}
            </p>
            <small className="text-tenue">Los cambia el administrador de la cuenta.</small>
          </Panel>
        )}

        <div className="flex justify-end">
          <Boton type="submit" icono="save" cargando={guardar.isPending}>
            Guardar cambios
          </Boton>
        </div>
      </form>

      {cambiandoCelular && (
        <CambiarCelular
          onCerrar={() => setCambiandoCelular(false)}
          onListo={(p) => {
            qc.setQueryData(['perfil'], p);
            qc.invalidateQueries({ queryKey: ['me'] });
            setCambiandoCelular(false);
          }}
        />
      )}
    </>
  );
}

/** Paso 1: el celular nuevo; paso 2: el código que le llegó por WhatsApp. */
function CambiarCelular({ onCerrar, onListo }: { onCerrar: () => void; onListo: (p: DatosPerfil) => void }) {
  const [celular, setCelular] = useState('');
  const [enviado, setEnviado] = useState<CodigoEnviado | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [enviando, setEnviando] = useState(false);

  const pedir = async () => (await datos(api.POST('/cli/perfil/celular', { body: { celular } as never }))) as unknown as CodigoEnviado;
  const enviarCelular = async (ev: FormEvent) => {
    ev.preventDefault();
    setError(null);
    setEnviando(true);
    try {
      setEnviado(await pedir());
    } catch (err) {
      setError(mensajeError(err));
    } finally {
      setEnviando(false);
    }
  };

  return (
    <Modal abierto titulo="Cambiar celular" onCerrar={onCerrar}>
      {enviado ? (
        <FormCodigo
          enviado={enviado}
          textoBoton="Confirmar"
          onVolver={() => setEnviado(null)}
          onReenviar={async () => setEnviado(await pedir())}
          onVerificar={async (codigo) => {
            const r = (await datos(api.POST('/cli/perfil/celular/verificar', { body: { solicitud: enviado.solicitud, codigo } as never }))) as unknown as { data: DatosPerfil };
            onListo(r.data);
          }}
        />
      ) : (
        <form onSubmit={enviarCelular} className="space-y-4">
          <p className="text-sm text-tenue">Te mandamos un código por WhatsApp al celular nuevo para confirmarlo.</p>
          <Campo etiqueta="Celular nuevo" name="celular_nuevo" inputMode="tel" value={celular} onChange={(ev) => setCelular(ev.target.value)} autoFocus />
          {error && <Aviso>{error}</Aviso>}
          <Boton type="submit" icono="send" cargando={enviando} disabled={celular.trim().length < 7} className="w-full">
            Enviar código
          </Boton>
        </form>
      )}
    </Modal>
  );
}
