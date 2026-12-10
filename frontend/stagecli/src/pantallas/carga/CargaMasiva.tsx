import { useRef, useState, type DragEvent, type FormEvent } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Route, Routes, useNavigate } from 'react-router';
import { api, datos, descargar, enviarFormulario, ErrorApi } from '@/api/cliente';
import { Encabezado } from '@/ui/Shell';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { bs, momento } from '@comun/ui/formato';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { DetalleCarga } from './DetalleCarga';
import { OrigenYServicio, origenCuerpo } from './Origen';
import { ESTADO_CARGA, type Carga, type DetalleCarga as Detalle } from './tipos';

/** CLI-13 · Carga masiva desde Excel: subir la plantilla, revisar las filas y crear todas las guías. */
export function CargaMasiva() {
  return (
    <Routes>
      <Route index element={<Inicio />} />
      <Route path=":carga" element={<DetalleCarga />} />
    </Routes>
  );
}

function Inicio() {
  const navigate = useNavigate();
  const avisar = useAviso();
  const lista = useQuery({ queryKey: ['cargas-masivas'], queryFn: async () => (await datos(api.GET('/cli/cargas-masivas'))).data as unknown as Carga[] });

  return (
    <div className="space-y-5">
      <Encabezado
        titulo="Carga masiva"
        subtitulo="Muchos envíos de una vez desde un Excel"
        accion={
          <Boton variante="secundario" icono="download" onClick={() => descargar('/cli/cargas-masivas/plantilla', 'plantilla-carga-masiva.xlsx').catch((e: Error) => avisar(e.message, 'peligro'))}>
            Descargar plantilla
          </Boton>
        }
      />
      <SubirCarga onSubida={(c) => navigate(`/carga-masiva/${c.id}`)} />
      <Panel titulo="Mis cargas">
        {lista.isPending ? (
          <Cargando />
        ) : lista.isError ? (
          <Aviso>{lista.error.message}</Aviso>
        ) : (
          <Tabla
            filas={lista.data}
            clave={(c) => c.id}
            onFila={(c) => navigate(`/carga-masiva/${c.id}`)}
            vacio="Todavía no subiste ninguna carga."
            columnas={[
              {
                titulo: 'Archivo',
                celda: (c) => (
                  <span>
                    <b className="block">{c.archivo}</b>
                    <small className="text-tenue">{momento(c.creada_en)}</small>
                  </span>
                ),
              },
              { titulo: 'Guías', celda: (c) => (c.estado === 'BORRADOR' ? `${c.resumen.a_crear} de ${c.resumen.filas}` : c.estado === 'CANCELADA' ? '—' : `${c.progreso.creadas} creadas`) },
              { titulo: 'Total', celda: (c) => bs(c.resumen.total) },
              { titulo: 'Estado', celda: (c) => <Insignia tono={ESTADO_CARGA[c.estado]?.tono ?? 'gris'}>{ESTADO_CARGA[c.estado]?.texto ?? c.estado}</Insignia> },
            ]}
          />
        )}
      </Panel>
    </div>
  );
}

/** Paso 1: de dónde salen, servicio por defecto y el archivo (arrastrarlo o elegirlo). */
function SubirCarga({ onSubida }: { onSubida: (c: Detalle) => void }) {
  const qc = useQueryClient();
  const ref = useRef<HTMLInputElement>(null);
  const [archivo, setArchivo] = useState<File | null>(null);
  const [origen, setOrigen] = useState('');
  const [servicio, setServicio] = useState('');
  const [encima, setEncima] = useState(false);
  const [errores, setErrores] = useState<Record<string, string>>({});
  const [error, setError] = useState<string | null>(null);
  const [subiendo, setSubiendo] = useState(false);

  const soltar = (e: DragEvent) => {
    e.preventDefault();
    setEncima(false);
    const f = e.dataTransfer.files[0];
    if (f) setArchivo(f);
  };
  const enviar = async (e: FormEvent) => {
    e.preventDefault();
    if (!archivo) return;
    setErrores({});
    setError(null);
    setSubiendo(true);
    try {
      const r = await enviarFormulario<{ data: Detalle }>('/cli/cargas-masivas', { archivo, ...(origen ? origenCuerpo(origen) : {}), servicio_id: servicio ? Number(servicio) : null });
      qc.invalidateQueries({ queryKey: ['cargas-masivas'] });
      onSubida(r.data);
    } catch (err) {
      if (err instanceof ErrorApi && Object.keys(err.campos).length) setErrores(Object.fromEntries(Object.entries(err.campos).map(([k, v]) => [k, v[0]])));
      else setError((err as Error).message);
    } finally {
      setSubiendo(false);
    }
  };

  return (
    <Panel titulo="Nueva carga" subtitulo="Completa la plantilla (hasta 500 filas) y súbela: revisamos cada fila antes de crear nada">
      <form onSubmit={enviar} className="space-y-4">
        <OrigenYServicio origen={origen} servicio={servicio} onOrigen={setOrigen} onServicio={setServicio} errores={errores} />
        <div
          onDragOver={(e) => {
            e.preventDefault();
            setEncima(true);
          }}
          onDragLeave={() => setEncima(false)}
          onDrop={soltar}
          className={`flex flex-col items-center gap-2 rounded-marca border-2 border-dashed p-8 text-center ${encima ? 'border-marca bg-marca/5' : 'border-borde'}`}
        >
          <Icono nombre={archivo ? 'description' : 'upload_file'} className="text-4xl text-tenue" />
          {archivo ? (
            <p className="text-sm">
              <b>{archivo.name}</b> · {Math.max(1, Math.round(archivo.size / 1024))} KB
            </p>
          ) : (
            <p className="text-sm text-tenue">Arrastra aquí tu Excel (XLSX o CSV, hasta 5 MB)</p>
          )}
          <button type="button" className="text-sm font-semibold text-marca-texto hover:underline" onClick={() => ref.current?.click()}>
            {archivo ? 'Elegir otro archivo' : 'O elígelo desde tu equipo'}
          </button>
          <input
            ref={ref}
            type="file"
            accept=".xlsx,.csv"
            className="sr-only"
            aria-label="Archivo de la carga"
            onChange={(e) => {
              setArchivo(e.target.files?.[0] ?? null);
              e.target.value = '';
            }}
          />
        </div>
        {errores.archivo && <Aviso>{errores.archivo}</Aviso>}
        {error && <Aviso>{error}</Aviso>}
        <div className="flex justify-end">
          <Boton type="submit" icono="fact_check" cargando={subiendo} disabled={!archivo}>
            Subir y revisar
          </Boton>
        </div>
      </form>
    </Panel>
  );
}
