import type { ReactNode, Ref, SelectHTMLAttributes, TextareaHTMLAttributes } from 'react';

const base = 'block w-full rounded-marca border bg-superficie px-3 py-2 outline-none focus:ring-2 focus:ring-marca/30';

export function Selector({
  etiqueta,
  error,
  opciones,
  vacio,
  ...props
}: SelectHTMLAttributes<HTMLSelectElement> & { etiqueta: string; error?: string; opciones: { valor: string | number; texto: string }[]; vacio?: string }) {
  const id = props.id ?? props.name;
  return (
    <label className="block space-y-1" htmlFor={id}>
      <span className="text-sm font-medium">{etiqueta}</span>
      <select id={id} {...props} aria-invalid={!!error} className={`${base} ${error ? 'border-peligro' : 'border-borde'}`}>
        {vacio !== undefined && <option value="">{vacio}</option>}
        {opciones.map((o) => (
          <option key={o.valor} value={o.valor}>
            {o.texto}
          </option>
        ))}
      </select>
      {error && <span className="text-xs text-peligro">{error}</span>}
    </label>
  );
}

export function AreaTexto({ etiqueta, error, ...props }: TextareaHTMLAttributes<HTMLTextAreaElement> & { etiqueta: string; error?: string; ref?: Ref<HTMLTextAreaElement> }) {
  const id = props.id ?? props.name;
  return (
    <label className="block space-y-1" htmlFor={id}>
      <span className="text-sm font-medium">{etiqueta}</span>
      <textarea id={id} rows={3} {...props} className={`${base} ${error ? 'border-peligro' : 'border-borde'}`} />
      {error && <span className="text-xs text-peligro">{error}</span>}
    </label>
  );
}

/** Interruptor sí/no. */
export function Interruptor({ etiqueta, ayuda, checked, onChange, name }: { etiqueta: string; ayuda?: string; checked: boolean; onChange: (v: boolean) => void; name?: string }) {
  return (
    <label className="flex cursor-pointer items-start gap-3">
      <input type="checkbox" name={name} className="peer sr-only" checked={checked} onChange={(e) => onChange(e.target.checked)} />
      <span className="relative mt-0.5 h-5 w-9 shrink-0 rounded-full bg-borde transition peer-checked:bg-marca peer-focus-visible:ring-2 peer-focus-visible:ring-marca/40 after:absolute after:top-0.5 after:left-0.5 after:size-4 after:rounded-full after:bg-white after:transition peer-checked:after:translate-x-4" />
      <span>
        <span className="text-sm font-medium">{etiqueta}</span>
        {ayuda && <small className="block text-xs text-tenue">{ayuda}</small>}
      </span>
    </label>
  );
}

export function Grilla({ children, columnas = 2 }: { children: ReactNode; columnas?: 2 | 3 | 4 }) {
  const c = { 2: 'sm:grid-cols-2', 3: 'sm:grid-cols-3', 4: 'sm:grid-cols-2 lg:grid-cols-4' }[columnas];
  return <div className={`grid gap-4 ${c}`}>{children}</div>;
}
