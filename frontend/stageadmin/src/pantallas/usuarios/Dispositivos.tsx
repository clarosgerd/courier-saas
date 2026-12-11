import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Cargando, Panel } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Dispositivo = {
  id: number;
  identificador: string;
  modelo: string | null;
  plataforma: string | null;
  version_app: string | null;
  estado: 'PENDIENTE' | 'ACTIVO' | 'REVOCADO';
  usuario: { id: number; nombre: string; rol: string } | null;
  registrado_en: string | null;
  aprobado: { por: string | null; en: string } | null;
  revocado: { por: string | null; en: string; motivo: string | null } | null;
  ultima_sincronizacion_en: string | null;
  horas_sin_sincronizar: number | null;
};

const TONO = { PENDIENTE: 'amarillo', ACTIVO: 'verde', REVOCADO: 'rojo' } as const;
const fecha = (iso: string | null) => (iso ? new Date(iso).toLocaleString('es-BO', { dateStyle: 'short', timeStyle: 'short' }) : '—');
const sinSincronizar = (h: number | null) => (h == null ? 'Nunca' : h < 1 ? 'Recién' : h < 48 ? `Hace ${h} h` : `Hace ${Math.floor(h / 24)} días`);

/** Pestaña Dispositivos: los celulares que registran los mensajeros; se aprueban o revocan. */
export function Dispositivos() {
  const [estado, setEstado] = useState('');
  const [revocando, setRevocando] = useState<Dispositivo | null>(null);
  const q = useQuery({
    queryKey: ['dispositivos', estado],
    queryFn: async () =>
      (await datos(api.GET('/admin/dispositivos', { params: { query: (estado ? { estado } : {}) as never } }))) as unknown as { data: Dispositivo[]; meta: { pendientes: number; exigir_dispositivo: boolean } },
  });
  const aprobar = useGuardar((id: number) => datos(api.POST('/admin/dispositivos/{dispositivo}/aprobar', { params: { path: { dispositivo: id } as never } })), { invalidar: [['dispositivos']], exito: 'Celular aprobado' });
  const revocar = useGuardar(
    async ({ id, motivo }: { id: number; motivo: string }) => (await datos(api.POST('/admin/dispositivos/{dispositivo}/revocar', { params: { path: { dispositivo: id } as never }, body: { motivo } }))) as unknown as { data: { sesiones_cerradas: number } },
    { invalidar: [['dispositivos']], exito: (r) => `Celular revocado${r.data.sesiones_cerradas ? ` · ${r.data.sesiones_cerradas} sesión(es) cerrada(s)` : ''}`, alTerminar: () => setRevocando(null) },
  );

  return (
    <Panel>
      {q.data && !q.data.meta.exigir_dispositivo && (
        <Aviso tono="info">La empresa no exige dispositivo aprobado: los mensajeros pueden trabajar desde cualquier celular. Se activa en Empresa y parámetros → Operación.</Aviso>
      )}
      {!!q.data?.meta.pendientes && <Aviso tono="alerta">{q.data.meta.pendientes} celular(es) esperando aprobación.</Aviso>}
      <div className="my-4 w-56">
        <Selector
          etiqueta="Estado"
          value={estado}
          vacio="Todos"
          onChange={(e) => setEstado(e.target.value)}
          opciones={[
            { valor: 'PENDIENTE', texto: 'Pendientes' },
            { valor: 'ACTIVO', texto: 'Activos' },
            { valor: 'REVOCADO', texto: 'Revocados' },
          ]}
        />
      </div>
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <Tabla
          filas={q.data.data}
          clave={(d) => d.id}
          vacio="No hay celulares registrados."
          columnas={[
            {
              titulo: 'Celular',
              celda: (d) => (
                <div>
                  <b className="font-medium">{d.modelo ?? 'Sin modelo'}</b>
                  <small className="block text-tenue">
                    {d.identificador}
                    {d.plataforma ? ` · ${d.plataforma.toLowerCase()}` : ''}
                    {d.version_app ? ` · app ${d.version_app}` : ''}
                  </small>
                </div>
              ),
            },
            { titulo: 'Usuario', celda: (d) => d.usuario?.nombre ?? '—' },
            { titulo: 'Registrado', celda: (d) => <span className="text-tenue">{fecha(d.registrado_en)}</span> },
            {
              titulo: 'Última sincronización',
              celda: (d) => <span className={d.horas_sin_sincronizar != null && d.horas_sin_sincronizar >= 48 && d.estado === 'ACTIVO' ? 'text-peligro' : 'text-tenue'}>{sinSincronizar(d.horas_sin_sincronizar)}</span>,
            },
            {
              titulo: 'Estado',
              celda: (d) => (
                <div>
                  <Insignia tono={TONO[d.estado]}>{d.estado === 'PENDIENTE' ? 'Pendiente' : d.estado === 'ACTIVO' ? 'Activo' : 'Revocado'}</Insignia>
                  {d.revocado?.motivo && <small className="block text-xs text-tenue">{d.revocado.motivo}</small>}
                </div>
              ),
            },
            {
              titulo: '',
              className: 'text-right whitespace-nowrap',
              celda: (d) => (
                <div className="flex justify-end gap-2">
                  {d.estado !== 'ACTIVO' && (
                    <Boton variante="secundario" icono="check" cargando={aprobar.isPending && aprobar.variables === d.id} onClick={() => aprobar.mutate(d.id)}>
                      Aprobar
                    </Boton>
                  )}
                  {d.estado !== 'REVOCADO' && (
                    <Boton variante="fantasma" icono="block" onClick={() => setRevocando(d)}>
                      Revocar
                    </Boton>
                  )}
                </div>
              ),
            },
          ]}
        />
      )}
      {revocando && (
        <DialogoTexto
          titulo={`Revocar ${revocando.modelo ?? revocando.identificador}`}
          etiqueta="Motivo"
          textoBoton="Revocar"
          obligatorio
          peligro
          cargando={revocar.isPending}
          error={revocar.errores.motivo ?? revocar.errores.dispositivo}
          onCerrar={() => setRevocando(null)}
          onAceptar={(motivo) => revocar.mutate({ id: revocando.id, motivo })}
        >
          <p className="text-sm">Se cierran en el acto las sesiones abiertas desde ese celular{revocando.usuario ? ` de ${revocando.usuario.nombre}` : ''}.</p>
        </DialogoTexto>
      )}
    </Panel>
  );
}
