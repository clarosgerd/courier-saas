import { useState, type FormEvent } from 'react';
import { Link } from 'react-router';
import { api, datos, ErrorApi } from '@/api/cliente';
import { useSesion, type SesionNueva } from '@/auth/sesion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo } from '@comun/ui/basicos';
import { nombreEquipo } from './Ingreso';
import { ElegirTipo, erroresPorCampo, FormCodigo, mensajeError, PantallaAcceso, type CodigoEnviado, type TipoCuenta } from './comun';

const VACIO = { nombre: '', carnet: '', complemento: '', razon_social: '', nit: '', nombre_administrador: '', cargo: '', celular: '', email: '' };

/**
 * CLI-02 · Registro de cliente: persona (nombre, carnet) o empresa (razón social, NIT y quién la
 * administra), celular verificado con un código por WhatsApp. Según la empresa, la cuenta queda
 * activa o pendiente de aprobación (entonces solo puede cotizar).
 */
export function Registro() {
  const { iniciar } = useSesion();
  const avisar = useAviso();
  const [tipo, setTipo] = useState<TipoCuenta>('PERSONA');
  const [d, setD] = useState(VACIO);
  const [acepta, setAcepta] = useState(false);
  const [enviado, setEnviado] = useState<CodigoEnviado | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [existente, setExistente] = useState(false);
  const [errores, setErrores] = useState<Record<string, string>>({});
  const [enviando, setEnviando] = useState(false);

  const cuerpo = () => {
    const comunes = { tipo, celular: d.celular, email: d.email || null, acepta_terminos: acepta };
    return tipo === 'PERSONA'
      ? { ...comunes, nombre: d.nombre, carnet: d.carnet, complemento: d.complemento || null }
      : { ...comunes, razon_social: d.razon_social, nit: d.nit, nombre_administrador: d.nombre_administrador, cargo: d.cargo || null };
  };

  const pedirCodigo = async () => {
    setEnviado((await datos(api.POST('/cli/registro', { body: cuerpo() as never }))) as CodigoEnviado);
  };

  const enviar = async (e: FormEvent) => {
    e.preventDefault();
    setError(null);
    setErrores({});
    setExistente(false);
    setEnviando(true);
    try {
      await pedirCodigo();
    } catch (err) {
      const campos = erroresPorCampo(err);
      setErrores(campos);
      setExistente(err instanceof ErrorApi && err.codigo === 'CUENTA_EXISTENTE');
      setError(Object.keys(campos).length ? null : mensajeError(err));
    } finally {
      setEnviando(false);
    }
  };

  const verificar = async (codigo: string) => {
    const r = (await datos(api.POST('/cli/registro/verificar', { body: { solicitud: enviado!.solicitud, codigo, equipo: nombreEquipo() } as never }))) as unknown as SesionNueva;
    iniciar(r);
    avisar(r.cliente.estado === 'ACTIVO' ? `¡Bienvenido, ${r.usuario.nombre.split(' ')[0]}!` : 'Recibimos tu solicitud');
  };

  const cambiar = (k: keyof typeof VACIO) => (e: { target: { value: string } }) => setD({ ...d, [k]: e.target.value });

  if (enviado)
    return (
      <PantallaAcceso titulo="Verifica tu celular">
        <FormCodigo enviado={enviado} textoBoton="Crear cuenta" onVerificar={verificar} onReenviar={pedirCodigo} onVolver={() => setEnviado(null)} />
      </PantallaAcceso>
    );

  return (
    <PantallaAcceso titulo="Crea tu cuenta" subtitulo="Envía, sigue y paga tus envíos en línea" ancho="max-w-lg">
      <form onSubmit={enviar} className="space-y-4">
        <ElegirTipo valor={tipo} onChange={setTipo} />
        {error && (
          <Aviso>
            {error}{' '}
            {existente && (
              <Link to="/ingreso" className="font-semibold underline">
                Ingresa
              </Link>
            )}
          </Aviso>
        )}
        {tipo === 'PERSONA' ? (
          <>
            <Campo etiqueta="Nombre completo" name="nombre" required value={d.nombre} onChange={cambiar('nombre')} error={errores.nombre} autoComplete="name" />
            <div className="grid grid-cols-[1fr_7rem] gap-3">
              <Campo etiqueta="Carnet de identidad" name="carnet" required value={d.carnet} onChange={cambiar('carnet')} error={errores.carnet} />
              <Campo etiqueta="Complemento" name="complemento" value={d.complemento} onChange={cambiar('complemento')} error={errores.complemento} maxLength={5} />
            </div>
          </>
        ) : (
          <>
            <Campo etiqueta="Razón social" name="razon_social" required value={d.razon_social} onChange={cambiar('razon_social')} error={errores.razon_social} autoComplete="organization" />
            <Campo etiqueta="NIT" name="nit" required value={d.nit} onChange={cambiar('nit')} error={errores.nit} inputMode="numeric" />
            <div className="grid gap-3 sm:grid-cols-2">
              <Campo
                etiqueta="Quién administra la cuenta"
                name="nombre_administrador"
                required
                value={d.nombre_administrador}
                onChange={cambiar('nombre_administrador')}
                error={errores.nombre_administrador}
                autoComplete="name"
              />
              <Campo etiqueta="Cargo" name="cargo" value={d.cargo} onChange={cambiar('cargo')} error={errores.cargo} />
            </div>
          </>
        )}
        <div className="grid gap-3 sm:grid-cols-2">
          <Campo
            etiqueta="Celular (WhatsApp)"
            name="celular"
            type="tel"
            required
            value={d.celular}
            onChange={cambiar('celular')}
            error={errores.celular}
            autoComplete="tel"
            placeholder="+591 7xxxxxxx"
          />
          <Campo
            etiqueta={tipo === 'PERSONA' ? 'Correo (opcional)' : 'Correo corporativo'}
            name="email"
            type="email"
            required={tipo === 'CORPORATIVO'}
            value={d.email}
            onChange={cambiar('email')}
            error={errores.email}
            autoComplete="email"
          />
        </div>
        <label className="flex items-start gap-2 text-sm">
          <input type="checkbox" checked={acepta} onChange={(e) => setAcepta(e.target.checked)} className="mt-0.5 size-4 accent-[var(--brand-primary)]" />
          <span>
            Acepto los términos y condiciones del servicio
            {errores.acepta_terminos && <span className="block text-xs text-peligro">{errores.acepta_terminos}</span>}
          </span>
        </label>
        <Boton type="submit" cargando={enviando} className="w-full py-3">
          Crear cuenta
        </Boton>
      </form>
      <p className="text-center text-sm text-tenue">
        ¿Ya tienes cuenta?{' '}
        <Link to="/ingreso" className="font-semibold text-marca-texto hover:underline">
          Ingresa
        </Link>
      </p>
    </PantallaAcceso>
  );
}
