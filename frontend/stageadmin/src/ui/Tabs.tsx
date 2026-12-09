export function Pestanas<T extends string>({ pestanas, actual, onCambiar }: { pestanas: { valor: T; texto: string; icono?: string }[]; actual: T; onCambiar: (v: T) => void }) {
  return (
    <div role="tablist" className="mb-5 flex gap-1 border-b border-borde">
      {pestanas.map((p) => (
        <button
          key={p.valor}
          role="tab"
          aria-selected={actual === p.valor}
          onClick={() => onCambiar(p.valor)}
          className={`-mb-px border-b-2 px-4 py-2 text-sm font-medium ${actual === p.valor ? 'border-marca text-marca-texto' : 'border-transparent text-tenue hover:text-tinta'}`}
        >
          {p.texto}
        </button>
      ))}
    </div>
  );
}
