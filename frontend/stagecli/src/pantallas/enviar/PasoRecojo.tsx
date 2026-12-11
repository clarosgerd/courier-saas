import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { textoDireccion, useCatalogos, useDirecciones } from '@/api/catalogos';
import { cuerpoDireccion, DIRECCION_VACIA, FormDireccion, type DireccionNueva } from '@/ui/FormDireccion';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando } from '@comun/ui/basicos';
import { AreaTexto, Selector } from '@comun/ui/campos';
import { diaCorto } from '@comun/ui/formato';
import { Opcion, type PropsPaso } from './comun';
import { mismoId } from './borrador';

type Horario = { codigo?: string; tipo: string; desde?: string; hasta?: string };
const FRANJA: Record<string, string> = { MANANA: 'Mañana', TARDE: 'Tarde' };

/** CLI-05 · Paso 1: quién envía y cómo nos llega el paquete (recojo en una dirección propia o en sucursal). */
export function PasoRecojo({ b, cambiar, errores }: PropsPaso) {
  const catalogos = useCatalogos();
  const [editarRemitente, setEditarRemitente] = useState(false);
  const recojo = b.entrega_courier === 'RECOJO';
  const sucursal = catalogos.data?.sucursales.find((s) => mismoId(s.id, b.sucursal_origen_id));

  return (
    <div className="space-y-5">
      <div className="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Cómo nos entregas el paquete">
        <Opcion
          nombre="entrega_courier"
          elegida={recojo}
          onElegir={() => cambiar({ entrega_courier: 'RECOJO' })}
          icono="local_shipping"
          titulo="Recójanlo en mi dirección"
          detalle="Un mensajero pasa a buscarlo"
        />
        <Opcion
          nombre="entrega_courier"
          elegida={!recojo}
          onElegir={() => cambiar({ entrega_courier: 'SUCURSAL' })}
          icono="storefront"
          titulo="Lo llevo a una sucursal"
          detalle="Lo dejas en la oficina más cercana"
        />
      </div>

      {recojo ? (
        <Recojo b={b} cambiar={cambiar} errores={errores} />
      ) : (
        <div className="space-y-2">
          <Selector
            etiqueta="Sucursal donde lo dejas"
            name="sucursal_origen_id"
            value={b.sucursal_origen_id}
            onChange={(e) => cambiar({ sucursal_origen_id: e.target.value })}
            error={errores.sucursal_origen_id}
            vacio="Elige la sucursal"
            opciones={(catalogos.data?.sucursales ?? []).map((s) => ({ valor: s.id, texto: `${s.nombre} · ${s.direccion}` }))}
          />
          {sucursal && sucursal.horarios.length > 0 && <p className="text-xs text-tenue">Atiende: {[...new Set(sucursal.horarios.map((h) => `${h.desde}–${h.hasta}`))].join(', ')}</p>}
        </div>
      )}

      <div className="rounded-marca bg-fondo p-3 text-sm">
        {editarRemitente ? (
          <div className="grid gap-3 sm:grid-cols-2">
            <Campo
              etiqueta="Nombre de quien envía"
              name="remitente_nombre"
              value={b.remitente.nombre}
              onChange={(e) => cambiar({ remitente: { ...b.remitente, nombre: e.target.value } })}
              error={errores['remitente.nombre']}
            />
            <Campo
              etiqueta="Celular de quien envía"
              name="remitente_celular"
              value={b.remitente.celular}
              onChange={(e) => cambiar({ remitente: { ...b.remitente, celular: e.target.value } })}
              error={errores['remitente.celular']}
            />
          </div>
        ) : (
          <p className="flex flex-wrap items-center justify-between gap-2">
            <span>
              Envía <b>{b.remitente.nombre}</b> · {b.remitente.celular}
            </span>
            <button type="button" className="font-semibold text-marca-texto hover:underline" onClick={() => setEditarRemitente(true)}>
              Cambiar
            </button>
          </p>
        )}
      </div>
    </div>
  );
}

