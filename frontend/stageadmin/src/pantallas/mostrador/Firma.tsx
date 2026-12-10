import { useEffect, useRef, useState } from 'react';
import { Boton } from '@comun/ui/basicos';

/**
 * Lienzo para que firme quien retira (mouse, lápiz o dedo). Al soltar devuelve la firma como PNG;
 * "Borrar" la descarta (null).
 */
export function Firma({ onCambiar }: { onCambiar: (f: File | null) => void }) {
  const lienzo = useRef<HTMLCanvasElement>(null);
  const dibujando = useRef(false);
  const [vacia, setVacia] = useState(true);

  useEffect(() => {
    const c = lienzo.current;
    const ctx = c?.getContext('2d');
    if (!c || !ctx) return;
    c.width = c.offsetWidth || 480;
    c.height = c.offsetHeight || 160;
    ctx.lineWidth = 2.5;
    ctx.lineCap = 'round';
    ctx.strokeStyle = '#111827';
  }, []);

  const punto = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const r = e.currentTarget.getBoundingClientRect();
    return [e.clientX - r.left, e.clientY - r.top] as const;
  };
  const empezar = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const ctx = lienzo.current?.getContext('2d');
    if (!ctx) return;
    dibujando.current = true;
    e.currentTarget.setPointerCapture?.(e.pointerId);
    ctx.beginPath();
    ctx.moveTo(...punto(e));
  };
  const mover = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const ctx = lienzo.current?.getContext('2d');
    if (!dibujando.current || !ctx) return;
    ctx.lineTo(...punto(e));
    ctx.stroke();
    setVacia(false);
  };
  const terminar = () => {
    if (!dibujando.current) return;
    dibujando.current = false;
    lienzo.current?.toBlob?.((b) => b && onCambiar(new File([b], 'firma.png', { type: 'image/png' })), 'image/png');
  };
  const borrar = () => {
    const c = lienzo.current;
    c?.getContext('2d')?.clearRect(0, 0, c.width, c.height);
    setVacia(true);
    onCambiar(null);
  };

  return (
    <div className="space-y-1">
      <div className="flex items-center justify-between">
        <span className="text-sm font-medium">Firma de quien retira</span>
        {!vacia && (
          <Boton type="button" variante="fantasma" icono="ink_eraser" onClick={borrar}>
            Borrar
          </Boton>
        )}
      </div>
      <canvas
        ref={lienzo}
        aria-label="Firma de quien retira"
        className="h-40 w-full touch-none rounded-marca border border-dashed border-borde bg-white"
        onPointerDown={empezar}
        onPointerMove={mover}
        onPointerUp={terminar}
        onPointerLeave={terminar}
      />
      {vacia && <span className="text-xs text-tenue">Firmá dentro del recuadro.</span>}
    </div>
  );
}
