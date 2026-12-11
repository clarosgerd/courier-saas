import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Cargando, Panel } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { diaCorto } from '@comun/ui/formato';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type ClienteBreve = { id: number; codigo: string | null; nombre: string } | null;
type SolicitudServicio = {
  id: number;
  codigo: string | null;
  servicio: { id: number; codigo: string; nombre: string } | null;
  estado: 'PENDIENTE' | 'ACTIVO' | 'RECHAZADO' | 'SUSPENDIDO';
  ciudad_origen: string | null;
  destinos: string[] | string | null;
  descripcion: string | null;
  solicitado_por: string | null;
  creado_en: string | null;
  resuelto_en: string | null;
  motivo_rechazo: string | null;
  cliente: ClienteBreve;
};
type HorarioEspecial = {
  id: number;
  estado: 'PENDIENTE' | 'APROBADO' | 'RECHAZADO' | 'CANCELADO';
  cliente: ClienteBreve;
  pedido_por: string | null;
  recojo: { id: number; estado: string; direccion: string | null; desde: string; hasta: string } | null;
  pedido: { desde: string; hasta: string; motivo: string | null };
  respuesta: string | null;
  creado_en: string | null;
};

const TONO: Record<string, 'amarillo' | 'verde' | 'gris' | 'rojo'> = { PENDIENTE: 'amarillo', ACTIVO: 'verde', APROBADO: 'verde', RECHAZADO: 'gris', SUSPENDIDO: 'rojo', CANCELADO: 'gris' };
const ESTADO_TEXTO: Record<string, string> = { PENDIENTE: 'Pendiente', ACTIVO: 'Habilitado', APROBADO: 'Aprobado', RECHAZADO: 'Rechazado', SUSPENDIDO: 'Suspendido', CANCELADO: 'Cancelado' };
const cliente = (c: ClienteBreve) => (c ? <b>{c.nombre}</b> : '—');
/** `2026-12-10 09:00` → `10 dic 09:00`. */
const momento = (s: string) => `${diaCorto(s)} ${s.slice(11, 16)}`;

/** "Alta de servicio" pedidas desde StageCLI para servicios con habilitación manual. */
export function ServiciosPedidos() {
  const [estado, setEstado] = useState('PENDIENTE');
  const [rechazando, setRechazando] = useState<SolicitudServicio | null>(null);
  const q = useQuery({
    queryKey: ['solicitudes-servicio', estado],
    queryFn: async () => (await datos(api.GET('/admin/clientes/solicitudes-servicio', { params: { query: { estado } as never } }))).data as unknown as SolicitudServicio[],
  });
  const accion = useGuardar(
    ({ s, que, motivo }: { s: SolicitudServicio; que: 'aprobar' | 'rechazar' | 'suspender'; motivo?: string }) =>
      datos(api.POST(`/admin/clientes/solicitudes-servicio/{solicitud}/${que}` as '/admin/clientes/solicitudes-servicio/{solicitud}/aprobar', { params: { path: { solicitud: s.id } as never }, body: (motivo ? { motivo } : {}) as never })),
    { invalidar: [['solicitudes-servicio']], exito: 'Solicitud actualizada', alTerminar: () => setRechazando(null) },
  );

  return (
    <Panel titulo="Servicios pedidos por los clientes" subtitulo="Servicios que el cliente tiene que pedir y la empresa revisa a mano (se configura en Servicios).">
      <div className="mb-4 max-w-56">
        <Selector etiqueta="Estado" value={estado} onChange={(e) => setEstado(e.target.value)} opciones={['PENDIENTE', 'ACTIVO', 'RECHAZADO', 'SUSPENDIDO'].map((v) => ({ valor: v, texto: ESTADO_TEXTO[v] }))} />
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <Tabla
          filas={q.data}
          clave={(s) => s.id}
          vacio={estado === 'PENDIENTE' ? 'No hay pedidos pendientes.' : 'No hay pedidos en ese estado.'}
          columnas={[
            { titulo: 'Cliente', celda: (s) => cliente(s.cliente) },
            {
              titulo: 'Servicio',
              celda: (s) => (
                <div>
                  {s.servicio?.nombre ?? '—'}
                  {s.descripcion && <small className="block text-tenue">{s.descripcion}</small>}
                </div>
              ),
            },
            { titulo: 'Origen → destinos', celda: (s) => [s.ciudad_origen, Array.isArray(s.destinos) ? s.destinos.join(', ') : s.destinos].filter(Boolean).join(' → ') || '—' },
            { titulo: 'Pedido por', celda: (s) => <span className="text-sm">{[s.solicitado_por, s.creado_en && diaCorto(s.creado_en)].filter(Boolean).join(' · ')}</span> },
            {
              titulo: 'Estado',
              celda: (s) => (
                <span title={s.motivo_rechazo ?? undefined}>
                  <Insignia tono={TONO[s.estado]}>{ESTADO_TEXTO[s.estado]}</Insignia>
                </span>
              ),
            },
            {
              titulo: '',
              className: 'text-right',
              celda: (s) =>
                s.estado === 'PENDIENTE' ? (
                  <span className="inline-flex gap-2">
                    <Boton variante="secundario" onClick={() => setRechazando(s)}>
                      Rechazar
                    </Boton>
                    <Boton cargando={accion.isPending && accion.variables?.s.id === s.id} onClick={() => accion.mutate({ s, que: 'aprobar' })}>
                      Habilitar
                    </Boton>
                  </span>
                ) : s.estado === 'ACTIVO' ? (
                  <Boton variante="fantasma" onClick={() => accion.mutate({ s, que: 'suspender' })}>
                    Suspender
                  </Boton>
                ) : null,
            },
          ]}
        />
      )}
      {rechazando && (
        <DialogoTexto
          titulo={`Rechazar ${rechazando.servicio?.nombre ?? 'el servicio'} para ${rechazando.cliente?.nombre ?? 'el cliente'}`}
          etiqueta="Motivo"
          textoBoton="Rechazar"
          obligatorio
          peligro
          cargando={accion.isPending}
          error={accion.errores.motivo ?? accion.errores.solicitud}
          onAceptar={(motivo) => accion.mutate({ s: rechazando, que: 'rechazar', motivo })}
          onCerrar={() => setRechazando(null)}
        >
          <p className="text-sm text-tenue">Se le avisa por WhatsApp con el motivo.</p>
        </DialogoTexto>
      )}
    </Panel>
  );
}

