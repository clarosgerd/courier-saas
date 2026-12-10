import { useState, type FormEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useCatalogos } from '@/api/catalogos';
import type { paths } from '@/api/schema';
import { useSesion } from '@/auth/sesion';
import { mismoId } from '@/pantallas/enviar/borrador';
import { Encabezado } from '@/ui/Shell';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Selector } from '@comun/ui/campos';
import { momento } from '@comun/ui/formato';
import { Insignia } from '@comun/ui/Tabla';

type Servicio = paths['/cli/servicios']['get']['responses']['200']['content']['application/json']['data'][number];
type Solicitud = paths['/cli/servicios/solicitudes']['get']['responses']['200']['content']['application/json']['data'][number];

const ESTADO: Record<string, { texto: string; tono: 'verde' | 'amarillo' | 'rojo' | 'gris' | 'azul' }> = {
  DISPONIBLE: { texto: 'Disponible', tono: 'verde' },
  HABILITADO: { texto: 'Habilitado', tono: 'verde' },
  ACTIVO: { texto: 'Habilitado', tono: 'verde' },
  PENDIENTE: { texto: 'Pendiente de aprobación', tono: 'amarillo' },
  RECHAZADO: { texto: 'Rechazado', tono: 'rojo' },
  SUSPENDIDO: { texto: 'Suspendido', tono: 'gris' },
  SOLICITABLE: { texto: 'Se pide', tono: 'azul' },
};

/**
 * CLI-19 · Alta de servicio, como `ClientServiceRequest` del prototipo: los servicios con su estado
 * para mi cuenta y la solicitud de los que se piden. Según el servicio, se habilita al instante o lo
 * revisa un responsable (hasta 4 horas hábiles).
 */
export function Servicios() {
  const { perfil } = useSesion();
  const admin = !!perfil?.usuario.es_admin;
  const servicios = useQuery({ queryKey: ['servicios'], queryFn: async () => (await datos(api.GET('/cli/servicios'))).data as Servicio[] });
  const solicitudes = useQuery({ queryKey: ['servicios', 'solicitudes'], queryFn: async () => (await datos(api.GET('/cli/servicios/solicitudes'))).data as Solicitud[] });
  const [elegido, setElegido] = useState<string | null>(null);
  const [enviada, setEnviada] = useState<Solicitud | null>(null);

  if (servicios.isPending) return <Cargando />;
  if (servicios.isError) return <Aviso>{servicios.error.message}</Aviso>;
  const pedibles = servicios.data.filter((s) => s.estado === 'SOLICITABLE' || s.estado === 'RECHAZADO');
  const actual = servicios.data.find((s) => mismoId(s.id, elegido)) ?? null;

  return (
    <div className="space-y-5">
      <Encabezado titulo="Alta de servicio" subtitulo="Algunos servicios se piden: te avisamos por WhatsApp cuando quedan habilitados" />

      {enviada ? (
        <Panel>
          <div className="flex flex-col items-center gap-2 py-4 text-center">
            <span className={`grid size-14 place-items-center rounded-full ${enviada.estado === 'ACTIVO' ? 'bg-exito/10 text-exito' : 'bg-alerta/15 text-tinta'}`}>
              <Icono nombre={enviada.estado === 'ACTIVO' ? 'check_circle' : 'hourglass_top'} className="text-3xl" />
            </span>
            <Insignia tono={ESTADO[enviada.estado]?.tono ?? 'gris'}>{ESTADO[enviada.estado]?.texto ?? enviada.estado}</Insignia>
            <b className="text-lg">{enviada.estado === 'ACTIVO' ? `${enviada.servicio?.nombre} ya está habilitado` : 'Solicitud enviada'}</b>
            <p className="max-w-md text-sm text-tenue">
              {enviada.estado === 'ACTIVO'
                ? 'Ya puedes elegirlo al enviar un paquete.'
                : `Un responsable revisa capacidad, cobertura y condiciones. Te avisamos por WhatsApp cuando ${enviada.servicio?.nombre} quede habilitado.`}
            </p>
            <p className="text-sm">
              Solicitud <b className="font-mono">{enviada.codigo}</b>
            </p>
            <Boton
              variante="secundario"
              onClick={() => {
                setEnviada(null);
                setElegido(null);
              }}
            >
              Volver a los servicios
            </Boton>
          </div>
        </Panel>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[1fr_320px]">
          <div className="space-y-5">
            <Panel titulo="Servicios">
              <div className="grid gap-3 sm:grid-cols-2" role={admin && pedibles.length ? 'radiogroup' : undefined} aria-label="Servicios">
                {servicios.data.map((s) => {
                  const pedible = admin && pedibles.includes(s);
                  const est = ESTADO[s.estado] ?? { texto: s.estado, tono: 'gris' as const };
                  const contenido = (
                    <>
                      <span className="min-w-0 flex-1">
                        <b className="block">{s.nombre}</b>
                        <small className="block text-tenue">
                          {s.horas_compromiso ? `Entrega en ${s.horas_compromiso} h` : s.ambito}
                          {s.habilitacion && ` · Confirmación ${s.habilitacion === 'AUTOMATICA' ? 'automática' : 'manual'}`}
                        </small>
                        {s.motivo_rechazo && <small className="mt-1 block text-peligro">{s.motivo_rechazo}</small>}
                      </span>
                      <Insignia tono={est.tono}>{est.texto}</Insignia>
                    </>
                  );
                  return pedible ? (
                    <label
                      key={s.id}
                      className={`flex cursor-pointer items-start gap-3 rounded-marca border p-4 text-sm ${mismoId(s.id, elegido) ? 'border-marca bg-marca/5 ring-1 ring-marca/30' : 'border-borde hover:bg-fondo'}`}
                    >
                      <input type="radio" name="servicio" className="mt-1" checked={mismoId(s.id, elegido)} onChange={() => setElegido(String(s.id))} aria-label={s.nombre} />
                      {contenido}
                    </label>
                  ) : (
                    <div key={s.id} className="flex items-start gap-3 rounded-marca border border-borde p-4 text-sm">
                      {contenido}
                    </div>
                  );
                })}
              </div>
              {!admin && pedibles.length > 0 && <p className="mt-3 text-sm text-tenue">Para pedir un servicio, habla con el administrador de tu cuenta.</p>}
              {pedibles.length === 0 && <p className="mt-3 text-sm text-tenue">Tienes todos los servicios a tu alcance: no hay ninguno por pedir.</p>}
            </Panel>
            {admin && actual && <Solicitar servicio={actual} onEnviada={setEnviada} />}
          </div>

          <aside className="space-y-5">
            <Panel titulo="Cómo es el alta">
              <ol className="space-y-3 text-sm">
                {['Envías la solicitud', 'Validamos datos y cobertura', 'Habilitamos el servicio para tu cuenta'].map((p, i) => (
                  <li key={p} className="flex items-center gap-3">
                    <span className="grid size-7 shrink-0 place-items-center rounded-full bg-marca/10 text-xs font-bold text-marca-texto">{i + 1}</span>
                    {p}
                  </li>
                ))}
              </ol>
              <p className="mt-3 text-xs text-tenue">Con confirmación automática, queda habilitado al instante. Con revisión manual, hasta 4 horas hábiles.</p>
            </Panel>
            {(solicitudes.data?.length ?? 0) > 0 && (
              <Panel titulo="Mis solicitudes">
                <ul className="divide-y divide-borde text-sm" aria-label="Mis solicitudes">
                  {solicitudes.data!.map((s) => (
                    <li key={s.id} className="py-2">
                      <span className="flex items-center justify-between gap-2">
                        <b>{s.servicio?.nombre}</b>
                        <Insignia tono={ESTADO[s.estado]?.tono ?? 'gris'}>{ESTADO[s.estado]?.texto ?? s.estado}</Insignia>
                      </span>
                      <small className="text-tenue">
                        {s.codigo} · {momento(s.creado_en)}
                      </small>
                      {s.motivo_rechazo && <small className="block text-peligro">{s.motivo_rechazo}</small>}
                    </li>
                  ))}
                </ul>
              </Panel>
            )}
          </aside>
        </div>
      )}
    </div>
  );
}

