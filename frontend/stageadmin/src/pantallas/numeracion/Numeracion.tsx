import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { entero } from '@comun/ui/formato';

type Rango = {
  id: number;
  tipo: string;
  sucursal: { id: number; abreviatura: string; nombre: string } | null;
  dispositivo: { id: number; modelo: string; estado: string; usuario: string } | null;
  desde: number;
  hasta: number;
  siguiente: number;
  disponibles: number;
  consumido_pct: number;
  agotado: boolean;
  alerta: boolean;
  activo: boolean;
};
type Respuesta = { data: Rango[]; meta: { tipos: string[]; umbral_alerta_pct: number; en_alerta: number } };

const NOMBRES: Record<string, string> = { GUIA: 'Guías', AWB: 'AWB (aéreo)', CONTENEDOR: 'Contenedores', MANIFIESTO: 'Manifiestos', DESPACHO: 'Despachos', BOX: 'Casillero (BOX)' };

/** ADM-18 · Numeración: rangos por tipo de documento, de la empresa, de una sucursal o de un celular (offline). */
export function Numeracion() {
  const [tipo, setTipo] = useState('');
  const [editando, setEditando] = useState<Rango | 'nuevo' | null>(null);
  const q = useQuery({
    queryKey: ['numeracion', tipo],
    queryFn: async () => (await datos(api.GET('/admin/numeracion', { params: { query: tipo ? { tipo: tipo as never } : {} } }))) as unknown as Respuesta,
  });

  return (
    <>
      <Encabezado
        titulo="Numeración de guías y documentos"
        subtitulo="Rangos de números por tipo; los de un celular permiten emitir sin conexión."
        accion={
          <Boton icono="add" onClick={() => setEditando('nuevo')}>
            Asignar rango
          </Boton>
        }
      />
      {q.data && q.data.meta.en_alerta > 0 && (
        <div className="mb-4">
          <Aviso tono="alerta">
            {q.data.meta.en_alerta} rango(s) pasaron el {q.data.meta.umbral_alerta_pct}% de uso: asigná uno nuevo antes de que se agoten.
          </Aviso>
        </div>
      )}
      <Panel>
        <div className="mb-4 w-56">
          <Selector etiqueta="Tipo" value={tipo} vacio="Todos" onChange={(e) => setTipo(e.target.value)} opciones={(q.data?.meta.tipos ?? Object.keys(NOMBRES)).map((t) => ({ valor: t, texto: NOMBRES[t] ?? t }))} />
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={q.data.data}
            clave={(r) => r.id}
            onFila={setEditando}
            columnas={[
              { titulo: 'Tipo', celda: (r) => <b className="font-medium">{NOMBRES[r.tipo] ?? r.tipo}</b> },
              { titulo: 'De', celda: (r) => (r.dispositivo ? `${r.dispositivo.usuario} · ${r.dispositivo.modelo}` : r.sucursal ? `${r.sucursal.abreviatura} · ${r.sucursal.nombre}` : 'Toda la empresa') },
              { titulo: 'Rango', celda: (r) => `${entero(r.desde)} – ${entero(r.hasta)}` },
              { titulo: 'Siguiente', celda: (r) => entero(r.siguiente) },
              {
                titulo: 'Uso',
                celda: (r) => (
                  <span className="flex items-center gap-2">
                    <i className="h-2 w-24 overflow-hidden rounded-full bg-fondo">
                      <em className={`block h-full ${r.alerta || r.agotado ? 'bg-peligro' : 'bg-marca'}`} style={{ width: `${Math.min(100, r.consumido_pct)}%` }} />
                    </i>
                    <small>{r.consumido_pct.toLocaleString('es-BO', { maximumFractionDigits: 1 })}%</small>
                  </span>
                ),
              },
              { titulo: 'Disponibles', celda: (r) => entero(r.disponibles), className: 'text-right' },
              { titulo: 'Estado', celda: (r) => (r.agotado ? <Insignia tono="rojo">Agotado</Insignia> : !r.activo ? <Insignia>Inactivo</Insignia> : r.alerta ? <Insignia tono="amarillo">Por agotarse</Insignia> : <Insignia tono="verde">Activo</Insignia>) },
            ]}
          />
        )}
      </Panel>
      {editando === 'nuevo' && <NuevoRango tipos={q.data?.meta.tipos ?? Object.keys(NOMBRES)} onCerrar={() => setEditando(null)} />}
      {editando && editando !== 'nuevo' && <EditarRango r={editando} onCerrar={() => setEditando(null)} />}
    </>
  );
}

