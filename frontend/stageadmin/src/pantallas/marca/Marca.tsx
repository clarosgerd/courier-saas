import { useEffect, useState, type CSSProperties } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, ErrorApi, subir } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { useRecargarMarca } from '@comun/marca/contexto';
import { TIPOGRAFIAS, variablesMarca, type Marca as MarcaApp } from '@comun/marca/marca';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Selector } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Color = {
  hex: string;
  contraste: number;
  legible: boolean;
  para_textos: string;
};
type DatosMarca = {
  nombre_comercial: string | null;
  eslogan: string | null;
  anio_fundacion: number | null;
  historia: string | null;
  logo_horizontal_url: string | null;
  isotipo_url: string | null;
  logo_monocromo_url: string | null;
  favicon_url: string | null;
  fondo_ingreso_url: string | null;
  colores: Record<'primario' | 'secundario' | 'acento', Color | null>;
  tipografia: string;
  estilo_bordes: 'RECTO' | 'SUAVE' | 'REDONDEADO';
};
type Estado = {
  publicada: DatosMarca;
  borrador: DatosMarca | null;
  historial: {
    id: number;
    vigente: boolean;
    publicada_por: string | null;
    publicada_en: string | null;
  }[];
};
type Form = {
  nombre_comercial: string;
  eslogan: string;
  anio_fundacion: string;
  historia: string;
  color_primario: string;
  color_secundario: string;
  color_acento: string;
  tipografia: string;
  estilo_bordes: DatosMarca['estilo_bordes'];
};

const ARCHIVOS = [
  {
    tipo: 'logo_horizontal',
    campo: 'logo_horizontal_url',
    titulo: 'Logo horizontal',
    ayuda: 'PNG o WebP, para el encabezado y los documentos.',
  },
  {
    tipo: 'isotipo',
    campo: 'isotipo_url',
    titulo: 'Isotipo',
    ayuda: 'Cuadrado, de 512 px o más. De él sale el favicon.',
  },
  {
    tipo: 'logo_monocromo',
    campo: 'logo_monocromo_url',
    titulo: 'Logo monocromo',
    ayuda: 'Para la impresora térmica de etiquetas.',
  },
  {
    tipo: 'fondo_ingreso',
    campo: 'fondo_ingreso_url',
    titulo: 'Fondo del ingreso',
    ayuda: 'La imagen de la pantalla de ingreso de las apps.',
  },
] as const;
const BORDES = [
  { valor: 'RECTO', texto: 'Rectos' },
  { valor: 'SUAVE', texto: 'Suaves' },
  { valor: 'REDONDEADO', texto: 'Redondeados' },
];
const COLORES = [
  {
    campo: 'color_primario',
    clave: 'primario',
    titulo: 'Color primario',
    obligatorio: true,
  },
  {
    campo: 'color_secundario',
    clave: 'secundario',
    titulo: 'Color secundario',
    obligatorio: false,
  },
  {
    campo: 'color_acento',
    clave: 'acento',
    titulo: 'Color de acento',
    obligatorio: true,
  },
] as const;
const HEX = /^#[0-9A-Fa-f]{6}$/;

const formDe = (m: DatosMarca): Form => ({
  nombre_comercial: m.nombre_comercial ?? '',
  eslogan: m.eslogan ?? '',
  anio_fundacion: m.anio_fundacion ? String(m.anio_fundacion) : '',
  historia: m.historia ?? '',
  color_primario: m.colores.primario?.hex ?? '#0F4C81',
  color_secundario: m.colores.secundario?.hex ?? '',
  color_acento: m.colores.acento?.hex ?? '#F28C28',
  tipografia: m.tipografia,
  estilo_bordes: m.estilo_bordes,
});
const fechaHora = (iso: string | null) => (iso ? `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)} ${iso.slice(11, 16)}` : '—');

/** ADM-25 Identidad de marca: se edita en borrador, se publica para todas las apps y se puede restaurar. */
export function Marca() {
  const estado = useQuery({
    queryKey: ['marca'],
    queryFn: async () => (await datos(api.GET('/admin/marca'))).data as unknown as Estado,
  });
  if (estado.isLoading || !estado.data) return <Cargando />;
  return <EditorMarca key={JSON.stringify(estado.data.borrador ?? estado.data.publicada)} estado={estado.data} />;
}

