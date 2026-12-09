/**
 * Identidad de marca de la empresa (ADM-25), publicada en `GET /api/web/inicio` (público: sirve
 * también para la pantalla de ingreso). Se aplica como variables CSS; el resto de los colores
 * (estados, neutros) son los tokens fijos del sistema de diseño.
 */
export type Marca = {
  nombre_comercial: string | null;
  logo_horizontal_url: string | null;
  isotipo_url: string | null;
  favicon_url: string | null;
  fondo_ingreso_url: string | null;
  colores: Record<'primario' | 'secundario' | 'acento', { hex: string; para_textos: string } | null>;
  tipografia: string;
  estilo_bordes: 'RECTO' | 'SUAVE' | 'REDONDEADO';
};

const FUENTES: Record<string, string> = {
  INTER: 'Inter',
  ROBOTO: 'Roboto',
  POPPINS: 'Poppins',
  MONTSERRAT: 'Montserrat',
  OPEN_SANS: 'Open Sans',
  LATO: 'Lato',
  NUNITO: 'Nunito',
  SOURCE_SANS: 'Source Sans 3',
};

const RADIOS = { RECTO: '2px', SUAVE: '8px', REDONDEADO: '14px' } as const;

export async function cargarMarca(): Promise<Marca | null> {
  try {
    const r = await fetch('/api/web/inicio', { headers: { Accept: 'application/json' } });
    if (!r.ok) return null;
    return ((await r.json()).data?.marca as Marca) ?? null;
  } catch {
    return null;
  }
}

/** Texto legible sobre el color (blanco o casi negro), por luminancia. */
function textoSobre(hex: string): string {
  const n = parseInt(hex.slice(1), 16);
  const [r, g, b] = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map((c) => {
    const s = c / 255;
    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.4 ? '#1f2933' : '#ffffff';
}

export function aplicarMarca(m: Marca | null, raiz: HTMLElement = document.documentElement): void {
  if (!m) return;
  const p = m.colores.primario;
  if (p) {
    raiz.style.setProperty('--brand-primary', p.hex);
    raiz.style.setProperty('--brand-primary-text', p.para_textos);
    raiz.style.setProperty('--brand-on-primary', textoSobre(p.hex));
  }
  if (m.colores.acento) raiz.style.setProperty('--brand-accent', m.colores.acento.hex);
  raiz.style.setProperty('--brand-radius', RADIOS[m.estilo_bordes] ?? RADIOS.SUAVE);
  const fuente = FUENTES[m.tipografia];
  if (fuente) raiz.style.setProperty('--brand-font', `'${fuente}', system-ui, sans-serif`);
  if (m.favicon_url) {
    let link = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
    if (!link) {
      link = document.createElement('link');
      link.rel = 'icon';
      document.head.appendChild(link);
    }
    link.href = m.favicon_url;
  }
  if (m.nombre_comercial) document.title = `${m.nombre_comercial} · StageADMIN`;
}
