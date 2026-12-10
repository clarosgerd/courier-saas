import { useState, type FormEvent } from 'react';
import { Link } from 'react-router';
import { api, datos } from '@/api/cliente';
import { useSesion, type SesionNueva } from '@/auth/sesion';
import { Aviso, Boton, Campo } from '@comun/ui/basicos';
import { ElegirTipo, erroresPorCampo, FormCodigo, mensajeError, PantallaAcceso, type CodigoEnviado, type TipoCuenta } from './comun';

/** Nombre del equipo para la lista de sesiones activas (CLI-18). */
export const nombreEquipo = () => {
  const ua = navigator.userAgent;
  const so = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iPhone' : /Windows/.test(ua) ? 'Windows' : /Mac/.test(ua) ? 'Mac' : 'otro equipo';
  return `Navegador en ${so}`;
};

/**
 * CLI-01 · Ingreso con código: carnet (persona) o NIT y usuario (empresa) más el celular → código
 * por WhatsApp → sesión. Sin contraseña.
 */
export function Ingreso() {
  const { iniciar, motivo } = useSesion();
  const [tipo, setTipo] = useState<TipoCuenta>('PERSONA');
  const [d, setD] = useState({ carnet: '', nit: '', usuario: '', celular: '' });
  const [enviado, setEnviado] = useState<CodigoEnviado | null>(null);
  const [error, setError] = useState<string | null>(motivo);
  const [errores, setErrores] = useState<Record<string, string>>({});
  const [enviando, setEnviando] = useState(false);

  const pedirCodigo = async () => {
    const cuerpo = tipo === 'PERSONA' ? { tipo, carnet: d.carnet, celular: d.celular } : { tipo, nit: d.nit, usuario: d.usuario, celular: d.celular };
    setEnviado((await datos(api.POST('/cli/acceso/codigo', { body: cuerpo }))) as CodigoEnviado);
  };

  const enviar = async (e: FormEvent) => {
    e.preventDefault();
    setError(null);
    setErrores({});
    setEnviando(true);
    try {
      await pedirCodigo();
    } catch (err) {
      const campos = erroresPorCampo(err);
      setErrores(campos);
      setError(Object.keys(campos).length ? null : mensajeError(err));
    } finally {
      setEnviando(false);
    }
  };

  const verificar = async (codigo: string, recordar: boolean) => {
    const r = await datos(api.POST('/cli/acceso', { body: { solicitud: enviado!.solicitud, codigo, recordar, equipo: nombreEquipo() } as never }));
    iniciar(r as unknown as SesionNueva);
  };

  const cambiar = (k: keyof typeof d) => (e: { target: { value: string } }) => setD({ ...d, [k]: e.target.value });

  if (enviado)
    return (
      <PantallaAcceso titulo="Ingresa el código">
        <FormCodigo enviado={enviado} recordar onVerificar={verificar} onReenviar={pedirCodigo} onVolver={() => setEnviado(null)} />
      </PantallaAcceso>
    );

  return (
    <PantallaAcceso titulo="Ingresa a tu cuenta" subtitulo="Te enviaremos un código por WhatsApp">
      <form onSubmit={enviar} className="space-y-4">
        <ElegirTipo valor={tipo} onChange={setTipo} />
        {error && <Aviso>{error}</Aviso>}
        {tipo === 'PERSONA' ? (
          <Campo etiqueta="Carnet de identidad" name="carnet" required value={d.carnet} onChange={cambiar('carnet')} error={errores.carnet} placeholder="6543210" />
        ) : (
          <>
            <Campo etiqueta="NIT de la empresa" name="nit" required value={d.nit} onChange={cambiar('nit')} error={errores.nit} inputMode="numeric" />
            <Campo etiqueta="Usuario o correo" name="usuario" required value={d.usuario} onChange={cambiar('usuario')} error={errores.usuario} autoComplete="username" />
          </>
        )}
        <Campo etiqueta="Celular" name="celular" type="tel" required value={d.celular} onChange={cambiar('celular')} error={errores.celular} placeholder="+591 7xxxxxxx" autoComplete="tel" />
        <Boton type="submit" cargando={enviando} icono="chat" className="w-full py-3">
          Enviar código
        </Boton>
      </form>
      <p className="text-center text-sm text-tenue">
        ¿No tienes cuenta?{' '}
        <Link to="/registro" className="font-semibold text-marca-texto hover:underline">
          Regístrate
        </Link>
      </p>
    </PantallaAcceso>
  );
}