function EditorMarca({ estado }: { estado: Estado }) {
  const avisar = useAviso();
  const qc = useQueryClient();
  const recargarMarca = useRecargarMarca();
  const actual = estado.borrador ?? estado.publicada;
  const [f, setF] = useState<Form>(() => formDe(actual));
  const [publicando, setPublicando] = useState(false);
  const [restaurando, setRestaurando] = useState<number | null>(null);
  const [subiendo, setSubiendo] = useState<string | null>(null);
  const cambiado = JSON.stringify(f) !== JSON.stringify(formDe(actual));

  const guardar = useGuardar(
    async () =>
      datos(
        api.PATCH('/admin/marca', {
          body: {
            ...f,
            eslogan: f.eslogan || null,
            historia: f.historia || null,
            anio_fundacion: f.anio_fundacion ? Number(f.anio_fundacion) : null,
            color_secundario: f.color_secundario || null,
          } as never,
        }),
      ),
    { invalidar: [['marca']], exito: 'Borrador guardado.' },
  );
  const publicar = useGuardar(async () => datos(api.POST('/admin/marca/publicar')), {
    invalidar: [['marca']],
    exito: 'Marca publicada en todas las aplicaciones.',
    alTerminar: () => {
      setPublicando(false);
      recargarMarca();
    },
  });
  const restaurar = useGuardar(
    async (version: number) =>
      datos(
        api.POST('/admin/marca/restaurar', {
          body: { version_id: version } as never,
        }),
      ),
    {
      invalidar: [['marca']],
      exito: 'Marca restaurada.',
      alTerminar: () => {
        setRestaurando(null);
        recargarMarca();
      },
    },
  );

  // Subir un archivo refresca el borrador: si había cambios sin guardar en el formulario, se guardan antes.
  const cargarArchivo = async (tipo: string, archivo: File | undefined) => {
    if (!archivo) return;
    setSubiendo(tipo);
    try {
      if (cambiado) await guardar.mutateAsync(undefined);
      await subir(`/admin/marca/archivos/${tipo}`, 'archivo', archivo);
      avisar('Archivo cargado en el borrador.');
      await qc.invalidateQueries({ queryKey: ['marca'] });
    } catch (e) {
      if (e instanceof ErrorApi) avisar(e.campos.archivo?.[0] ?? e.message, 'peligro');
    } finally {
      setSubiendo(null);
    }
  };

  return (
    <>
      <Encabezado
        titulo="Identidad de marca"
        subtitulo="Logos, colores y tipografía de la empresa. Se aplica a StageWEB, StageCLI, las apps de la operación y los documentos."
        accion={
          <div className="flex gap-2">
            <Boton variante="secundario" icono="save" cargando={guardar.isPending} disabled={!cambiado} onClick={() => guardar.mutate(undefined)}>
              Guardar borrador
            </Boton>
            <Boton icono="publish" disabled={!estado.borrador || cambiado} onClick={() => setPublicando(true)}>
              Publicar marca
            </Boton>
          </div>
        }
      />
      {estado.borrador ? (
        <Aviso tono="alerta">Hay un borrador sin publicar: las aplicaciones siguen mostrando la marca publicada hasta que la publiques.</Aviso>
      ) : (
        <Aviso tono="info">Lo que cambies queda en borrador hasta que lo publiques.</Aviso>
      )}
      {cambiado && estado.borrador && <p className="mt-2 text-sm text-tenue">Guardá el borrador antes de publicar.</p>}

      <div className="mt-4 grid gap-4 xl:grid-cols-[minmax(0,1fr)_420px]">
        <div className="min-w-0 space-y-4">
          <Panel titulo="Colores" subtitulo="Se revisa que cada color se lea sobre blanco; si no, se sugiere un tono más oscuro para los textos.">
            <div className="space-y-4">
              {COLORES.map((c) => (
                <SelectorColor key={c.campo} titulo={c.titulo} valor={f[c.campo]} opcional={!c.obligatorio} error={guardar.errores[c.campo]} onCambiar={(v) => setF({ ...f, [c.campo]: v })} />
              ))}
            </div>
          </Panel>
          <Panel titulo="Tipografía y bordes">
            <Grilla>
              <Selector etiqueta="Tipografía" opciones={TIPOGRAFIAS} value={f.tipografia} onChange={(e) => setF({ ...f, tipografia: e.target.value })} />
              <Selector
                etiqueta="Bordes"
                opciones={BORDES}
                value={f.estilo_bordes}
                onChange={(e) =>
                  setF({
                    ...f,
                    estilo_bordes: e.target.value as Form['estilo_bordes'],
                  })
                }
              />
            </Grilla>
          </Panel>
          <Panel titulo="Logos e imágenes" subtitulo="Se cargan en el borrador.">
            <div className="grid gap-4 sm:grid-cols-2">
              {ARCHIVOS.map((a) => {
                const url = actual[a.campo];
                return (
                  <div key={a.tipo} className="space-y-2 rounded-marca border border-borde p-3">
                    <b className="text-sm">{a.titulo}</b>
                    <div className="flex h-24 items-center justify-center rounded-marca bg-fondo">
                      {url ? <img src={url} alt={a.titulo} className="max-h-20 max-w-full object-contain" /> : <Icono nombre="image" className="text-3xl text-tenue" />}
                    </div>
                    <p className="text-xs text-tenue">{a.ayuda}</p>
                    <label className="inline-flex cursor-pointer items-center gap-2 text-sm font-semibold text-marca-texto">
                      <Icono nombre={subiendo === a.tipo ? 'progress_activity' : 'upload'} className={subiendo === a.tipo ? 'animate-spin' : ''} />
                      {url ? 'Cambiar' : 'Subir'}
                      <input
                        type="file"
                        accept={a.tipo === 'fondo_ingreso' ? 'image/png,image/jpeg,image/webp' : 'image/png,image/webp'}
                        className="sr-only"
                        aria-label={`Subir ${a.titulo.toLowerCase()}`}
                        disabled={!!subiendo}
                        onChange={(e) => cargarArchivo(a.tipo, e.target.files?.[0])}
                      />
                    </label>
                  </div>
                );
              })}
            </div>
          </Panel>
          <Panel titulo="Historia">
            <div className="space-y-4">
              <Grilla columnas={3}>
                <Campo
                  etiqueta="Nombre comercial"
                  value={f.nombre_comercial}
                  onChange={(e) =>
                    setF({
                      ...f,
                      nombre_comercial: e.target.value,
                    })
                  }
                  error={guardar.errores.nombre_comercial}
                />
                <Campo etiqueta="Eslogan" value={f.eslogan} onChange={(e) => setF({ ...f, eslogan: e.target.value })} error={guardar.errores.eslogan} />
                <Campo
                  etiqueta="Año de fundación"
                  type="number"
                  min={1900}
                  max={2100}
                  value={f.anio_fundacion}
                  onChange={(e) =>
                    setF({
                      ...f,
                      anio_fundacion: e.target.value,
                    })
                  }
                  error={guardar.errores.anio_fundacion}
                />
              </Grilla>
              <AreaTexto etiqueta="Historia de la empresa" rows={5} value={f.historia} onChange={(e) => setF({ ...f, historia: e.target.value })} error={guardar.errores.historia} />
            </div>
          </Panel>
        </div>

        <aside className="space-y-4 xl:sticky xl:top-4 xl:self-start">
          <VistaPrevia f={f} logo={actual.logo_horizontal_url} />
          <Panel titulo="Historial">
            <Tabla
              filas={estado.historial}
              clave={(v) => v.id}
              vacio="Todavía no se publicó ninguna marca."
              columnas={[
                {
                  titulo: 'Publicada',
                  celda: (v) => (
                    <div>
                      {fechaHora(v.publicada_en)}
                      <div className="text-xs text-tenue">{v.publicada_por ?? '—'}</div>
                    </div>
                  ),
                },
                {
                  titulo: '',
                  celda: (v) =>
                    v.vigente ? (
                      <Insignia tono="verde">Vigente</Insignia>
                    ) : (
                      <Boton variante="fantasma" icono="history" onClick={() => setRestaurando(v.id)}>
                        Restaurar
                      </Boton>
                    ),
                },
              ]}
            />
          </Panel>
        </aside>
      </div>

      {publicando && (
        <Modal
          abierto
          titulo="Publicar marca"
          onCerrar={() => setPublicando(false)}
          pie={
            <Boton icono="publish" cargando={publicar.isPending} onClick={() => publicar.mutate(undefined)}>
              Publicar
            </Boton>
          }
        >
          <p className="text-sm">El borrador pasa a ser la marca de todas las aplicaciones (sitio, portal de clientes, apps y documentos). La marca actual queda en el historial para restaurarla.</p>
        </Modal>
      )}
      {restaurando && (
        <Modal
          abierto
          titulo="Restaurar marca"
          onCerrar={() => setRestaurando(null)}
          pie={
            <Boton icono="history" cargando={restaurar.isPending} onClick={() => restaurar.mutate(restaurando)}>
              Restaurar
            </Boton>
          }
        >
          <p className="text-sm">Esa versión vuelve a publicarse en todas las aplicaciones.</p>
        </Modal>
      )}
    </>
  );
}

