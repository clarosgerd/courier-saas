import { useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useCatalogos, type Destinatario } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { diaCorto } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Tabla } from '@comun/ui/Tabla';

/** Mis destinatarios: los frecuentes primero (último envío), con búsqueda por nombre, celular o empresa. */
export function Destinatarios() {
  const navigate = useNavigate();
  const [texto, setTexto] = useState('');
  const [q, setQ] = useState('');
  const [nuevo, setNuevo] = useState(false);
  const lista = useQuery({
    queryKey: ['destinatarios', q],
    queryFn: async () => (await datos(api.GET('/cli/destinatarios', { params: { query: q ? { q } : {} } }))).data,
    placeholderData: keepPreviousData,
  });
  const buscar = (e: FormEvent) => {
    e.preventDefault();
    setQ(texto.trim());
  };
  const abrir = (d: Destinatario) => navigate(`/libreta/destinatarios/${d.id}`);

  return (
    <Panel>
      <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
        <form onSubmit={buscar} role="search" className="flex flex-1 items-end gap-2 sm:max-w-md">
          <div className="flex-1">
            <Campo etiqueta="Buscar destinatario" name="q" placeholder="Nombre, celular o empresa" value={texto} onChange={(e) => setTexto(e.target.value)} />
          </div>
          <Boton type="submit" variante="secundario" icono="search" aria-label="Buscar" />
        </form>
        <Boton icono="person_add" onClick={() => setNuevo(true)}>
          Nuevo destinatario
        </Boton>
      </div>
      {lista.isPending ? (
        <Cargando />
      ) : lista.isError ? (
        <Aviso>{lista.error.message}</Aviso>
      ) : (
        <Tabla
          filas={lista.data}
          clave={(d) => d.id}
          onFila={abrir}
          vacio={q ? 'Nadie coincide con esa búsqueda.' : 'Todavía no tienes destinatarios. Se guardan solos al enviar, o agrégalos aquí.'}
          columnas={[
            {
              titulo: 'Nombre',
              celda: (d) => (
                <span>
                  <b className="block">{d.nombre}</b>
                  {d.empresa && <small className="text-tenue">{d.empresa}</small>}
                </span>
              ),
            },
            { titulo: 'Celular', celda: (d) => d.celular },
            {
              titulo: 'Direcciones',
              celda: (d) => (
                <span className="inline-flex items-center gap-1">
                  <Icono nombre="home_pin" className="text-lg text-tenue" /> {d.direcciones_count}
                </span>
              ),
              className: 'hidden sm:table-cell',
            },
            { titulo: 'Último envío', celda: (d) => (d.ultimo_envio ? diaCorto(d.ultimo_envio) : 'Nunca'), className: 'hidden md:table-cell' },
          ]}
        />
      )}
      {nuevo && <DialogoDestinatario onCerrar={() => setNuevo(false)} onGuardado={(d) => navigate(`/libreta/destinatarios/${d.id}`)} />}
    </Panel>
  );
}

type Datos = { nombre: string; celular: string; empresa: string; email: string; tipo_documento_codigo: string; nro_documento: string; nit: string };

const desde = (d?: Destinatario): Datos => ({
  nombre: d?.nombre ?? '',
  celular: d?.celular ?? '',
  empresa: d?.empresa ?? '',
  email: d?.email ?? '',
  tipo_documento_codigo: d?.documento?.tipo ?? 'CI',
  nro_documento: d?.documento?.numero ?? '',
  nit: d?.nit ?? '',
});

/** Nuevo destinatario o editar sus datos. */
export function DialogoDestinatario({ inicial, onCerrar, onGuardado }: { inicial?: Destinatario; onCerrar: () => void; onGuardado?: (d: Destinatario) => void }) {
  const catalogos = useCatalogos();
  const [f, setF] = useState<Datos>(desde(inicial));
  const m = useGuardar(
    async () => {
      const body = {
        nombre: f.nombre.trim(),
        celular: f.celular.trim(),
        empresa: f.empresa.trim() || null,
        email: f.email.trim() || null,
        tipo_documento_codigo: f.nro_documento.trim() ? f.tipo_documento_codigo : null,
        nro_documento: f.nro_documento.trim() || null,
        nit: f.nit.trim() || null,
      };
      const r = inicial
        ? await datos(api.PATCH('/cli/destinatarios/{destinatario}', { params: { path: { destinatario: Number(inicial.id) } }, body: body as never }))
        : await datos(api.POST('/cli/destinatarios', { body: body as never }));
      return r.data as unknown as Destinatario;
    },
    {
      invalidar: [['destinatarios'], ['destinatario']],
      exito: inicial ? 'Datos actualizados' : 'Destinatario guardado',
      alTerminar: (d) => {
        onCerrar();
        onGuardado?.(d);
      },
    },
  );
  const campo = (k: keyof Datos) => ({ name: k, value: f[k], error: m.errores[k], onChange: (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value }) });

  return (
    <Modal
      abierto
      titulo={inicial ? 'Editar destinatario' : 'Nuevo destinatario'}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton cargando={m.isPending} disabled={!f.nombre.trim() || !f.celular.trim()} onClick={() => m.mutate(undefined)}>
            Guardar
          </Boton>
        </>
      }
    >
      <div className="space-y-3">
        <Campo etiqueta="Nombre" {...campo('nombre')} />
        <Campo etiqueta="Celular" inputMode="tel" ayuda="Le avisamos por WhatsApp cómo va su envío" {...campo('celular')} />
        <div className="grid gap-3 sm:grid-cols-2">
          <Campo etiqueta="Empresa (opcional)" {...campo('empresa')} />
          <Campo etiqueta="Correo (opcional)" type="email" {...campo('email')} />
        </div>
        <div className="grid gap-3 sm:grid-cols-[10rem_1fr]">
          <Selector etiqueta="Documento" {...campo('tipo_documento_codigo')} opciones={(catalogos.data?.tipos_documento ?? []).map((t) => ({ valor: t.codigo, texto: t.descripcion }))} />
          <Campo etiqueta="Número (opcional)" ayuda="Lo pedimos para envíos asegurados" {...campo('nro_documento')} />
        </div>
        <Campo etiqueta="NIT (opcional)" {...campo('nit')} />
      </div>
    </Modal>
  );
}