function NuevoRango({ tipos, onCerrar }: { tipos: string[]; onCerrar: () => void }) {
  const { puede } = useSesion();
  const sucursales = useSucursales();
  const dispositivos = useQuery({
    queryKey: ['dispositivos'],
    enabled: puede('usuario.gestionar'),
    queryFn: async () => (await datos(api.GET('/admin/dispositivos'))).data as unknown as { id: number; modelo: string; estado: string; usuario: { nombre: string } | null }[],
  });
  const [f, setF] = useState({ tipo: 'GUIA', ambito: 'empresa', sucursal_id: '', dispositivo_id: '', desde: '', hasta: '' });
  const g = useGuardar((body: Record<string, unknown>) => datos(api.POST('/admin/numeracion', { body: body as never })), { invalidar: [['numeracion']], exito: 'Rango asignado', alTerminar: onCerrar });
  return (
    <Modal
      abierto
      titulo="Asignar rango"
      onCerrar={onCerrar}
      pie={
        <Boton
          icono="save"
          cargando={g.isPending}
          onClick={() =>
            g.mutate({
              tipo: f.tipo,
              desde: Number(f.desde),
              hasta: Number(f.hasta),
              sucursal_id: f.ambito === 'sucursal' && f.sucursal_id ? Number(f.sucursal_id) : null,
              dispositivo_id: f.ambito === 'dispositivo' && f.dispositivo_id ? Number(f.dispositivo_id) : null,
            })
          }
        >
          Asignar
        </Boton>
      }
    >
      <Grilla>
        <Selector etiqueta="Tipo *" value={f.tipo} onChange={(e) => setF({ ...f, tipo: e.target.value })} opciones={tipos.map((t) => ({ valor: t, texto: NOMBRES[t] ?? t }))} error={g.errores.tipo} />
        <Selector
          etiqueta="Para"
          value={f.ambito}
          onChange={(e) => setF({ ...f, ambito: e.target.value })}
          opciones={[
            { valor: 'empresa', texto: 'Toda la empresa' },
            { valor: 'sucursal', texto: 'Una sucursal' },
            ...(puede('usuario.gestionar') ? [{ valor: 'dispositivo', texto: 'Un celular (offline)' }] : []),
          ]}
        />
        {f.ambito === 'sucursal' && (
          <Selector etiqueta="Sucursal *" value={f.sucursal_id} vacio="Elegí" onChange={(e) => setF({ ...f, sucursal_id: e.target.value })} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))} error={g.errores.sucursal_id} />
        )}
        {f.ambito === 'dispositivo' && (
          <Selector
            etiqueta="Celular *"
            value={f.dispositivo_id}
            vacio="Elegí"
            onChange={(e) => setF({ ...f, dispositivo_id: e.target.value })}
            opciones={(dispositivos.data ?? []).filter((d) => d.estado === 'ACTIVO').map((d) => ({ valor: d.id, texto: `${d.usuario?.nombre ?? 'Sin usuario'} · ${d.modelo}` }))}
            error={g.errores.dispositivo_id}
          />
        )}
        <Campo etiqueta="Desde *" type="number" min={1} value={f.desde} onChange={(e) => setF({ ...f, desde: e.target.value })} error={g.errores.desde} />
        <Campo etiqueta="Hasta *" type="number" min={1} value={f.hasta} onChange={(e) => setF({ ...f, hasta: e.target.value })} error={g.errores.hasta} />
      </Grilla>
    </Modal>
  );
}

function EditarRango({ r, onCerrar }: { r: Rango; onCerrar: () => void }) {
  const [f, setF] = useState({ hasta: String(r.hasta), activo: r.activo });
  const g = useGuardar((body: { hasta: number; activo: boolean }) => datos(api.PATCH('/admin/numeracion/{rango}', { params: { path: { rango: r.id } as never }, body })), { invalidar: [['numeracion']], exito: 'Rango guardado', alTerminar: onCerrar });
  return (
    <Modal
      abierto
      titulo={`${NOMBRES[r.tipo] ?? r.tipo} · ${entero(r.desde)} – ${entero(r.hasta)}`}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate({ hasta: Number(f.hasta), activo: f.activo })}>
          Guardar
        </Boton>
      }
    >
      <p className="text-sm text-tenue">
        Siguiente número: <b>{entero(r.siguiente)}</b>. Se puede achicar hasta lo ya usado o ampliar sin pisar otro rango.
      </p>
      <Campo etiqueta="Hasta" type="number" min={r.siguiente - 1} value={f.hasta} onChange={(e) => setF({ ...f, hasta: e.target.value })} error={g.errores.hasta} />
      <Interruptor etiqueta="Activo" checked={f.activo} onChange={(v) => setF({ ...f, activo: v })} />
    </Modal>
  );
}
