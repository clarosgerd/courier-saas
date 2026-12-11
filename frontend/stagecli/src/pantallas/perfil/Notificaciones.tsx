import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSesion } from '@/auth/sesion';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Cargando, Panel } from '@comun/ui/basicos';

type Matriz = {
  canales: { codigo: string; nombre: string }[];
  eventos: { codigo: string; nombre: string; canales: Record<string, boolean> }[];
};

/** Qué avisos recibe quien envía y por qué canal (evento × canal). La define el administrador de la cuenta. */
export function Notificaciones() {
  const { perfil } = useSesion();
  const admin = !!perfil?.usuario.es_admin;
  const qc = useQueryClient();
  const q = useQuery({ queryKey: ['notificaciones'], queryFn: async () => (await datos(api.GET('/cli/notificaciones'))).data as unknown as Matriz });
  const [elegidos, setElegidos] = useState<Record<string, string[]>>({});

  const [cargada, setCargada] = useState<Matriz>();
  if (q.data && q.data !== cargada) {
    setCargada(q.data);
    setElegidos(
      Object.fromEntries(
        q.data.eventos.map((ev) => [
          ev.codigo,
          Object.entries(ev.canales)
            .filter(([, si]) => si)
            .map(([c]) => c),
        ]),
      ),
    );
  }

  const guardar = useGuardar(async () => datos(api.PUT('/cli/notificaciones', { body: { eventos: elegidos } as never })), {
    exito: 'Guardamos tus preferencias',
    alTerminar: (r) => qc.setQueryData(['notificaciones'], (r as unknown as { data: Matriz }).data),
  });

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const marcar = (evento: string, canal: string, si: boolean) =>
    setElegidos({ ...elegidos, [evento]: si ? [...(elegidos[evento] ?? []), canal] : (elegidos[evento] ?? []).filter((c) => c !== canal) });

  return (
    <Panel
      titulo="Notificaciones"
      subtitulo="Los avisos que te mandamos sobre tus envíos"
      accion={
        admin && (
          <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
            Guardar
          </Boton>
        )
      }
    >
      {!admin && <Aviso tono="info">Las define el administrador de tu cuenta.</Aviso>}
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-borde text-left text-xs font-semibold tracking-wide text-tenue uppercase">
              <th className="py-2 pr-3">Evento</th>
              {q.data.canales.map((c) => (
                <th key={c.codigo} className="px-3 py-2 text-center">
                  {c.nombre}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {q.data.eventos.map((ev) => (
              <tr key={ev.codigo} className="border-b border-borde last:border-0">
                <td className="py-3 pr-3 font-medium">{ev.nombre}</td>
                {q.data.canales.map((c) => (
                  <td key={c.codigo} className="px-3 py-3 text-center">
                    <input
                      type="checkbox"
                      className="size-4 accent-[var(--brand-primary)]"
                      aria-label={`${ev.nombre} por ${c.nombre}`}
                      checked={(elegidos[ev.codigo] ?? []).includes(c.codigo)}
                      disabled={!admin}
                      onChange={(e) => marcar(ev.codigo, c.codigo, e.target.checked)}
                    />
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {guardar.errores.eventos && <p className="mt-2 text-xs text-peligro">{guardar.errores.eventos}</p>}
    </Panel>
  );
}
