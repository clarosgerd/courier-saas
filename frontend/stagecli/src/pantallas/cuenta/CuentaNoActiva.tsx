import { Link } from 'react-router';
import { useQueryClient } from '@tanstack/react-query';
import { useSesion } from '@/auth/sesion';
import { existe } from '@/rutas';
import { Boton, clasesBoton, Icono, Panel } from '@comun/ui/basicos';

const ESTADOS: Record<string, { icono: string; titulo: string; texto: string; tono: string }> = {
  PENDIENTE: {
    icono: 'hourglass_top',
    titulo: 'Recibimos tu solicitud',
    texto: 'La empresa está revisando tu cuenta. Te avisaremos por WhatsApp cuando esté activa.',
    tono: 'bg-alerta/15 text-tinta',
  },
  RECHAZADO: { icono: 'block', titulo: 'Tu solicitud fue rechazada', texto: 'Si crees que es un error, comunícate con la empresa.', tono: 'bg-peligro/10 text-peligro' },
};
const BLOQUEADA = { icono: 'lock', titulo: 'Tu cuenta está bloqueada', texto: 'Comunícate con la empresa para volver a usarla.', tono: 'bg-peligro/10 text-peligro' };

/** El cliente ingresó pero su cuenta no está activa (pendiente, rechazada o bloqueada): solo puede cotizar. */
export function CuentaNoActiva() {
  const { perfil } = useSesion();
  const qc = useQueryClient();
  if (!perfil) return null;
  const e = ESTADOS[perfil.cliente.estado] ?? BLOQUEADA;
  return (
    <div className="mx-auto max-w-xl pt-6">
      <Panel>
        <div className="space-y-4 py-4 text-center">
          <span className={`mx-auto grid size-16 place-items-center rounded-full ${e.tono}`}>
            <Icono nombre={e.icono} className="text-3xl" />
          </span>
          <h1 className="text-xl font-bold">{e.titulo}</h1>
          <p className="text-tenue">{e.texto}</p>
          {perfil.cliente.motivo_rechazo && (
            <p className="rounded-marca bg-fondo px-4 py-3 text-sm">
              <b>Motivo:</b> {perfil.cliente.motivo_rechazo}
            </p>
          )}
          <div className="flex flex-wrap justify-center gap-3 pt-2">
            {existe('/cotizar') && (
              <Link to="/cotizar" className={clasesBoton()}>
                <Icono nombre="calculate" className="text-lg" /> Cotizar un envío
              </Link>
            )}
            <Boton variante="secundario" icono="refresh" onClick={() => qc.invalidateQueries({ queryKey: ['me'] })}>
              Ver si ya está activa
            </Boton>
          </div>
        </div>
      </Panel>
    </div>
  );
}