/** Contraste del color sobre blanco (lo calcula el backend), con una pausa mientras se escribe. */
function useContraste(valor: string): Color | undefined {
  const [revisado, setRevisado] = useState(valor);
  useEffect(() => {
    const t = setTimeout(() => setRevisado(valor), 300);
    return () => clearTimeout(t);
  }, [valor]);
  const contraste = useQuery({
    queryKey: ['marca', 'contraste', revisado.toUpperCase()],
    enabled: HEX.test(revisado),
    staleTime: Infinity,
    queryFn: async () => (await datos(api.GET('/admin/marca/contraste', { params: { query: { color: revisado } as never } }))).data as unknown as Color,
  });
  return HEX.test(valor) && revisado === valor ? contraste.data : undefined;
}

/** Un color de la marca: selector, código hexadecimal y su contraste sobre blanco. */
function SelectorColor({ titulo, valor, opcional, error, onCambiar }: { titulo: string; valor: string; opcional: boolean; error?: string; onCambiar: (v: string) => void }) {
  const valido = HEX.test(valor);
  const c = useContraste(valor);
  return (
    <div className="flex flex-wrap items-end gap-3">
      <input
        type="color"
        aria-label={`${titulo} (selector)`}
        value={valido ? valor : '#ffffff'}
        onChange={(e) => onCambiar(e.target.value.toUpperCase())}
        className="h-10 w-12 cursor-pointer rounded-marca border border-borde"
      />
      <div className="w-40">
        <Campo
          etiqueta={titulo}
          value={valor}
          placeholder={opcional ? 'Opcional' : '#0F4C81'}
          onChange={(e) => onCambiar(e.target.value.toUpperCase())}
          error={error ?? (valor && !valido ? 'Formato #RRGGBB' : undefined)}
        />
      </div>
      {c && (
        <div className="pb-2 text-sm">
          {c.legible ? (
            <Insignia tono="verde">Legible · {c.contraste.toFixed(2)}:1</Insignia>
          ) : (
            <span className="inline-flex items-center gap-2">
              <Insignia tono="amarillo">Poco contraste · {c.contraste.toFixed(2)}:1</Insignia>
              <span className="text-xs text-tenue">Para textos se usa</span>
              <span className="inline-block size-4 rounded" style={{ background: c.para_textos }} />
              <code className="text-xs">{c.para_textos}</code>
            </span>
          )}
        </div>
      )}
    </div>
  );
}

