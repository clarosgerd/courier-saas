import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode } from 'react';

export function Icono({ nombre, className = '' }: { nombre: string; className?: string }) {
  return (
    <span className={`material-symbols-outlined ${className}`} aria-hidden="true">
      {nombre}
    </span>
  );
}

type Variante = 'primario' | 'secundario' | 'fantasma' | 'peligro';

const VARIANTES: Record<Variante, string> = {
  primario: 'bg-marca text-sobre-marca hover:brightness-95',
  secundario: 'border border-borde bg-superficie text-tinta hover:bg-fondo',
  fantasma: 'text-tenue hover:bg-fondo',
  peligro: 'bg-peligro text-white hover:brightness-95',
};

/** Las clases de un botón, para darle ese aspecto a un enlace (`<Link className={clasesBoton()}>`). */
export const clasesBoton = (variante: Variante = 'primario') =>
  `inline-flex items-center justify-center gap-2 rounded-marca px-4 py-2 text-sm font-semibold transition disabled:opacity-60 ${VARIANTES[variante]}`;

export function Boton({
  variante = 'primario',
  icono,
  cargando,
  children,
  className = '',
  ...props
}: ButtonHTMLAttributes<HTMLButtonElement> & { variante?: Variante; icono?: string; cargando?: boolean }) {
  return (
    <button {...props} disabled={props.disabled || cargando} className={`${clasesBoton(variante)} ${className}`}>
      {cargando ? <Icono nombre="progress_activity" className="animate-spin text-lg" /> : icono && <Icono nombre={icono} className="text-lg" />}
      {children}
    </button>
  );
}

export function Campo({ etiqueta, error, ayuda, ...props }: InputHTMLAttributes<HTMLInputElement> & { etiqueta: string; error?: string; ayuda?: string }) {
  const id = props.id ?? props.name;
  return (
    <label className="block space-y-1" htmlFor={id}>
      <span className="text-sm font-medium text-tinta">{etiqueta}</span>
      <input
        id={id}
        {...props}
        aria-invalid={!!error}
        className={`block w-full rounded-marca border bg-superficie px-3 py-2 outline-none focus:ring-2 focus:ring-marca/30 ${error ? 'border-peligro' : 'border-borde focus:border-marca'}`}
      />
      {error ? <span className="text-xs text-peligro">{error}</span> : ayuda && <span className="text-xs text-tenue">{ayuda}</span>}
    </label>
  );
}

export function Aviso({ tono = 'peligro', children }: { tono?: 'peligro' | 'alerta' | 'info' | 'exito'; children: ReactNode }) {
  const colores = {
    peligro: 'border-peligro/30 bg-peligro/5 text-peligro',
    alerta: 'border-alerta/40 bg-alerta/10 text-tinta',
    info: 'border-info/30 bg-info/5 text-info',
    exito: 'border-exito/30 bg-exito/5 text-exito',
  };
  return (
    <div role="alert" className={`rounded-marca border px-3 py-2 text-sm ${colores[tono]}`}>
      {children}
    </div>
  );
}

export function Panel({ titulo, subtitulo, accion, children, className = '' }: { titulo?: string; subtitulo?: string; accion?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <section className={`rounded-marca border border-borde bg-superficie p-5 shadow-tarjeta ${className}`}>
      {(titulo || accion) && (
        <div className="mb-4 flex items-start justify-between gap-3">
          <div>
            {titulo && <h2 className="text-base font-semibold">{titulo}</h2>}
            {subtitulo && <p className="text-sm text-tenue">{subtitulo}</p>}
          </div>
          {accion}
        </div>
      )}
      {children}
    </section>
  );
}

export function Cargando({ texto = 'Cargando…' }: { texto?: string }) {
  return (
    <div className="flex items-center justify-center gap-2 p-10 text-tenue" role="status">
      <Icono nombre="progress_activity" className="animate-spin text-xl" /> {texto}
    </div>
  );
}

export function Vacio({ icono = 'inbox', texto }: { icono?: string; texto: string }) {
  return (
    <div className="flex flex-col items-center gap-2 py-8 text-center text-tenue">
      <Icono nombre={icono} className="text-3xl" />
      <p className="text-sm">{texto}</p>
    </div>
  );
}
