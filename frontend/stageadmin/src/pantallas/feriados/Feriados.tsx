import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { hoy } from '@comun/ui/formato';

type Feriado = { id: number; fecha: string; nombre: string; departamento: string | null; importado: boolean };

const fechaLarga = (iso: string) => new Date(`${iso}T12:00:00`).toLocaleDateString('es-BO', { weekday: 'long', day: 'numeric', month: 'long' });

/** Feriados nacionales y departamentales: no cuentan como días hábiles (fechas estimadas, recojos). */
export function Feriados() {
  const actual = Number(hoy().slice(0, 4));
  const [anio, setAnio] = useState(actual);
  const [departamento, setDepartamento] = useState('');
  const [editando, setEditando] = useState<Partial<Feriado> | null>(null);
  const q = useQuery({
    queryKey: ['feriados', anio, departamento],
    queryFn: async () => (await datos(api.GET('/admin/feriados', { params: { query: { anio, ...(departamento ? { departamento } : {}) } } }))) as unknown as { data: Feriado[]; departamentos: string[] },
  });
  const importar = useGuardar(() => datos(api.POST('/admin/feriados/importar', { body: { anio } })), {
    invalidar: [['feriados']],
    exito: (r) => `Feriados de ${r.data.anio}: ${r.data.agregados} agregados${r.data.ya_estaban ? `, ${r.data.ya_estaban} ya estaban` : ''}`,
  });
  const borrar = useGuardar((id: number) => datos(api.DELETE('/admin/feriados/{feriado}', { params: { path: { feriado: id } as never } })), { invalidar: [['feriados']], exito: 'Feriado borrado' });

  return (
    <>
      <Encabezado
        titulo="Feriados"
        subtitulo="Los días que no se trabaja: no cuentan para las fechas estimadas ni para los recojos programados."
        accion={
          <div className="flex gap-2">
            <Boton variante="secundario" icono="download" cargando={importar.isPending} onClick={() => importar.mutate(undefined)}>
              Importar los de Bolivia {anio}
            </Boton>
            <Boton icono="add" onClick={() => setEditando({ fecha: `${anio}-01-01` })}>
              Feriado
            </Boton>
          </div>
        }
      />
      <Panel>
        <div className="mb-4 flex flex-wrap items-end gap-3">
          <div className="flex items-center gap-1">
            <button aria-label="Año anterior" onClick={() => setAnio(anio - 1)} className="rounded-marca p-2 hover:bg-fondo">
              <Icono nombre="chevron_left" />
            </button>
            <b className="w-14 text-center text-lg">{anio}</b>
            <button aria-label="Año siguiente" onClick={() => setAnio(anio + 1)} className="rounded-marca p-2 hover:bg-fondo">
              <Icono nombre="chevron_right" />
            </button>
          </div>
          <div className="w-56">
            <Selector etiqueta="Departamento" value={departamento} vacio="Todos" onChange={(e) => setDepartamento(e.target.value)} opciones={(q.data?.departamentos ?? []).map((d) => ({ valor: d, texto: d }))} />
          </div>
        </div>
        {q.isPending && <Cargando />}
        {q.isError && <Aviso>{q.error.message}</Aviso>}
        {q.data && (
          <Tabla
            filas={q.data.data}
            clave={(f) => f.id}
            onFila={setEditando}
            vacio={`No hay feriados cargados para ${anio}. Usá “Importar los de Bolivia”.`}
            columnas={[
              { titulo: 'Fecha', celda: (f) => <span className="capitalize">{fechaLarga(f.fecha)}</span> },
              { titulo: 'Feriado', celda: (f) => <b className="font-medium">{f.nombre}</b> },
              { titulo: 'Alcance', celda: (f) => (f.departamento ? <Insignia tono="azul">{f.departamento}</Insignia> : <Insignia tono="marca">Nacional</Insignia>) },
              { titulo: 'Origen', celda: (f) => (f.importado ? 'Importado' : 'Cargado a mano') },
              {
                titulo: '',
                className: 'text-right',
                celda: (f) => (
                  <button
                    aria-label={`Borrar ${f.nombre}`}
                    onClick={(e) => {
                      e.stopPropagation();
                      if (confirm(`¿Borrar “${f.nombre}”?`)) borrar.mutate(f.id);
                    }}
                    className="rounded-marca p-1 text-tenue hover:text-peligro"
                  >
                    <Icono nombre="delete" />
                  </button>
                ),
              },
            ]}
          />
        )}
      </Panel>
      {editando && <FormFeriado f={editando} departamentos={q.data?.departamentos ?? []} onCerrar={() => setEditando(null)} />}
    </>
  );
}

function FormFeriado({ f, departamentos, onCerrar }: { f: Partial<Feriado>; departamentos: string[]; onCerrar: () => void }) {
  const [v, setV] = useState({ fecha: f.fecha ?? '', nombre: f.nombre ?? '', departamento: f.departamento ?? '' });
  const g = useGuardar(
    (body: { fecha: string; nombre: string; departamento: string | null }) =>
      f.id ? datos(api.PATCH('/admin/feriados/{feriado}', { params: { path: { feriado: f.id } as never }, body })) : datos(api.POST('/admin/feriados', { body })),
    { invalidar: [['feriados']], exito: 'Feriado guardado', alTerminar: onCerrar },
  );
  return (
    <Modal
      abierto
      titulo={f.id ? 'Editar feriado' : 'Nuevo feriado'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate({ ...v, departamento: v.departamento || null })}>
          Guardar
        </Boton>
      }
    >
      <Campo etiqueta="Fecha *" type="date" value={v.fecha} onChange={(e) => setV({ ...v, fecha: e.target.value })} error={g.errores.fecha} />
      <Campo etiqueta="Nombre *" value={v.nombre} onChange={(e) => setV({ ...v, nombre: e.target.value })} error={g.errores.nombre} />
      <Selector etiqueta="Departamento" value={v.departamento} vacio="Nacional (todo el país)" onChange={(e) => setV({ ...v, departamento: e.target.value })} opciones={departamentos.map((d) => ({ valor: d, texto: d }))} error={g.errores.departamento} />
    </Modal>
  );
}