/** Cómo se ve la marca en una pantalla de la app, con los valores que se están editando. */
function VistaPrevia({ f, logo }: { f: Form; logo: string | null }) {
  // Los textos en color primario usan el tono sugerido cuando el primario no se lee sobre blanco.
  const paraTextos = useContraste(f.color_primario)?.para_textos;
  const color = (hex: string, textos?: string) => (HEX.test(hex) ? { hex, para_textos: textos ?? hex } : null);
  const vars = variablesMarca({
    colores: {
      primario: color(f.color_primario, paraTextos),
      secundario: color(f.color_secundario),
      acento: color(f.color_acento),
    } as MarcaApp['colores'],
    tipografia: f.tipografia,
    estilo_bordes: f.estilo_bordes,
  });
  const estilo = {
    ...vars,
    '--color-marca': vars['--brand-primary'],
    '--color-marca-texto': vars['--brand-primary-text'],
    '--color-sobre-marca': vars['--brand-on-primary'],
    '--color-acento': vars['--brand-accent'],
    '--radius-marca': vars['--brand-radius'],
    fontFamily: vars['--brand-font'],
  } as CSSProperties;
  return (
    <Panel titulo="Vista previa">
      <div style={estilo} className="space-y-3 rounded-marca border border-borde bg-fondo p-4" data-testid="vista-previa-marca">
        <div className="flex items-center gap-2">
          {logo ? (
            <img src={logo} alt="Logo" className="h-8 object-contain" />
          ) : (
            <span className="grid size-8 place-items-center rounded-marca bg-marca text-sobre-marca">{(f.nombre_comercial || 'E').slice(0, 1)}</span>
          )}
          <b>{f.nombre_comercial || 'Tu empresa'}</b>
        </div>
        {f.eslogan && <p className="text-sm text-tenue">{f.eslogan}</p>}
        <div className="rounded-marca bg-superficie p-3 shadow-sm">
          <p className="text-sm font-semibold text-marca-texto">Guía 90104 · En camino</p>
          <p className="text-xs text-tenue">Llega hoy entre 14:00 y 16:00.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <span className="rounded-marca bg-marca px-4 py-2 text-sm font-semibold text-sobre-marca">Cotizar envío</span>
          <span className="rounded-marca bg-acento px-4 py-2 text-sm font-semibold text-white">Rastrear</span>
        </div>
      </div>
    </Panel>
  );
}
