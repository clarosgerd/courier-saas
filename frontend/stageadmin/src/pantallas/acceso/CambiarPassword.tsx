import { useState, type FormEvent } from 'react';
import { api, datos, ErrorApi } from '@/api/cliente';
import { useSesion, type Perfil } from '@/auth/sesion';
import { Aviso, Boton, Campo } from '@comun/ui/basicos';

/** Contraseña temporal (usuario invitado o restablecido): hay que cambiarla antes de seguir. */
export function CambiarPassword() {
  const { actualizar, salir, perfil } = useSesion();
  const [f, setF] = useState({ actual: '', nueva: '', nueva_confirmation: '' });
  const [errores, setErrores] = useState<Record<string, string[]>>({});
  const [error, setError] = useState<string | null>(null);
  const [enviando, setEnviando] = useState(false);

  const enviar = async (e: FormEvent) => {
    e.preventDefault();
    setEnviando(true);
    setErrores({});
    setError(null);
    try {
      actualizar((await datos(api.POST('/password', { body: f }))) as Perfil);
    } catch (err) {
      if (err instanceof ErrorApi && err.status === 422) setErrores(err.campos);
      else setError(err instanceof Error ? err.message : 'No se pudo cambiar.');
    } finally {
      setEnviando(false);
    }
  };
  const campo = (k: keyof typeof f) => ({ name: k, type: 'password', required: true, value: f[k], error: errores[k]?.[0], onChange: (e: React.ChangeEvent<HTMLInputElement>) => setF({ ...f, [k]: e.target.value }) });

  return (
    <div className="grid min-h-screen place-items-center bg-fondo p-4">
      <form onSubmit={enviar} className="w-full max-w-sm space-y-4 rounded-marca border border-borde bg-superficie p-8 shadow-tarjeta">
        <div>
          <h1 className="text-xl font-bold">Elegí tu contraseña</h1>
          <p className="text-sm text-tenue">Hola {perfil?.name}: tu contraseña es temporal. Cambiala para seguir.</p>
        </div>
        {error && <Aviso>{error}</Aviso>}
        <Campo etiqueta="Contraseña actual (temporal)" autoComplete="current-password" {...campo('actual')} />
        <Campo etiqueta="Contraseña nueva" autoComplete="new-password" ayuda="Al menos 10 caracteres, con letras y números." {...campo('nueva')} />
        <Campo etiqueta="Repetila" autoComplete="new-password" {...campo('nueva_confirmation')} />
        <Boton type="submit" cargando={enviando} className="w-full">
          Guardar y entrar
        </Boton>
        <Boton type="button" variante="fantasma" className="w-full" onClick={() => salir()}>
          Salir
        </Boton>
      </form>
    </div>
  );
}
