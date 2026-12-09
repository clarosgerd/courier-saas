import { useState } from 'react';
import { Boton } from './basicos';
import { AreaTexto } from './campos';
import { Modal } from './Modal';

/** Pide un texto (motivo, observación) antes de una acción. */
export function DialogoTexto({
  titulo,
  etiqueta,
  textoBoton,
  obligatorio,
  peligro,
  cargando,
  error,
  children,
  onAceptar,
  onCerrar,
}: {
  titulo: string;
  etiqueta: string;
  textoBoton: string;
  obligatorio?: boolean;
  peligro?: boolean;
  cargando?: boolean;
  error?: string;
  children?: React.ReactNode;
  onAceptar: (texto: string) => void;
  onCerrar: () => void;
}) {
  const [texto, setTexto] = useState('');
  return (
    <Modal
      abierto
      titulo={titulo}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton variante={peligro ? 'peligro' : 'primario'} cargando={cargando} disabled={obligatorio && !texto.trim()} onClick={() => onAceptar(texto.trim())}>
            {textoBoton}
          </Boton>
        </>
      }
    >
      {children}
      <AreaTexto etiqueta={etiqueta + (obligatorio ? ' *' : '')} value={texto} onChange={(e) => setTexto(e.target.value)} error={error} autoFocus />
    </Modal>
  );
}

/** Muestra una contraseña temporal una sola vez (invitación o restablecer acceso). */
export function PasswordTemporal({ nombre, password, correoEnviado, onCerrar }: { nombre: string; password: string; correoEnviado: boolean; onCerrar: () => void }) {
  return (
    <Modal abierto titulo="Contraseña temporal" onCerrar={onCerrar} pie={<Boton onClick={onCerrar}>Listo</Boton>}>
      <p className="text-sm">
        {correoEnviado ? `Le mandamos la contraseña por correo a ${nombre}.` : `No se pudo mandar el correo: pasale la contraseña a ${nombre} por otro medio.`} Al entrar la va a tener que cambiar.
      </p>
      <div className="flex items-center justify-between rounded-marca border border-borde bg-fondo px-4 py-3">
        <code className="text-lg font-semibold tracking-wider">{password}</code>
        <Boton variante="secundario" icono="content_copy" onClick={() => navigator.clipboard?.writeText(password)}>
          Copiar
        </Boton>
      </div>
      <p className="text-xs text-tenue">No la vas a poder ver de nuevo: si se pierde, restablecé el acceso.</p>
    </Modal>
  );
}
