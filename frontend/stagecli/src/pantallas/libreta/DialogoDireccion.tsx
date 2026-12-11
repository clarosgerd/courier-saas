import { useState } from 'react';
import type { Direccion } from '@/api/catalogos';
import { cuerpoDireccion, DIRECCION_VACIA, FormDireccion, type DireccionNueva } from '@/ui/FormDireccion';
import { useGuardar } from '@comun/api/mutacion';
import { Boton, Campo } from '@comun/ui/basicos';
import { Interruptor } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';

const texto = (v: string | null | undefined) => v ?? '';

/** Una dirección de la API como formulario. */
export const formularioDe = (d: Direccion): DireccionNueva => ({
  alias: texto(d.alias),
  ciudad_id: d.ciudad ? String(d.ciudad.id) : '',
  calle: texto(d.calle),
  numero: texto(d.numero),
  piso_depto: texto(d.piso_depto),
  zona_barrio: texto(d.zona_barrio),
  referencia: texto(d.referencia),
  lat: d.lat,
  lng: d.lng,
});

type Extras = { sirve_recojo: boolean; predeterminada: boolean; contacto_sitio: string; celular_sitio: string };

/**
 * Nueva dirección o editar una de la libreta. `propia`: las del cliente (pueden servir para recojo y
 * ser la predeterminada); las de un destinatario son de entrega y piden la referencia.
 */
export function DialogoDireccion({
  titulo,
  inicial,
  propia,
  guardar,
  invalidar,
  onCerrar,
}: {
  titulo: string;
  inicial?: Direccion;
  propia: boolean;
  guardar: (cuerpo: Record<string, unknown>) => Promise<unknown>;
  invalidar: unknown[][];
  onCerrar: () => void;
}) {
  const [d, setD] = useState<DireccionNueva>(inicial ? formularioDe(inicial) : { ...DIRECCION_VACIA });
  const [x, setX] = useState<Extras>({
    sirve_recojo: inicial?.sirve_recojo ?? true,
    predeterminada: inicial?.predeterminada ?? false,
    contacto_sitio: texto(inicial?.contacto_sitio),
    celular_sitio: texto(inicial?.celular_sitio),
  });
  const m = useGuardar(
    () =>
      guardar({
        ...cuerpoDireccion(d),
        contacto_sitio: x.contacto_sitio.trim() || null,
        celular_sitio: x.celular_sitio.trim() || null,
        ...(propia ? { sirve_recojo: x.sirve_recojo, predeterminada: x.predeterminada } : {}),
      }),
    { invalidar, exito: inicial ? 'Dirección actualizada' : 'Dirección guardada', alTerminar: onCerrar },
  );

  return (
    <Modal
      abierto
      titulo={titulo}
      onCerrar={onCerrar}
      ancho="max-w-2xl"
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton cargando={m.isPending} onClick={() => m.mutate(undefined)}>
            Guardar dirección
          </Boton>
        </>
      }
    >
      <div className="space-y-4">
        <FormDireccion valor={d} onChange={setD} errores={m.errores} conAlias />
        <div className="grid gap-3 sm:grid-cols-2">
          <Campo
            etiqueta="Quién recibe ahí (opcional)"
            name="contacto_sitio"
            value={x.contacto_sitio}
            onChange={(e) => setX({ ...x, contacto_sitio: e.target.value })}
            error={m.errores.contacto_sitio}
          />
          <Campo
            etiqueta="Su celular (opcional)"
            name="celular_sitio"
            inputMode="tel"
            value={x.celular_sitio}
            onChange={(e) => setX({ ...x, celular_sitio: e.target.value })}
            error={m.errores.celular_sitio}
          />
        </div>
        {propia && (
          <div className="space-y-2">
            <Interruptor etiqueta="Sirve para recojo" ayuda="Te la ofrecemos al pedir que recojan un envío" checked={x.sirve_recojo} onChange={(v) => setX({ ...x, sirve_recojo: v })} />
            <Interruptor etiqueta="Dirección predeterminada" checked={x.predeterminada} onChange={(v) => setX({ ...x, predeterminada: v })} />
          </div>
        )}
      </div>
    </Modal>
  );
}