function Solicitar({ servicio, onEnviada }: { servicio: Servicio; onEnviada: (s: Solicitud) => void }) {
  const catalogos = useCatalogos();
  const [ciudad, setCiudad] = useState('');
  const [destinos, setDestinos] = useState('');
  const [descripcion, setDescripcion] = useState('');
  const pedir = useGuardar(
    async () =>
      (await datos(
        api.POST('/cli/servicios/solicitudes', { body: { servicio_id: Number(servicio.id), ciudad_origen_id: Number(ciudad) || undefined, destinos, descripcion } as never }),
      )) as unknown as { data: Solicitud },
    { invalidar: [['servicios']], exito: 'Solicitud enviada', alTerminar: (r) => onEnviada(r.data) },
  );
  const e = pedir.errores;
  const enviar = (ev: FormEvent) => {
    ev.preventDefault();
    pedir.mutate(undefined);
  };
  return (
    <Panel titulo={`Pedir ${servicio.nombre}`} subtitulo={servicio.habilitacion === 'AUTOMATICA' ? 'Se habilita al confirmar' : 'Un responsable revisa la solicitud'}>
      <form onSubmit={enviar} className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Selector
            etiqueta="Ciudad de origen principal"
            name="ciudad_origen_id"
            value={ciudad}
            onChange={(ev) => setCiudad(ev.target.value)}
            error={e.ciudad_origen_id}
            vacio="Elige la ciudad"
            opciones={(catalogos.data?.ciudades ?? []).map((c) => ({ valor: c.id, texto: c.nombre }))}
          />
          <Campo etiqueta="Destinos frecuentes" name="destinos" placeholder="Santa Cruz, Cochabamba y Sucre" value={destinos} onChange={(ev) => setDestinos(ev.target.value)} error={e.destinos} />
        </div>
        <AreaTexto etiqueta="¿Cómo vas a usar el servicio?" name="descripcion" rows={3} value={descripcion} onChange={(ev) => setDescripcion(ev.target.value)} error={e.descripcion} maxLength={1000} />
        {e.servicio_id && <Aviso>{e.servicio_id}</Aviso>}
        <div className="flex justify-end">
          <Boton type="submit" icono="send" cargando={pedir.isPending}>
            Enviar solicitud
          </Boton>
        </div>
      </form>
    </Panel>
  );
}