/** Horarios de recojo fuera de ventana que pidieron los clientes. */
export function HorariosEspeciales() {
  const [estado, setEstado] = useState('PENDIENTE');
  const [rechazando, setRechazando] = useState<HorarioEspecial | null>(null);
  const q = useQuery({
    queryKey: ['horarios-especiales', estado],
    queryFn: async () => (await datos(api.GET('/admin/clientes/horarios-especiales', { params: { query: { estado } as never } }))).data as unknown as HorarioEspecial[],
  });
  const accion = useGuardar(
    ({ h, que, respuesta }: { h: HorarioEspecial; que: 'aprobar' | 'rechazar'; respuesta?: string }) =>
      datos(api.POST(`/admin/clientes/horarios-especiales/{horario}/${que}` as '/admin/clientes/horarios-especiales/{horario}/aprobar', { params: { path: { horario: h.id } as never }, body: (respuesta ? { respuesta } : {}) as never })),
    { invalidar: [['horarios-especiales']], exito: (r) => ((r as unknown as { data: HorarioEspecial }).data.estado === 'APROBADO' ? 'Horario aprobado: el recojo vuelve a la bolsa' : 'Pedido rechazado'), alTerminar: () => setRechazando(null) },
  );

  return (
    <Panel titulo="Horarios especiales de recojo" subtitulo="Aprobar mueve el recojo al horario pedido y lo publica de nuevo para los mensajeros.">
      <div className="mb-4 max-w-56">
        <Selector etiqueta="Estado" value={estado} onChange={(e) => setEstado(e.target.value)} opciones={['PENDIENTE', 'APROBADO', 'RECHAZADO', 'CANCELADO'].map((v) => ({ valor: v, texto: ESTADO_TEXTO[v] }))} />
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <Tabla
          filas={q.data}
          clave={(h) => h.id}
          vacio={estado === 'PENDIENTE' ? 'No hay horarios especiales pendientes.' : 'No hay pedidos en ese estado.'}
          columnas={[
            {
              titulo: 'Cliente',
              celda: (h) => (
                <div>
                  {cliente(h.cliente)}
                  {h.pedido_por && <small className="block text-tenue">pidió {h.pedido_por}</small>}
                </div>
              ),
            },
            { titulo: 'Dirección', celda: (h) => <span className="text-sm">{h.recojo?.direccion ?? '—'}</span> },
            { titulo: 'Horario actual', celda: (h) => (h.recojo ? <span className="text-tenue">{`${momento(h.recojo.desde)} – ${h.recojo.hasta.slice(11, 16)}`}</span> : '—') },
            {
              titulo: 'Horario pedido',
              celda: (h) => (
                <div>
                  <b>{`${momento(h.pedido.desde)} – ${h.pedido.hasta.slice(11, 16)}`}</b>
                  {h.pedido.motivo && <small className="block text-tenue">{h.pedido.motivo}</small>}
                </div>
              ),
            },
            {
              titulo: 'Estado',
              celda: (h) => (
                <span title={h.respuesta ?? undefined}>
                  <Insignia tono={TONO[h.estado]}>{ESTADO_TEXTO[h.estado]}</Insignia>
                </span>
              ),
            },
            {
              titulo: '',
              className: 'text-right',
              celda: (h) =>
                h.estado === 'PENDIENTE' && (
                  <span className="inline-flex gap-2">
                    <Boton variante="secundario" onClick={() => setRechazando(h)}>
                      Rechazar
                    </Boton>
                    <Boton cargando={accion.isPending && accion.variables?.h.id === h.id} onClick={() => accion.mutate({ h, que: 'aprobar' })}>
                      Aprobar
                    </Boton>
                  </span>
                ),
            },
          ]}
        />
      )}
      {accion.errores.horario && <Aviso>{accion.errores.horario}</Aviso>}
      {rechazando && (
        <DialogoTexto
          titulo={`Rechazar el horario de ${rechazando.cliente?.nombre ?? 'el cliente'}`}
          etiqueta="Respuesta al cliente"
          textoBoton="Rechazar"
          obligatorio
          peligro
          cargando={accion.isPending}
          error={accion.errores.respuesta ?? accion.errores.horario}
          onAceptar={(respuesta) => accion.mutate({ h: rechazando, que: 'rechazar', respuesta })}
          onCerrar={() => setRechazando(null)}
        />
      )}
    </Panel>
  );
}
