import { Boton } from './basicos';
import { entero } from './formato';

/** "N registros · Página 2 de 5 ‹ ›" (solo si hay más de una página). */
export function Paginador({ meta, pagina, onPagina, nombre }: { meta: { current_page: number; last_page: number; total: number }; pagina: number; onPagina: (p: number) => void; nombre: string }) {
  if (meta.last_page <= 1) return null;
  return (
    <div className="mt-4 flex items-center justify-between text-sm text-tenue">
      <span>
        {entero(meta.total)} {nombre}
      </span>
      <div className="flex items-center gap-2">
        <Boton variante="secundario" icono="chevron_left" disabled={pagina <= 1} onClick={() => onPagina(pagina - 1)} aria-label="Página anterior" />
        <span>
          Página {meta.current_page} de {meta.last_page}
        </span>
        <Boton variante="secundario" icono="chevron_right" disabled={pagina >= meta.last_page} onClick={() => onPagina(pagina + 1)} aria-label="Página siguiente" />
      </div>
    </div>
  );
}
