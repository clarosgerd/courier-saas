import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { ErrorApi } from '@/api/cliente';
import { useMarca } from '@comun/marca/contexto';
import { Aviso, Boton, Icono } from '@comun/ui/basicos';

/** Lo que devuelven `/cli/acceso/codigo` y `/cli/registro`: a dónde fue el código y cuándo se puede pedir otro. */
export type CodigoEnviado = { solicitud: string; enviado_a: string; reenviar_en: number; vence_en: number };

export type TipoCuenta = 'PERSONA' | 'CORPORATIVO';

/** Marco de las pantallas de ingreso y registro: fondo y logo de la empresa (ADM-25). */
export function PantallaAcceso({ titulo, subtitulo, children, ancho = 'max-w-md' }: { titulo: string; subtitulo?: string; children: ReactNode; ancho?: string }) {
  const marca = useMarca();
  return (
    <div className="grid min-h-screen place-items-center bg-fondo bg-cover bg-center p-4" style={marca?.fondo_ingreso_url ? { backgroundImage: `url(${marca.fondo_ingreso_url})` } : undefined}>
      <div className={`w-full ${ancho} space-y-5 rounded-marca border border-borde bg-superficie p-6 shadow-tarjeta sm:p-8`}>
        <div className="space-y-2 text-center">
          {marca?.logo_horizontal_url ? (
            <img src={marca.logo_horizontal_url} alt={marca.nombre_comercial ?? ''} className="mx-auto h-12 object-contain" />
          ) : (
            <b className="text-xl text-marca-texto">{marca?.nombre_comercial ?? 'StageCLI'}</b>
          )}
          <h1 className="text-lg font-semibold">{titulo}</h1>
          {subtitulo && <p className="text-sm text-tenue">{subtitulo}</p>}
        </div>
        {children}
      </div>
    </div>
  );
}

/** Persona / Empresa: el tipo de cuenta, como dos pestañas. */
export function ElegirTipo({ valor, onChange }: { valor: TipoCuenta; onChange: (t: TipoCuenta) => void }) {
  const opciones: [TipoCuenta, string, string][] = [
    ['PERSONA', 'Persona', 'person'],
    ['CORPORATIVO', 'Empresa', 'apartment'],
  ];
  return (
    <div className="grid grid-cols-2 gap-1 rounded-marca bg-fondo p-1" role="radiogroup" aria-label="Tipo de cuenta">
      {opciones.map(([t, texto, icono]) => (
        <button
          key={t}
          type="button"
          role="radio"
          aria-checked={valor === t}
          onClick={() => onChange(t)}
          className={`flex items-center justify-center gap-2 rounded-marca py-2 text-sm ${valor === t ? 'bg-superficie font-semibold text-marca-texto shadow-tarjeta' : 'text-tenue'}`}
        >
          <Icono nombre={icono} /> {texto}
        </button>
      ))}
    </div>
  );
}

/** Mensaje de un error de la API para mostrar arriba del formulario. */
export const mensajeError = (e: unknown) => (e instanceof ErrorApi ? e.message : 'No pudimos conectar. Revisa tu conexión.');

/** Errores 422 por campo (el primero de cada uno). */
export const erroresPorCampo = (e: unknown): Record<string, string> => (e instanceof ErrorApi ? Object.fromEntries(Object.entries(e.campos).map(([k, v]) => [k, v[0]])) : {});

/** Segundos que faltan para poder pedir otro código ("Reenviar en 0:45"). */
function useCuentaRegresiva(desde: number, reinicio: unknown) {
  const [quedan, setQuedan] = useState(desde);
  useEffect(() => {
    const fin = Date.now() + desde * 1000;
    const tic = () => setQuedan(Math.max(0, Math.ceil((fin - Date.now()) / 1000)));
    tic();
    const t = setInterval(tic, 1000);
    return () => clearInterval(t);
  }, [desde, reinicio]);
  return quedan;
}

const reloj = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;

/**
 * Paso 2 del ingreso y del registro: el código de 6 dígitos que llegó por WhatsApp. `recordar`
 * (solo en el ingreso) muestra "Recordarme en este equipo".
 */
export function FormCodigo({
  enviado,
  onVerificar,
  onReenviar,
  onVolver,
  recordar,
  textoBoton = 'Ingresar',
}: {
  enviado: CodigoEnviado;
  onVerificar: (codigo: string, recordar: boolean) => Promise<void>;
  onReenviar: () => Promise<void>;
  onVolver: () => void;
  recordar?: boolean;
  textoBoton?: string;
}) {
  const [codigo, setCodigo] = useState('');
  const [recordarme, setRecordarme] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [enviando, setEnviando] = useState(false);
  const [reenviando, setReenviando] = useState(false);
  const quedan = useCuentaRegresiva(enviado.reenviar_en, enviado.solicitud);

  const verificar = async (e: FormEvent) => {
    e.preventDefault();
    setError(null);
    setEnviando(true);
    try {
      await onVerificar(codigo, recordarme);
    } catch (err) {
      setError(erroresPorCampo(err).codigo ?? mensajeError(err));
      setCodigo('');
    } finally {
      setEnviando(false);
    }
  };

  const reenviar = async () => {
    setError(null);
    setReenviando(true);
    try {
      await onReenviar();
    } catch (err) {
      setError(mensajeError(err));
    } finally {
      setReenviando(false);
    }
  };

  return (
    <form onSubmit={verificar} className="space-y-4">
      <p className="text-center text-sm text-tenue">
        Te enviamos un código por WhatsApp al <b className="text-tinta">{enviado.enviado_a}</b>
      </p>
      {error && <Aviso>{error}</Aviso>}
      <label className="block space-y-1">
        <span className="text-sm font-medium">Código de 6 dígitos</span>
        <input
          value={codigo}
          onChange={(e) => setCodigo(e.target.value.replace(/\D/g, '').slice(0, 6))}
          inputMode="numeric"
          autoComplete="one-time-code"
          autoFocus
          required
          pattern="\d{6}"
          aria-label="Código"
          className="block w-full rounded-marca border border-borde bg-superficie px-3 py-3 text-center text-2xl tracking-[0.5em] outline-none focus:border-marca focus:ring-2 focus:ring-marca/30"
        />
      </label>
      {recordar && (
        <label className="flex items-center gap-2 text-sm">
          <input type="checkbox" checked={recordarme} onChange={(e) => setRecordarme(e.target.checked)} className="size-4 accent-[var(--brand-primary)]" />
          Recordarme en este equipo
        </label>
      )}
      <Boton type="submit" cargando={enviando} disabled={codigo.length !== 6} className="w-full py-3">
        {textoBoton}
      </Boton>
      <div className="flex items-center justify-between text-sm">
        <button type="button" onClick={onVolver} className="text-tenue hover:text-tinta">
          ← Cambiar datos
        </button>
        {quedan > 0 ? (
          <span className="text-tenue">Reenviar en {reloj(quedan)}</span>
        ) : (
          <button type="button" onClick={reenviar} disabled={reenviando} className="font-semibold text-marca-texto hover:underline">
            Reenviar código
          </button>
        )}
      </div>
    </form>
  );
}
