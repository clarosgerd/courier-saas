import { useState, type FormEvent } from 'react';
import { ErrorApi } from '@/api/cliente';
import { useSesion } from '@/auth/sesion';
import { useMarca } from '@comun/marca/contexto';
import { Aviso, Boton, Campo } from '@comun/ui/basicos';

/** Ingreso del personal de la empresa (correo y contraseña → token). */
export function Ingreso() {
  const { ingresar } = useSesion();
  const marca = useMarca();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [enviando, setEnviando] = useState(false);

  const enviar = async (e: FormEvent) => {
    e.preventDefault();
    setError(null);
    setEnviando(true);
    try {
      await ingresar(email, password);
    } catch (err) {
      setError(err instanceof ErrorApi ? (err.campos.email?.[0] ?? err.message) : 'No pudimos conectar. Revisá tu conexión.');
    } finally {
      setEnviando(false);
    }
  };

  return (
    <div
      className="grid min-h-screen place-items-center bg-fondo bg-cover bg-center p-4"
      style={marca?.fondo_ingreso_url ? { backgroundImage: `url(${marca.fondo_ingreso_url})` } : undefined}
    >
      <form onSubmit={enviar} className="w-full max-w-sm space-y-5 rounded-marca border border-borde bg-superficie p-8 shadow-tarjeta">
        <div className="space-y-2 text-center">
          {marca?.logo_horizontal_url ? (
            <img src={marca.logo_horizontal_url} alt={marca.nombre_comercial ?? ''} className="mx-auto h-12 object-contain" />
          ) : (
            <b className="text-xl text-marca-texto">{marca?.nombre_comercial ?? 'StageADMIN'}</b>
          )}
          <p className="text-sm text-tenue">Administración de la empresa</p>
        </div>
        {error && <Aviso>{error}</Aviso>}
        <Campo etiqueta="Correo" name="email" type="email" autoComplete="username" required value={email} onChange={(e) => setEmail(e.target.value)} />
        <Campo etiqueta="Contraseña" name="password" type="password" autoComplete="current-password" required value={password} onChange={(e) => setPassword(e.target.value)} />
        <Boton type="submit" cargando={enviando} className="w-full">
          Ingresar
        </Boton>
      </form>
    </div>
  );
}