function Recojo({ b, cambiar, errores }: PropsPaso) {
  const direcciones = useDirecciones(true);
  const [nueva, setNueva] = useState<DireccionNueva | null>(null);
  const qc = useQueryClient();
  const r = b.recojo;
  const opciones = useQuery({
    queryKey: ['recojo-opciones', r.direccion_id, r.fecha],
    queryFn: async () => (await datos(api.GET('/cli/recojo/opciones', { params: { query: { direccion_id: Number(r.direccion_id), ...(r.fecha ? { fecha: r.fecha } : {}) } } }))).data,
    enabled: !!r.direccion_id,
  });
  const fecha = r.fecha || (opciones.data?.fecha as string | undefined) || '';
  const horarios = (opciones.data?.horarios ?? []) as Horario[];
  const programado = opciones.data?.recojo_programado;

  const guardar = useGuardar(
    async (d: DireccionNueva) => (await datos(api.POST('/cli/direcciones', { body: { ...cuerpoDireccion(d), sirve_recojo: true } as never }))) as unknown as { data: { id: string } },
    {
      invalidar: [['direcciones']],
      exito: 'Dirección guardada',
      alTerminar: (res) => {
        setNueva(null);
        cambiar({ recojo: { ...r, direccion_id: String(res.data.id), horario: '', desde: '', hasta: '' } });
      },
    },
  );

  const elegirHorario = (h: Horario | 'PROGRAMADO') =>
    cambiar({
      recojo: h === 'PROGRAMADO' ? { ...r, fecha, horario: 'PROGRAMADO', desde: '', hasta: '' } : { ...r, fecha, horario: h.codigo ?? `${h.desde}`, desde: h.desde ?? '', hasta: h.hasta ?? '' },
    });

  if (direcciones.isPending) return <Cargando />;
  const lista = direcciones.data ?? [];

  return (
    <div className="space-y-4">
      {lista.length > 0 && (
        <fieldset className="space-y-2">
          <legend className="mb-1 text-sm font-medium">¿Dónde lo recogemos?</legend>
          {lista.map((d) => (
            <Opcion
              key={d.id}
              nombre="recojo_direccion"
              elegida={mismoId(r.direccion_id, d.id)}
              onElegir={() => {
                qc.removeQueries({ queryKey: ['recojo-opciones'] });
                cambiar({ recojo: { ...r, direccion_id: d.id, fecha: '', horario: '', desde: '', hasta: '' } });
              }}
              icono="home_pin"
              titulo={d.alias || d.calle}
              detalle={textoDireccion(d)}
            />
          ))}
          {errores['recojo.direccion_id'] && <p className="text-xs text-peligro">{errores['recojo.direccion_id']}</p>}
        </fieldset>
      )}

      {nueva ? (
        <div className="space-y-3 rounded-marca border border-borde p-4">
          <b className="text-sm">Nueva dirección de recojo</b>
          <FormDireccion valor={nueva} onChange={setNueva} errores={guardar.errores} conAlias />
          <div className="flex gap-2">
            <Boton type="button" cargando={guardar.isPending} onClick={() => guardar.mutate(nueva)}>
              Guardar dirección
            </Boton>
            <Boton type="button" variante="fantasma" onClick={() => setNueva(null)}>
              Cancelar
            </Boton>
          </div>
        </div>
      ) : (
        <>
          {lista.length === 0 && <Aviso tono="info">Todavía no tienes direcciones de recojo. Agrega una para que pasemos a buscar tu paquete.</Aviso>}
          <Boton type="button" variante="secundario" icono="add_location_alt" onClick={() => setNueva({ ...DIRECCION_VACIA })}>
            Agregar dirección de recojo
          </Boton>
        </>
      )}

      {r.direccion_id && (
        <div className="space-y-3">
          <div className="max-w-xs">
            <Campo
              etiqueta="Día del recojo"
              name="recojo_fecha"
              type="date"
              min={opciones.data?.primera_fecha}
              value={fecha}
              onChange={(e) => cambiar({ recojo: { ...r, fecha: e.target.value, horario: '', desde: '', hasta: '' } })}
              error={errores['recojo.fecha']}
            />
          </div>
          {opciones.data?.aviso_corte && <Aviso tono="alerta">{opciones.data.aviso_corte}</Aviso>}
          {opciones.isPending ? (
            <Cargando texto="Buscando horarios…" />
          ) : (
            <fieldset className="space-y-2">
              <legend className="mb-1 text-sm font-medium">Horario ({fecha && diaCorto(fecha)})</legend>
              {programado && (
                <Opcion
                  nombre="recojo_horario"
                  elegida={r.horario === 'PROGRAMADO'}
                  onElegir={() => elegirHorario('PROGRAMADO')}
                  icono="event_repeat"
                  titulo={`Sumarlo a mi recojo programado (${programado.desde}–${programado.hasta})`}
                  detalle="Ya tienes un recojo ese día en esta dirección"
                />
              )}
              <div className="grid gap-2 sm:grid-cols-2">
                {horarios.map((h) => (
                  <Opcion
                    key={h.codigo ?? h.desde}
                    nombre="recojo_horario"
                    elegida={r.horario === (h.codigo ?? h.desde)}
                    onElegir={() => elegirHorario(h)}
                    icono="schedule"
                    titulo={`${FRANJA[h.codigo ?? ''] ?? 'Ventana'} ${h.desde}–${h.hasta}`}
                  />
                ))}
              </div>
              {horarios.length === 0 && !programado && <Aviso tono="alerta">No quedan horarios para ese día. Elige otro.</Aviso>}
              {(errores['recojo.desde'] || errores.recojo) && <p className="text-xs text-peligro">{errores['recojo.desde'] ?? errores.recojo}</p>}
            </fieldset>
          )}
          <AreaTexto etiqueta="Indicaciones para el mensajero (opcional)" name="recojo_nota" rows={2} value={r.nota} onChange={(e) => cambiar({ recojo: { ...r, nota: e.target.value } })} />
        </div>
      )}
    </div>
  );
}
