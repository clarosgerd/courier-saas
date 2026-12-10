import { useCatalogos } from '@/api/catalogos';
import { Boton, Campo, Icono } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';

/** Una pieza como la escribe el cliente (texto); `cantidad` repite piezas iguales. */
export type Pieza = { tipo_embalaje: string; peso_kg: string; largo_cm: string; ancho_cm: string; alto_cm: string; cantidad: string; descripcion: string };

export const PIEZA_VACIA: Pieza = { tipo_embalaje: '', peso_kg: '', largo_cm: '', ancho_cm: '', alto_cm: '', cantidad: '1', descripcion: '' };

const num = (v: string) => (v.trim() === '' ? undefined : Number(v.replace(',', '.')));

/** Para `POST /cli/cotizar` (admite `cantidad`). */
export const piezasCotizar = (piezas: Pieza[]) =>
  piezas.map((p) => ({
    tipo_embalaje: p.tipo_embalaje || undefined,
    peso_kg: num(p.peso_kg) ?? 0,
    largo_cm: num(p.largo_cm),
    ancho_cm: num(p.ancho_cm),
    alto_cm: num(p.alto_cm),
    cantidad: num(p.cantidad) ?? 1,
  }));

/** Para la pre-guía: una entrada por pieza (las iguales se repiten). */
export const piezasEnvio = (piezas: Pieza[]) =>
  piezas.flatMap((p) => {
    const una = {
      tipo_embalaje: p.tipo_embalaje || undefined,
      peso_kg: num(p.peso_kg) ?? 0,
      largo_cm: num(p.largo_cm),
      ancho_cm: num(p.ancho_cm),
      alto_cm: num(p.alto_cm),
      descripcion: p.descripcion || undefined,
    };
    return Array.from({ length: Math.max(1, num(p.cantidad) ?? 1) }, () => una);
  });

/** Las piezas del envío: embalaje, peso y, si el embalaje lo pide, medidas. `errores` con claves `piezas.N.campo`. */
export function EditorPiezas({
  piezas,
  onChange,
  errores = {},
  conDescripcion = false,
}: {
  piezas: Pieza[];
  onChange: (p: Pieza[]) => void;
  errores?: Record<string, string>;
  conDescripcion?: boolean;
}) {
  const catalogos = useCatalogos();
  const embalajes = catalogos.data?.tipos_embalaje ?? [];
  const cambiar = (i: number, k: keyof Pieza, v: string) => onChange(piezas.map((p, j) => (j === i ? { ...p, [k]: v } : p)));

  return (
    <div className="space-y-3">
      {piezas.map((p, i) => {
        const embalaje = embalajes.find((e) => e.codigo === p.tipo_embalaje);
        const medidas = !embalaje || embalaje.requiere_dimensiones;
        const e = (k: string) => errores[`piezas.${i}.${k}`];
        return (
          <fieldset key={i} className="space-y-3 rounded-marca border border-borde p-3">
            <legend className="flex items-center gap-2 px-1 text-sm font-semibold">
              Pieza {i + 1}
              {piezas.length > 1 && (
                <button type="button" onClick={() => onChange(piezas.filter((_, j) => j !== i))} className="text-tenue hover:text-peligro" aria-label={`Quitar pieza ${i + 1}`}>
                  <Icono nombre="delete" />
                </button>
              )}
            </legend>
            <div className="grid gap-3 sm:grid-cols-[2fr_1fr_1fr]">
              <Selector
                etiqueta="Embalaje"
                name={`embalaje-${i}`}
                value={p.tipo_embalaje}
                onChange={(ev) => cambiar(i, 'tipo_embalaje', ev.target.value)}
                error={e('tipo_embalaje')}
                vacio="Elige el embalaje"
                opciones={embalajes.map((t) => ({ valor: t.codigo, texto: t.descripcion }))}
              />
              <Campo etiqueta="Peso (kg)" name={`peso-${i}`} inputMode="decimal" value={p.peso_kg} onChange={(ev) => cambiar(i, 'peso_kg', ev.target.value)} error={e('peso_kg')} />
              <Campo
                etiqueta="Cantidad"
                name={`cantidad-${i}`}
                inputMode="numeric"
                value={p.cantidad}
                onChange={(ev) => cambiar(i, 'cantidad', ev.target.value.replace(/\D/g, ''))}
                error={e('cantidad')}
              />
            </div>
            {medidas && (
              <div className="grid grid-cols-3 gap-3">
                <Campo etiqueta="Largo (cm)" name={`largo-${i}`} inputMode="decimal" value={p.largo_cm} onChange={(ev) => cambiar(i, 'largo_cm', ev.target.value)} error={e('largo_cm')} />
                <Campo etiqueta="Ancho (cm)" name={`ancho-${i}`} inputMode="decimal" value={p.ancho_cm} onChange={(ev) => cambiar(i, 'ancho_cm', ev.target.value)} error={e('ancho_cm')} />
                <Campo etiqueta="Alto (cm)" name={`alto-${i}`} inputMode="decimal" value={p.alto_cm} onChange={(ev) => cambiar(i, 'alto_cm', ev.target.value)} error={e('alto_cm')} />
              </div>
            )}
            {embalaje?.peso_maximo_kg != null && <p className="text-xs text-tenue">Hasta {embalaje.peso_maximo_kg} kg por pieza.</p>}
            {conDescripcion && (
              <Campo
                etiqueta="Qué contiene"
                name={`descripcion-${i}`}
                value={p.descripcion}
                onChange={(ev) => cambiar(i, 'descripcion', ev.target.value)}
                error={e('descripcion')}
                placeholder="Documentos, ropa…"
              />
            )}
          </fieldset>
        );
      })}
      {errores.piezas && <p className="text-sm text-peligro">{errores.piezas}</p>}
      <Boton type="button" variante="secundario" icono="add" onClick={() => onChange([...piezas, { ...PIEZA_VACIA }])}>
        Agregar otra pieza
      </Boton>
    </div>
  );
}
