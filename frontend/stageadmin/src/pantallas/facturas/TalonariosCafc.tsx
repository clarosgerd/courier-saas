import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Selector } from '@comun/ui/campos';
import { Insignia } from '@comun/ui/Tabla';

export type Talonario = {
  id: number;
  codigo: string;
  descripcion: string | null;
  sucursal: { id: number; abreviatura: string; nombre: string } | null;
  numero_desde: number;
  numero_hasta: number;
  activo: boolean;
  usados: number;
  siguiente: number | null;
};
type Formulario = { codigo: string; descripcion: string; sucursal_id: string; numero_desde: string; numero_hasta: string };
const VACIO: Formulario = { codigo: '', descripcion: '', sucursal_id: '', numero_desde: '1', numero_hasta: '' };

/**
 * ADM-13 Códigos SIN → Contingencia (CAFC): talonarios de facturas manuales que el SIN autorizó, para
 * cuando no se puede facturar en línea. Con facturas registradas no se borran: se desactivan.
 */
export function TalonariosCafc() {
  const sucursales = useSucursales();
  const q = useQuery({ queryKey: ['cafc'], queryFn: async () => (await datos(api.GET('/admin/empresa/facturacion-sin/cafc'))).data as unknown as Talonario[] });
  const [form, setForm] = useState<Formulario | null>(null);
  const invalidar = [['cafc']];
  const crear = useGuardar(
    (f: Formulario) =>
      datos(
        api.POST('/admin/empresa/facturacion-sin/cafc', {
          body: { codigo: f.codigo, descripcion: f.descripcion || null, sucursal_id: f.sucursal_id ? Number(f.sucursal_id) : null, numero_desde: Number(f.numero_desde), numero_hasta: Number(f.numero_hasta) } as never,
        }),
      ),
    { invalidar, exito: 'Talonario CAFC agregado', alTerminar: () => setForm(null) },
  );
  const cambiar = useGuardar(
    ({ id, ...body }: { id: number; activo: boolean }) => datos(api.PATCH('/admin/empresa/facturacion-sin/cafc/{cafc}', { params: { path: { cafc: id } as never }, body: body as never })),
    { invalidar, exito: 'Talonario actualizado' },
  );
  const borrar = useGuardar((id: number) => datos(api.DELETE('/admin/empresa/facturacion-sin/cafc/{cafc}', { params: { path: { cafc: id } as never } })), { invalidar, exito: 'Talonario borrado' });
  const set = (k: keyof Formulario) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setForm({ ...(form ?? VACIO), [k]: e.target.value });

  return (
    <Panel
      titulo="Contingencia (CAFC)"
      subtitulo="Talonarios de facturas manuales autorizados por el SIN. Si no se puede facturar en línea, la sucursal entrega una factura manual y después la registra en la factura pendiente: se regulariza sola en ERPbo."
    >
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && q.data.length === 0 && !form && <p className="text-sm text-tenue">La empresa no tiene talonarios CAFC cargados.</p>}
      {q.data && q.data.length > 0 && (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="text-left text-tenue">
              <tr>
                <th className="py-2 pr-3">Código CAFC</th>
                <th className="py-2 pr-3">Sucursal</th>
                <th className="py-2 pr-3">Números</th>
                <th className="py-2 pr-3">Usados</th>
                <th className="py-2" />
              </tr>
            </thead>
            <tbody>
              {q.data.map((t) => (
                <tr key={t.id} className="border-t border-borde">
                  <td className="py-2 pr-3">
                    <span className="font-mono">{t.codigo}</span>
                    {t.descripcion && <small className="block text-tenue">{t.descripcion}</small>}
                  </td>
                  <td className="py-2 pr-3">{t.sucursal?.abreviatura ?? 'Todas'}</td>
                  <td className="py-2 pr-3">
                    {t.numero_desde} a {t.numero_hasta}
                    <small className="block text-tenue">{t.siguiente ? `Sigue el ${t.siguiente}` : 'Terminado'}</small>
                  </td>
                  <td className="py-2 pr-3">{t.usados}</td>
                  <td className="py-2 text-right whitespace-nowrap">
                    {!t.activo && <Insignia tono="gris">Desactivado</Insignia>}
                    <Boton variante="fantasma" cargando={cambiar.isPending} onClick={() => cambiar.mutate({ id: t.id, activo: !t.activo })}>
                      {t.activo ? 'Desactivar' : 'Activar'}
                    </Boton>
                    {t.usados === 0 && (
                      <Boton variante="fantasma" icono="delete" cargando={borrar.isPending} onClick={() => borrar.mutate(t.id)}>
                        Borrar
                      </Boton>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {form ? (
        <div className="mt-3 rounded-marca border border-borde p-3">
          <Grilla>
            <Campo etiqueta="Código CAFC" value={form.codigo} onChange={set('codigo')} error={crear.errores.codigo} ayuda="Como figura en la autorización del SIN." />
            <Campo etiqueta="Descripción" value={form.descripcion} onChange={set('descripcion')} error={crear.errores.descripcion} />
            <Selector etiqueta="Sucursal" vacio="Todas las sucursales" value={form.sucursal_id} onChange={set('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: s.abreviatura }))} />
            <div className="grid grid-cols-2 gap-3">
              <Campo etiqueta="Desde el número" inputMode="numeric" value={form.numero_desde} onChange={set('numero_desde')} error={crear.errores.numero_desde} />
              <Campo etiqueta="Hasta el número" inputMode="numeric" value={form.numero_hasta} onChange={set('numero_hasta')} error={crear.errores.numero_hasta} />
            </div>
          </Grilla>
          <div className="mt-3 flex justify-end gap-2">
            <Boton variante="secundario" onClick={() => setForm(null)}>
              Cancelar
            </Boton>
            <Boton icono="save" cargando={crear.isPending} disabled={!form.codigo || !form.numero_hasta} onClick={() => crear.mutate(form)}>
              Guardar talonario
            </Boton>
          </div>
        </div>
      ) : (
        <div className="mt-3">
          <Boton variante="secundario" icono="add" onClick={() => setForm(VACIO)}>
            Agregar talonario CAFC
          </Boton>
        </div>
      )}
    </Panel>
  );
}
