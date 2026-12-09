/** Gráficos livianos en SVG/CSS (sin librería), con el estilo del prototipo. */

export function LineaComparada({ puntos, etiquetas }: { puntos: { actual: number; anterior: number }[]; etiquetas: string[] }) {
  const W = 700;
  const H = 220;
  const max = Math.max(1, ...puntos.flatMap((p) => [p.actual, p.anterior]));
  const x = (i: number) => (puntos.length <= 1 ? W / 2 : (i / (puntos.length - 1)) * W);
  const y = (v: number) => H - 10 - (v / max) * (H - 30);
  const linea = (k: 'actual' | 'anterior') => puntos.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(p[k]).toFixed(1)}`).join(' ');
  const area = `${linea('actual')} L${W},${H} L0,${H} Z`;
  const marcas = [max, Math.round(max / 2), 0];

  return (
    <div className="flex gap-3">
      <div className="flex flex-col justify-between py-1 text-right text-xs text-tenue">
        {marcas.map((m) => (
          <span key={m}>{m.toLocaleString('es-BO')}</span>
        ))}
      </div>
      <div className="flex-1">
        <svg viewBox={`0 0 ${W} ${H}`} preserveAspectRatio="none" className="h-56 w-full" role="img" aria-label="Envíos por día comparados con el período anterior">
          <path d={area} className="fill-marca/10" />
          <path d={linea('anterior')} className="fill-none stroke-tenue/50" strokeWidth={2} strokeDasharray="6 6" vectorEffect="non-scaling-stroke" />
          <path d={linea('actual')} className="fill-none stroke-marca" strokeWidth={3} vectorEffect="non-scaling-stroke" />
        </svg>
        <div className="mt-1 flex justify-between text-xs text-tenue">
          {etiquetas.map((e, i) => (
            <span key={`${e}-${i}`}>{e}</span>
          ))}
        </div>
      </div>
    </div>
  );
}

export function Barras({ filas, formato = (v) => String(v), numerado }: { filas: { etiqueta: string; valor: number; texto?: string }[]; formato?: (v: number) => string; numerado?: boolean }) {
  const max = Math.max(1, ...filas.map((f) => f.valor));
  return (
    <ul className="space-y-3">
      {filas.map((f, i) => (
        <li key={f.etiqueta} className="grid grid-cols-[auto_minmax(0,9rem)_1fr_auto] items-center gap-3 text-sm">
          <span className="w-4 text-tenue">{numerado ? i + 1 : ''}</span>
          <b className="truncate font-medium">{f.etiqueta}</b>
          <i className="h-2 overflow-hidden rounded-full bg-fondo">
            <em className="block h-full rounded-full bg-marca" style={{ width: `${(f.valor / max) * 100}%` }} />
          </i>
          <strong className="text-right">{f.texto ?? formato(f.valor)}</strong>
        </li>
      ))}
    </ul>
  );
}
