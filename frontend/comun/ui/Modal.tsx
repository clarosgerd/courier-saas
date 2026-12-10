import { useEffect, useRef, type ReactNode } from 'react';
import { Icono } from './basicos';

/** Diálogo modal (o panel lateral con `lateral`), con <dialog> nativo: Esc y foco resueltos. */
export function Modal({
  abierto,
  titulo,
  onCerrar,
  children,
  pie,
  lateral,
  ancho,
}: {
  abierto: boolean;
  titulo: string;
  onCerrar: () => void;
  children: ReactNode;
  pie?: ReactNode;
  lateral?: boolean;
  ancho?: string;
}) {
  const ref = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    const d = ref.current;
    if (!d) return;
    if (abierto && !d.open) d.showModal?.();
    if (!abierto && d.open) d.close?.();
  }, [abierto]);

  if (!abierto) return null;
  return (
    <dialog
      ref={ref}
      open={typeof HTMLDialogElement === 'undefined' || !HTMLDialogElement.prototype.showModal ? true : undefined}
      onCancel={(e) => {
        e.preventDefault();
        onCerrar();
      }}
      aria-label={titulo}
      className={`m-0 max-h-none bg-transparent p-0 backdrop:bg-tinta/40 ${lateral ? `ml-auto h-full w-full ${ancho ?? 'max-w-xl'}` : `mx-auto mt-[8vh] w-full ${ancho ?? 'max-w-lg'}`}`}
    >
      <div className={`flex flex-col bg-superficie shadow-xl ${lateral ? 'h-full' : 'max-h-[84vh] rounded-marca'}`}>
        <header className="flex items-center justify-between border-b border-borde px-5 py-4">
          <h2 className="text-lg font-semibold">{titulo}</h2>
          <button onClick={onCerrar} className="rounded-marca p-1 text-tenue hover:bg-fondo" aria-label="Cerrar">
            <Icono nombre="close" />
          </button>
        </header>
        <div className="flex-1 space-y-4 overflow-y-auto px-5 py-4">{children}</div>
        {pie && <footer className="flex justify-end gap-2 border-t border-borde px-5 py-3">{pie}</footer>}
      </div>
    </dialog>
  );
}
