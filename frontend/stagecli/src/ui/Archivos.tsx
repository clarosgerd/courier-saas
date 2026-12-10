import { useRef } from 'react';
import { Icono } from '@comun/ui/basicos';

const tamano = (b: number) => (b >= 1_048_576 ? `${(b / 1_048_576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);

/** Elegir varios archivos (fotos o documentos): la lista con su tamaño y "Quitar"; respeta el máximo. */
export function ElegirArchivos({
  etiqueta,
  ayuda,
  aceptar,
  maximo,
  archivos,
  onChange,
  error,
}: {
  etiqueta: string;
  ayuda?: string;
  aceptar: string;
  maximo: number;
  archivos: File[];
  onChange: (f: File[]) => void;
  error?: string;
}) {
  const ref = useRef<HTMLInputElement>(null);
  const lleno = archivos.length >= maximo;
  return (
    <div>
      <span className="mb-1 block text-sm font-medium">{etiqueta}</span>
      {ayuda && <p className="mb-2 text-xs text-tenue">{ayuda}</p>}
      {archivos.length > 0 && (
        <ul className="mb-2 space-y-1 text-sm">
          {archivos.map((f, i) => (
            <li key={`${f.name}-${i}`} className="flex items-center gap-2 rounded-marca bg-fondo px-3 py-1.5">
              <Icono nombre={f.type.startsWith('image/') ? 'image' : 'description'} className="text-tenue" />
              <span className="min-w-0 flex-1 truncate">{f.name}</span>
              <small className="text-tenue">{tamano(f.size)}</small>
              <button type="button" className="text-tenue hover:text-peligro" aria-label={`Quitar ${f.name}`} onClick={() => onChange(archivos.filter((_, j) => j !== i))}>
                <Icono nombre="close" />
              </button>
            </li>
          ))}
        </ul>
      )}
      <label
        className={`inline-flex cursor-pointer items-center gap-2 rounded-marca border border-dashed border-borde px-3 py-2 text-sm font-medium hover:border-marca ${lleno ? 'pointer-events-none opacity-50' : ''}`}
      >
        <Icono nombre="attach_file" />
        {lleno ? `Máximo ${maximo}` : 'Agregar'}
        <input
          ref={ref}
          type="file"
          multiple
          accept={aceptar}
          aria-label={etiqueta}
          className="sr-only"
          disabled={lleno}
          onChange={(e) => {
            onChange([...archivos, ...Array.from(e.target.files ?? [])].slice(0, maximo));
            if (ref.current) ref.current.value = '';
          }}
        />
      </label>
      {error && <p className="mt-1 text-xs text-peligro">{error}</p>}
    </div>
  );
}

/** El primer error de un campo o de sus elementos (`fotos`, `fotos.0`…). */
export const errorDe = (errores: Record<string, string>, campo: string) => errores[campo] ?? Object.entries(errores).find(([k]) => k.startsWith(`${campo}.`))?.[1];
