import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import type { paths } from '@/api/schema';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { momento } from '@comun/ui/formato';
import { Insignia } from '@comun/ui/Tabla';

type Sesion = paths['/cli/sesiones']['get']['responses']['200']['content']['application/json']['data'][number];

/** Equipos con la sesión abierta: cerrar uno o "Cerrar todas las demás". */
export function Sesiones() {
  const q = useQuery({ queryKey: ['sesiones'], queryFn: async () => (await datos(api.GET('/cli/sesiones'))).data as Sesion[] });
  const otras = useGuardar(async () => datos(api.POST('/cli/sesiones/cerrar-otras')) as Promise<{ message: string }>, {
    invalidar: [['sesiones']],
    exito: (r) => r.message,
  });
  const cerrar = useGuardar(async (s: Sesion) => datos(api.DELETE('/cli/sesiones/{sesion}', { params: { path: { sesion: Number(s.id) } } })), {
    invalidar: [['sesiones']],
    exito: 'Sesión cerrada',
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const hayOtras = q.data.some((s) => !s.actual);

  return (
    <Panel
      titulo="Sesiones activas"
      subtitulo="Los equipos donde ingresaste. Si no reconoces alguno, ciérralo."
      accion={
        hayOtras && (
          <Boton variante="secundario" icono="logout" cargando={otras.isPending} onClick={() => otras.mutate(undefined)}>
            Cerrar todas las demás
          </Boton>
        )
      }
    >
      <ul className="divide-y divide-borde" aria-label="Sesiones">
        {q.data.map((s) => (
          <li key={s.id} className="flex items-center gap-3 py-3 text-sm">
            <span className="grid size-10 shrink-0 place-items-center rounded-marca bg-fondo text-tenue">
              <Icono nombre={/android|iphone|móvil|movil/i.test(s.equipo) ? 'smartphone' : 'computer'} />
            </span>
            <span className="min-w-0 flex-1">
              <b className="block">
                {s.equipo || 'Equipo sin nombre'} {s.actual && <Insignia tono="verde">Este equipo</Insignia>}
              </b>
              <small className="text-tenue">
                Ingresó el {momento(s.creada_en)} · último uso {momento(s.ultimo_uso ?? s.creada_en)}
              </small>
            </span>
            {!s.actual && (
              <Boton variante="secundario" icono="close" cargando={cerrar.isPending && cerrar.variables?.id === s.id} onClick={() => cerrar.mutate(s)} aria-label={`Cerrar la sesión de ${s.equipo}`}>
                Cerrar
              </Boton>
            )}
          </li>
        ))}
      </ul>
    </Panel>
  );
}
