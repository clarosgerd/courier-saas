import { useEffect, useRef, useState } from 'react';
import { enviarFormulario, urlArchivo } from '@/api/cliente';
import type { Direccion } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Boton, Cargando } from '@comun/ui/basicos';
import { Modal } from '@comun/ui/Modal';

const DIAS = ['', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
/** `[1, 3, 5]` → `lun, mié, vie`. */
export const dias = (d: unknown) => ((d as number[] | null) ?? []).map((n) => DIAS[n]).join(', ');

/** Un archivo protegido (foto o audio de la dirección) como URL local mientras se ve. */
function useArchivo(ruta: string | null) {
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    if (!ruta) return;
    let vigente = true;
    let creada: string | null = null;
    urlArchivo(ruta)
      .then((u) => {
        creada = u;
        if (vigente) setUrl(u);
        else URL.revokeObjectURL(u);
      })
      .catch(() => vigente && setUrl(null));
    return () => {
      vigente = false;
      if (creada) URL.revokeObjectURL(creada);
      setUrl(null);
    };
  }, [ruta]);
  return url;
}

/** Foto de la fachada y nota de voz con indicaciones (hasta 60 s): ayudan al mensajero a encontrarla. */
export function Adjuntos({ direccion, invalidar, onCerrar }: { direccion: Direccion; invalidar: unknown[][]; onCerrar: () => void }) {
  const [version, setVersion] = useState(0);
  const [tiene, setTiene] = useState({ foto: direccion.tiene_foto, audio: direccion.tiene_audio });
  const foto = useArchivo(tiene.foto ? `/cli/direcciones/${direccion.id}/foto?v=${version}` : null);
  const audio = useArchivo(tiene.audio ? `/cli/direcciones/${direccion.id}/audio?v=${version}` : null);
  const entradaFoto = useRef<HTMLInputElement>(null);
  const entradaAudio = useRef<HTMLInputElement>(null);

  const subir = useGuardar(async (campos: { foto?: File; audio?: File }) => (await enviarFormulario<{ data: Direccion }>(`/cli/direcciones/${direccion.id}/adjuntos`, campos)).data, {
    invalidar,
    exito: 'Listo, lo guardamos',
    alTerminar: (d) => {
      setTiene({ foto: d.tiene_foto, audio: d.tiene_audio });
      setVersion((v) => v + 1);
    },
  });
  const elegir = (campo: 'foto' | 'audio') => (e: React.ChangeEvent<HTMLInputElement>) => {
    const f = e.target.files?.[0];
    e.target.value = '';
    if (f) subir.mutate({ [campo]: f });
  };

  return (
    <Modal abierto titulo={`Foto y nota de voz · ${direccion.alias || direccion.calle}`} onCerrar={onCerrar}>
      <div className="space-y-5">
        <section className="space-y-2">
          <b className="block text-sm">Foto de la fachada</b>
          {tiene.foto ? (
            foto ? (
              <img src={foto} alt="Fachada" className="max-h-64 rounded-marca border border-borde object-contain" />
            ) : (
              <Cargando />
            )
          ) : (
            <p className="text-sm text-tenue">Una foto ayuda al mensajero a reconocer el lugar.</p>
          )}
          <input ref={entradaFoto} type="file" accept="image/jpeg,image/png,image/webp" capture="environment" className="hidden" aria-label="Elegir foto" onChange={elegir('foto')} />
          <Boton variante="secundario" icono="add_a_photo" cargando={subir.isPending} onClick={() => entradaFoto.current?.click()}>
            {tiene.foto ? 'Cambiar foto' : 'Subir foto'}
          </Boton>
          {subir.errores.foto && <p className="text-xs text-peligro">{subir.errores.foto}</p>}
        </section>
        <section className="space-y-2">
          <b className="block text-sm">Nota de voz</b>
          {tiene.audio ? (
            audio ? (
              <audio src={audio} controls className="w-full" aria-label="Nota de voz" />
            ) : (
              <Cargando />
            )
          ) : (
            <p className="text-sm text-tenue">Cuenta cómo llegar, hasta 60 segundos.</p>
          )}
          <input ref={entradaAudio} type="file" accept="audio/*" className="hidden" aria-label="Elegir nota de voz" onChange={elegir('audio')} />
          <Boton variante="secundario" icono="mic" cargando={subir.isPending} onClick={() => entradaAudio.current?.click()}>
            {tiene.audio ? 'Cambiar nota de voz' : 'Subir nota de voz'}
          </Boton>
          {subir.errores.audio && <p className="text-xs text-peligro">{subir.errores.audio}</p>}
        </section>
      </div>
    </Modal>
  );
}
