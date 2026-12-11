import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { textoDireccion, type Destinatario, type Direccion } from '@/api/catalogos';
import { useSesion } from '@/auth/sesion';
import { existe } from '@/rutas';
import { borradorDelPerfil, borradorParaDestinatario } from '@/pantallas/enviar/borrador';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Cargando, Icono, Panel, Vacio } from '@comun/ui/basicos';
import { diaCorto } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Adjuntos, dias } from './Adjuntos';
import { DialogoDireccion } from './DialogoDireccion';
import { DialogoDestinatario } from './Destinatarios';

type Ficha = Destinatario & { direcciones: Direccion[] };

/** Un destinatario: sus datos, sus direcciones de entrega y "Enviar a este destinatario". */
export function FichaDestinatario() {
  const { id = '' } = useParams();
  const { perfil } = useSesion();
  const navigate = useNavigate();
  const [editando, setEditando] = useState(false);
  const [direccion, setDireccion] = useState<Direccion | 'nueva' | null>(null);
  const [adjuntos, setAdjuntos] = useState<Direccion | null>(null);
  const [borrando, setBorrando] = useState<{ tipo: 'destinatario' } | { tipo: 'direccion'; d: Direccion } | null>(null);
  const q = useQuery({
    queryKey: ['destinatario', id],
    queryFn: async () => (await datos(api.GET('/cli/destinatarios/{destinatario}', { params: { path: { destinatario: Number(id) } } }))).data as unknown as Ficha,
  });
  const invalidar = [['destinatario', id], ['destinatarios']];

  const borrar = useGuardar(
    async () =>
      borrando?.tipo === 'direccion'
        ? datos(api.DELETE('/cli/direcciones/{direccion}', { params: { path: { direccion: Number(borrando.d.id) } } }))
        : datos(api.DELETE('/cli/destinatarios/{destinatario}', { params: { path: { destinatario: Number(id) } } })),
    {
      invalidar,
      exito: () => (borrando?.tipo === 'direccion' ? 'Dirección eliminada' : 'Destinatario eliminado'),
      alTerminar: () => {
        if (borrando?.tipo === 'destinatario') navigate('/libreta?ver=destinatarios', { replace: true });
        setBorrando(null);
      },
    },
  );

  if (q.isPending) return <Cargando />;
  if (q.isError) return <Aviso>{q.error.message}</Aviso>;
  const c = q.data;
  const enviar = (d?: Direccion) => navigate('/enviar', { state: { borrador: borradorParaDestinatario(borradorDelPerfil(perfil), c, d?.id) } });

  return (
    <div className="space-y-5">
      <Link to="/libreta?ver=destinatarios" className="inline-flex items-center gap-1 text-sm font-semibold text-marca-texto hover:underline">
        <Icono nombre="arrow_back" className="text-lg" /> Mis destinatarios
      </Link>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">{c.nombre}</h1>
          <p className="text-sm text-tenue">
            {[c.celular, c.empresa, c.email].filter(Boolean).join(' · ')}
            {c.ultimo_envio && ` · Último envío el ${diaCorto(c.ultimo_envio)}`}
          </p>
          {(c.documento || c.nit) && <p className="text-sm text-tenue">{[c.documento && `${c.documento.tipo} ${c.documento.numero}`, c.nit && `NIT ${c.nit}`].filter(Boolean).join(' · ')}</p>}
        </div>
        <div className="flex flex-wrap gap-2">
          {existe('/enviar') && (
            <Boton icono="send" onClick={() => enviar(c.direcciones.find((d) => d.predeterminada) ?? c.direcciones[0])}>
              Enviar a este destinatario
            </Boton>
          )}
          <Boton variante="secundario" icono="edit" onClick={() => setEditando(true)}>
            Editar datos
          </Boton>
          <Boton variante="fantasma" icono="delete" onClick={() => setBorrando({ tipo: 'destinatario' })}>
            Eliminar
          </Boton>
        </div>
      </div>

      <Panel
        titulo="Direcciones de entrega"
        accion={
          <Boton variante="secundario" icono="add_location_alt" onClick={() => setDireccion('nueva')}>
            Agregar dirección
          </Boton>
        }
      >
        {c.direcciones.length === 0 ? (
          <Vacio icono="home_pin" texto="Sin direcciones: agrega una o elige retiro en sucursal al enviar." />
        ) : (
          <ul className="divide-y divide-borde">
            {c.direcciones.map((d) => (
              <li key={d.id} className="flex flex-wrap items-start justify-between gap-3 py-3">
                <div className="min-w-0">
                  <b className="block">{d.alias || d.calle}</b>
                  <small className="block text-sm text-tenue">{textoDireccion(d)}</small>
                  {d.referencia && <small className="block text-sm text-tenue">{d.referencia}</small>}
                  {d.horario_recepcion?.length ? (
                    <small className="block text-sm text-tenue">Recibe: {d.horario_recepcion.map((h) => `${dias(h.dias)} ${h.desde}–${h.hasta}`).join('; ')}</small>
                  ) : null}
                  {!d.zona && <small className="block text-sm text-peligro">Fuera de cobertura</small>}
                </div>
                <div className="flex flex-wrap gap-1">
                  {existe('/enviar') && (
                    <Boton variante="fantasma" icono="send" onClick={() => enviar(d)} aria-label={`Enviar a ${d.alias || d.calle}`}>
                      Enviar aquí
                    </Boton>
                  )}
                  <Boton variante="fantasma" icono="edit" onClick={() => setDireccion(d)} aria-label={`Editar ${d.alias || d.calle}`} />
                  <Boton
                    variante="fantasma"
                    icono={d.tiene_foto || d.tiene_audio ? 'perm_media' : 'add_a_photo'}
                    onClick={() => setAdjuntos(d)}
                    aria-label={`Foto y nota de voz de ${d.alias || d.calle}`}
                  />
                  <Boton variante="fantasma" icono="delete" onClick={() => setBorrando({ tipo: 'direccion', d })} aria-label={`Eliminar ${d.alias || d.calle}`} />
                </div>
              </li>
            ))}
          </ul>
        )}
      </Panel>

      {editando && <DialogoDestinatario inicial={c} onCerrar={() => setEditando(false)} />}
      {direccion && (
        <DialogoDireccion
          titulo={direccion === 'nueva' ? 'Nueva dirección de entrega' : 'Editar dirección'}
          inicial={direccion === 'nueva' ? undefined : direccion}
          propia={false}
          invalidar={invalidar}
          guardar={(body) =>
            direccion === 'nueva'
              ? datos(api.POST('/cli/destinatarios/{destinatario}/direcciones', { params: { path: { destinatario: Number(id) } }, body: body as never }))
              : datos(api.PATCH('/cli/direcciones/{direccion}', { params: { path: { direccion: Number(direccion.id) } }, body: body as never }))
          }
          onCerrar={() => setDireccion(null)}
        />
      )}
      {adjuntos && <Adjuntos direccion={adjuntos} invalidar={invalidar} onCerrar={() => setAdjuntos(null)} />}
      {borrando && (
        <Modal
          abierto
          titulo={borrando.tipo === 'destinatario' ? 'Eliminar destinatario' : 'Eliminar dirección'}
          onCerrar={() => setBorrando(null)}
          pie={
            <>
              <Boton variante="fantasma" onClick={() => setBorrando(null)}>
                Volver
              </Boton>
              <Boton variante="peligro" cargando={borrar.isPending} onClick={() => borrar.mutate(undefined)}>
                Eliminar
              </Boton>
            </>
          }
        >
          <p className="text-sm">
            {borrando.tipo === 'destinatario' ? (
              <>
                ¿Eliminar a <b>{c.nombre}</b> y sus direcciones? Los envíos que ya le hiciste no cambian.
              </>
            ) : (
              <>
                ¿Eliminar <b>{borrando.d.alias || borrando.d.calle}</b>?
              </>
            )}
          </p>
        </Modal>
      )}
    </div>
  );
}
