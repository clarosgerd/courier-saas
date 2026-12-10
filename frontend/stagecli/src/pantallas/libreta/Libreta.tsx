import { useState } from 'react';
import { Route, Routes, useSearchParams } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { textoDireccion, type Direccion } from '@/api/catalogos';
import { Encabezado } from '@/ui/Shell';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Cargando, Icono, Vacio } from '@comun/ui/basicos';
import { Modal } from '@comun/ui/Modal';
import { Insignia } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { Adjuntos, dias } from './Adjuntos';
import { DialogoDireccion } from './DialogoDireccion';
import { Destinatarios } from './Destinatarios';
import { FichaDestinatario } from './FichaDestinatario';

type DireccionPropia = Direccion & { ventanas_recojo?: { id: string; tipo: string; dias_semana: unknown; hora_desde: string; hora_hasta: string }[] };
type Pestana = 'direcciones' | 'destinatarios';

/** `/libreta` (direcciones y destinatarios) y `/libreta/destinatarios/:id`. */
export function Libreta() {
  return (
    <Routes>
      <Route index element={<Inicio />} />
      <Route path="destinatarios/:id" element={<FichaDestinatario />} />
    </Routes>
  );
}

/** CLI-14 · Libreta: mis direcciones (recojo) y mis destinatarios frecuentes. */
function Inicio() {
  const [params, setParams] = useSearchParams();
  const pestana: Pestana = params.get('ver') === 'destinatarios' ? 'destinatarios' : 'direcciones';
  return (
    <div className="space-y-5">
      <Encabezado titulo="Libreta" subtitulo="Tus direcciones y las personas a las que envías seguido" />
      <Pestanas<Pestana>
        actual={pestana}
        onCambiar={(v) => setParams(v === 'direcciones' ? {} : { ver: v }, { replace: true })}
        pestanas={[
          { valor: 'direcciones', texto: 'Mis direcciones' },
          { valor: 'destinatarios', texto: 'Mis destinatarios' },
        ]}
      />
      {pestana === 'direcciones' ? <MisDirecciones /> : <Destinatarios />}
    </div>
  );
}

function MisDirecciones() {
  const q = useQuery({ queryKey: ['direcciones', { recojo: false }], queryFn: async () => (await datos(api.GET('/cli/direcciones'))).data as DireccionPropia[] });
  const [editando, setEditando] = useState<DireccionPropia | 'nueva' | null>(null);
  const [borrando, setBorrando] = useState<DireccionPropia | null>(null);
  const [adjuntos, setAdjuntos] = useState<DireccionPropia | null>(null);
  const invalidar = [['direcciones']];

  const borrar = useGuardar(async (d: DireccionPropia) => datos(api.DELETE('/cli/direcciones/{direccion}', { params: { path: { direccion: Number(d.id) } } })), {
    invalidar,
    exito: 'Dirección eliminada',
    alTerminar: () => setBorrando(null),
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;

  return (
    <div className="space-y-4">
      <div className="flex justify-end">
        <Boton icono="add_location_alt" onClick={() => setEditando('nueva')}>
          Nueva dirección
        </Boton>
      </div>
      {q.data.length === 0 ? (
        <Vacio icono="home_pin" texto="Todavía no guardaste direcciones. Agrega tu casa u oficina para pedir recojos más rápido." />
      ) : (
        <div className="grid gap-4 md:grid-cols-2">
          {q.data.map((d) => (
            <article key={d.id} aria-label={d.alias || d.calle} className="space-y-3 rounded-marca border border-borde bg-superficie p-4">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <b className="block">{d.alias || d.calle}</b>
                  <small className="block text-sm text-tenue">{textoDireccion(d)}</small>
                  {d.referencia && <small className="block text-sm text-tenue">{d.referencia}</small>}
                </div>
                <span className="flex shrink-0 flex-col items-end gap-1">
                  {d.predeterminada && <Insignia tono="marca">Predeterminada</Insignia>}
                  {d.sirve_recojo && <Insignia tono="verde">Recojo</Insignia>}
                </span>
              </div>
              <p className={`flex items-center gap-1 text-sm ${d.zona ? 'text-tenue' : 'text-peligro'}`}>
                <Icono nombre={d.zona ? 'location_on' : 'wrong_location'} className="text-lg" />
                {d.zona ? `Zona ${d.zona.codigo} – ${d.zona.nombre}${d.zona.es_extendida ? ' (extendida)' : ''}` : 'Fuera de cobertura'}
              </p>
              {d.ventanas_recojo && d.ventanas_recojo.length > 0 && (
                <ul className="space-y-1 text-sm">
                  {d.ventanas_recojo.map((v) => (
                    <li key={v.id} className="flex items-center gap-1">
                      <Icono nombre="event_repeat" className="text-lg text-marca-texto" />
                      {v.tipo === 'FIJO' ? 'Recojo fijo' : 'Recojo'}: {dias(v.dias_semana)} {v.hora_desde}–{v.hora_hasta}
                    </li>
                  ))}
                </ul>
              )}
              <div className="flex flex-wrap gap-2 border-t border-borde pt-3">
                <Boton variante="secundario" icono="edit" onClick={() => setEditando(d)}>
                  Editar
                </Boton>
                <Boton variante="fantasma" icono={d.tiene_foto || d.tiene_audio ? 'perm_media' : 'add_a_photo'} onClick={() => setAdjuntos(d)}>
                  Foto y nota de voz
                </Boton>
                <Boton variante="fantasma" icono="delete" onClick={() => setBorrando(d)}>
                  Eliminar
                </Boton>
              </div>
            </article>
          ))}
        </div>
      )}

      {editando && (
        <DialogoDireccion
          titulo={editando === 'nueva' ? 'Nueva dirección' : 'Editar dirección'}
          inicial={editando === 'nueva' ? undefined : editando}
          propia
          invalidar={invalidar}
          guardar={(body) =>
            editando === 'nueva'
              ? datos(api.POST('/cli/direcciones', { body: body as never }))
              : datos(api.PATCH('/cli/direcciones/{direccion}', { params: { path: { direccion: Number(editando.id) } }, body: body as never }))
          }
          onCerrar={() => setEditando(null)}
        />
      )}
      {adjuntos && <Adjuntos direccion={adjuntos} invalidar={invalidar} onCerrar={() => setAdjuntos(null)} />}
      {borrando && (
        <Modal
          abierto
          titulo="Eliminar dirección"
          onCerrar={() => setBorrando(null)}
          pie={
            <>
              <Boton variante="fantasma" onClick={() => setBorrando(null)}>
                Volver
              </Boton>
              <Boton variante="peligro" cargando={borrar.isPending} onClick={() => borrar.mutate(borrando)}>
                Eliminar
              </Boton>
            </>
          }
        >
          <p className="text-sm">
            ¿Eliminar <b>{borrando.alias || borrando.calle}</b>? Los envíos que ya hiciste no cambian.
          </p>
        </Modal>
      )}
    </div>
  );
}
