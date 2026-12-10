import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { api, datos, enviarFormulario, ErrorApi, subir } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { useAviso } from '@comun/ui/aviso';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';

type Sitio = {
  subdominio: string;
  dominio_propio: string | null;
  dominio_estado: 'PENDIENTE' | 'VERIFICADO' | null;
  dominio_instrucciones: { tipo: string; nombre: string; valor: string }[];
  titulo: string;
  eslogan: string | null;
  telefono: string | null;
  whatsapp: string | null;
  email_contacto: string | null;
  direccion: string | null;
  redes: Record<string, string | null>;
  seo: { descripcion?: string | null; palabras?: string | null };
  portada: {
    titulo?: string | null;
    subtitulo?: string | null;
    imagen_url: string | null;
    accesos?: string[];
    secciones?: string[];
  };
  publicado: boolean;
};
type Banner = {
  id: number;
  titulo: string;
  texto: string | null;
  boton_texto: string | null;
  boton_enlace: string | null;
  imagen_url: string;
  vigente_desde: string;
  vigente_hasta: string | null;
  activo: boolean;
  visible: boolean;
};
type Pagina = {
  id: number;
  slug: string;
  tipo: string;
  titulo: string;
  contenido: string;
  en_menu: boolean;
  en_pie: boolean;
  publicada: boolean;
};
type Pregunta = {
  id: number;
  categoria: string;
  pregunta: string;
  respuesta: string;
  activa: boolean;
};
type Pestana = 'datos' | 'portada' | 'dominio' | 'banners' | 'paginas' | 'preguntas';

const REDES = [
  { clave: 'facebook', texto: 'Facebook' },
  { clave: 'instagram', texto: 'Instagram' },
  { clave: 'tiktok', texto: 'TikTok' },
  { clave: 'youtube', texto: 'YouTube' },
  { clave: 'linkedin', texto: 'LinkedIn' },
  { clave: 'x', texto: 'X' },
];
const ACCESOS = [
  { valor: 'enviar', texto: 'Hacer un envío' },
  { valor: 'cotizar', texto: 'Cotizar' },
  { valor: 'recojo', texto: 'Pedir recojo' },
  { valor: 'sucursal', texto: 'Buscar sucursal' },
];
const SECCIONES: Record<string, string> = {
  rastreo: 'Rastreo de guías',
  accesos: 'Accesos rápidos',
  servicios: 'Servicios',
  banners: 'Banners',
  cobertura: 'Cobertura',
  empresas: 'Para empresas',
  como_funciona: 'Cómo funciona',
};
const TIPOS_PAGINA = [
  { valor: 'NOSOTROS', texto: 'Quiénes somos' },
  { valor: 'TERMINOS', texto: 'Términos y condiciones' },
  { valor: 'PRIVACIDAD', texto: 'Privacidad' },
  { valor: 'PROHIBIDOS', texto: 'Artículos prohibidos' },
  { valor: 'EMBALAJE', texto: 'Guía de embalaje' },
  { valor: 'OTRA', texto: 'Otra' },
];

const useSitio = () =>
  useQuery({
    queryKey: ['sitio'],
    queryFn: async () => (await datos(api.GET('/admin/sitio'))).data as unknown as Sitio,
  });
const fecha = (iso: string | null) => (iso ? `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)}` : '—');
const mover = <T,>(lista: T[], i: number, d: -1 | 1) => {
  const r = [...lista];
  [r[i], r[i + d]] = [r[i + d], r[i]];
  return r;
};

/** ADM-22 Sitio web: datos de contacto, portada, dominio propio, banners, páginas y preguntas frecuentes de StageWEB. */
export function SitioWeb() {
  const sitio = useSitio();
  const [pestana, setPestana] = useState<Pestana>('datos');
  const publicar = useGuardar(async (publicado: boolean) => datos(api.PATCH('/admin/sitio', { body: { publicado } as never })), {
    invalidar: [['sitio']],
    exito: (r) => ((r as { data: Sitio }).data.publicado ? 'Sitio publicado.' : 'Sitio despublicado.'),
  });
  if (sitio.isLoading || !sitio.data) return <Cargando />;
  const s = sitio.data;
  const url = `https://${s.dominio_estado === 'VERIFICADO' && s.dominio_propio ? s.dominio_propio : s.subdominio}`;

  return (
    <>
      <Encabezado
        titulo="Sitio web"
        subtitulo="El sitio público de la empresa: rastreo, cotizador, contacto y contenido."
        accion={
          <div className="flex items-center gap-3">
            <a href={url} target="_blank" rel="noreferrer" className="text-sm font-semibold text-marca-texto hover:underline">
              {url.replace('https://', '')}
            </a>
            <Boton variante={s.publicado ? 'secundario' : 'primario'} icono={s.publicado ? 'visibility_off' : 'public'} cargando={publicar.isPending} onClick={() => publicar.mutate(!s.publicado)}>
              {s.publicado ? 'Despublicar' : 'Publicar sitio'}
            </Boton>
          </div>
        }
      />
      {!s.publicado && <Aviso tono="alerta">El sitio no está publicado: los visitantes ven una página de "próximamente".</Aviso>}
      <div className="mt-4">
        <Pestanas<Pestana>
          actual={pestana}
          onCambiar={setPestana}
          pestanas={[
            { valor: 'datos', texto: 'Datos y contacto' },
            { valor: 'portada', texto: 'Portada' },
            { valor: 'dominio', texto: 'Dominio' },
            { valor: 'banners', texto: 'Banners' },
            { valor: 'paginas', texto: 'Páginas' },
            { valor: 'preguntas', texto: 'Preguntas frecuentes' },
          ]}
        />
      </div>
      {pestana === 'datos' && <Datos key={JSON.stringify(s)} s={s} />}
      {pestana === 'portada' && <Portada key={JSON.stringify(s.portada)} s={s} />}
      {pestana === 'dominio' && <Dominio key={s.dominio_propio ?? ''} s={s} />}
      {pestana === 'banners' && <Banners />}
      {pestana === 'paginas' && <Paginas />}
      {pestana === 'preguntas' && <Preguntas />}
    </>
  );
}

function Datos({ s }: { s: Sitio }) {
  const [f, setF] = useState({
    titulo: s.titulo,
    eslogan: s.eslogan ?? '',
    telefono: s.telefono ?? '',
    whatsapp: s.whatsapp ?? '',
    email_contacto: s.email_contacto ?? '',
    direccion: s.direccion ?? '',
  });
  const [redes, setRedes] = useState<Record<string, string>>(() => Object.fromEntries(REDES.map((r) => [r.clave, s.redes[r.clave] ?? ''])));
  const [seo, setSeo] = useState({
    descripcion: s.seo.descripcion ?? '',
    palabras: s.seo.palabras ?? '',
  });
  const nulo = (v: string) => v.trim() || null;
  const guardar = useGuardar(
    async () =>
      datos(
        api.PATCH('/admin/sitio', {
          body: {
            titulo: f.titulo,
            eslogan: nulo(f.eslogan),
            telefono: nulo(f.telefono),
            whatsapp: nulo(f.whatsapp),
            email_contacto: nulo(f.email_contacto),
            direccion: nulo(f.direccion),
            redes: Object.fromEntries(Object.entries(redes).map(([k, v]) => [k, nulo(v)])),
            seo: {
              descripcion: nulo(seo.descripcion),
              palabras: nulo(seo.palabras),
            },
          } as never,
        }),
      ),
    { invalidar: [['sitio']], exito: 'Datos del sitio guardados.' },
  );
  const e = guardar.errores;
  return (
    <form
      className="space-y-4"
      onSubmit={(ev) => {
        ev.preventDefault();
        guardar.mutate(undefined);
      }}
    >
      <Panel titulo="Datos de contacto">
        <div className="space-y-4">
          <Grilla>
            <Campo etiqueta="Título del sitio" required value={f.titulo} onChange={(ev) => setF({ ...f, titulo: ev.target.value })} error={e.titulo} />
            <Campo etiqueta="Eslogan" value={f.eslogan} onChange={(ev) => setF({ ...f, eslogan: ev.target.value })} error={e.eslogan} />
          </Grilla>
          <Grilla columnas={3}>
            <Campo etiqueta="Teléfono" value={f.telefono} onChange={(ev) => setF({ ...f, telefono: ev.target.value })} error={e.telefono} />
            <Campo etiqueta="WhatsApp" value={f.whatsapp} onChange={(ev) => setF({ ...f, whatsapp: ev.target.value })} error={e.whatsapp} />
            <Campo etiqueta="Correo de contacto" type="email" value={f.email_contacto} onChange={(ev) => setF({ ...f, email_contacto: ev.target.value })} error={e.email_contacto} />
          </Grilla>
          <Campo etiqueta="Dirección" value={f.direccion} onChange={(ev) => setF({ ...f, direccion: ev.target.value })} error={e.direccion} />
        </div>
      </Panel>
      <Panel titulo="Redes sociales">
        <Grilla columnas={3}>
          {REDES.map((r) => (
            <Campo
              key={r.clave}
              etiqueta={r.texto}
              type="url"
              placeholder="https://"
              value={redes[r.clave]}
              onChange={(ev) =>
                setRedes({
                  ...redes,
                  [r.clave]: ev.target.value,
                })
              }
              error={e[`redes.${r.clave}`]}
            />
          ))}
        </Grilla>
      </Panel>
      <Panel titulo="Buscadores (SEO)" subtitulo="Cómo aparece el sitio en Google y al compartirlo.">
        <div className="space-y-4">
          <AreaTexto etiqueta="Descripción" rows={2} maxLength={300} value={seo.descripcion} onChange={(ev) => setSeo({ ...seo, descripcion: ev.target.value })} error={e['seo.descripcion']} />
          <Campo etiqueta="Palabras clave" ayuda="Separadas por comas." value={seo.palabras} onChange={(ev) => setSeo({ ...seo, palabras: ev.target.value })} error={e['seo.palabras']} />
        </div>
      </Panel>
      <div className="flex justify-end">
        <Boton type="submit" icono="save" cargando={guardar.isPending}>
          Guardar
        </Boton>
      </div>
    </form>
  );
}

function Portada({ s }: { s: Sitio }) {
  const qc = useQueryClient();
  const avisar = useAviso();
  const [f, setF] = useState({
    titulo: s.portada.titulo ?? '',
    subtitulo: s.portada.subtitulo ?? '',
  });
  const [accesos, setAccesos] = useState<string[]>(s.portada.accesos ?? []);
  const [secciones, setSecciones] = useState<string[]>(() => {
    const activas = s.portada.secciones ?? [];
    return [...activas, ...Object.keys(SECCIONES).filter((k) => !activas.includes(k))];
  });
  const [visibles, setVisibles] = useState<string[]>(s.portada.secciones ?? []);
  const [subiendo, setSubiendo] = useState(false);
  const guardar = useGuardar(
    async () =>
      datos(
        api.PATCH('/admin/sitio', {
          body: {
            portada: {
              titulo: f.titulo.trim() || null,
              subtitulo: f.subtitulo.trim() || null,
              accesos: ACCESOS.map((a) => a.valor).filter((a) => accesos.includes(a)),
              secciones: secciones.filter((x) => visibles.includes(x)),
            },
          } as never,
        }),
      ),
    { invalidar: [['sitio']], exito: 'Portada guardada.' },
  );
  const imagen = async (archivo: File | undefined) => {
    if (!archivo) return;
    setSubiendo(true);
    try {
      await subir('/admin/sitio/portada', 'imagen', archivo);
      avisar('Imagen de portada cargada.');
      await qc.invalidateQueries({ queryKey: ['sitio'] });
    } catch (err) {
      if (err instanceof ErrorApi) avisar(err.campos.imagen?.[0] ?? err.message, 'peligro');
    } finally {
      setSubiendo(false);
    }
  };
  const alternar = (lista: string[], v: string) => (lista.includes(v) ? lista.filter((x) => x !== v) : [...lista, v]);

  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Panel titulo="Encabezado de la portada">
        <div className="space-y-4">
          <Campo etiqueta="Título de portada" value={f.titulo} onChange={(e) => setF({ ...f, titulo: e.target.value })} error={guardar.errores['portada.titulo']} />
          <AreaTexto etiqueta="Subtítulo de portada" rows={2} value={f.subtitulo} onChange={(e) => setF({ ...f, subtitulo: e.target.value })} error={guardar.errores['portada.subtitulo']} />
          <div className="flex h-40 items-center justify-center overflow-hidden rounded-marca bg-fondo">
            {s.portada.imagen_url ? <img src={s.portada.imagen_url} alt="Imagen de portada" className="h-full w-full object-cover" /> : <Icono nombre="image" className="text-4xl text-tenue" />}
          </div>
          <label className="inline-flex cursor-pointer items-center gap-2 text-sm font-semibold text-marca-texto">
            <Icono nombre={subiendo ? 'progress_activity' : 'upload'} className={subiendo ? 'animate-spin' : ''} />
            {s.portada.imagen_url ? 'Cambiar imagen' : 'Subir imagen'}
            <input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label="Imagen de portada" disabled={subiendo} onChange={(e) => imagen(e.target.files?.[0])} />
          </label>
        </div>
      </Panel>
      <div className="space-y-4">
        <Panel titulo="Accesos rápidos">
          <div className="grid gap-2 sm:grid-cols-2">
            {ACCESOS.map((a) => (
              <Interruptor key={a.valor} etiqueta={a.texto} checked={accesos.includes(a.valor)} onChange={() => setAccesos(alternar(accesos, a.valor))} />
            ))}
          </div>
        </Panel>
        <Panel titulo="Secciones del inicio" subtitulo="Elegí cuáles se muestran y en qué orden.">
          <ul className="divide-y divide-borde">
            {secciones.map((x, i) => (
              <li key={x} className="flex items-center gap-2 py-2">
                <div className="flex-1">
                  <Interruptor etiqueta={SECCIONES[x]} checked={visibles.includes(x)} onChange={() => setVisibles(alternar(visibles, x))} />
                </div>
                <Boton variante="fantasma" icono="arrow_upward" aria-label={`Subir ${SECCIONES[x]}`} disabled={i === 0} onClick={() => setSecciones(mover(secciones, i, -1))} />
                <Boton variante="fantasma" icono="arrow_downward" aria-label={`Bajar ${SECCIONES[x]}`} disabled={i === secciones.length - 1} onClick={() => setSecciones(mover(secciones, i, 1))} />
              </li>
            ))}
          </ul>
        </Panel>
        <div className="flex justify-end">
          <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
            Guardar portada
          </Boton>
        </div>
      </div>
    </div>
  );
}

function Dominio({ s }: { s: Sitio }) {
  const [dominio, setDominio] = useState(s.dominio_propio ?? '');
  const guardar = useGuardar(
    async () =>
      datos(
        api.PATCH('/admin/sitio', {
          body: { dominio_propio: dominio.trim() || null } as never,
        }),
      ),
    {
      invalidar: [['sitio']],
      exito: dominio.trim() ? 'Dominio guardado: creá los registros DNS y verificalo.' : 'Dominio propio quitado.',
    },
  );
  const verificar = useGuardar(async () => datos(api.POST('/admin/sitio/dominio/verificar')), { invalidar: [['sitio']], exito: 'Dominio verificado.' });
  return (
    <div className="grid gap-4 lg:grid-cols-2">
      <Panel titulo="Dirección del sitio">
        <div className="space-y-4">
          <div>
            <p className="text-sm text-tenue">Subdominio de la plataforma (siempre activo)</p>
            <b>{s.subdominio}</b>
          </div>
          <form
            className="flex items-end gap-2"
            onSubmit={(e) => {
              e.preventDefault();
              guardar.mutate(undefined);
            }}
          >
            <div className="flex-1">
              <Campo etiqueta="Dominio propio" placeholder="www.miempresa.com.bo" value={dominio} onChange={(e) => setDominio(e.target.value)} error={guardar.errores.dominio_propio} />
            </div>
            <Boton type="submit" variante="secundario" cargando={guardar.isPending} disabled={dominio.trim() === (s.dominio_propio ?? '')}>
              Guardar
            </Boton>
          </form>
          {s.dominio_propio && (
            <div className="flex items-center gap-2 text-sm">
              Estado: {s.dominio_estado === 'VERIFICADO' ? <Insignia tono="verde">Verificado</Insignia> : <Insignia tono="amarillo">Pendiente</Insignia>}
            </div>
          )}
        </div>
      </Panel>
      {s.dominio_propio && (
        <Panel titulo="Registros DNS" subtitulo="Crealos en el proveedor de tu dominio; los cambios pueden tardar unas horas.">
          <Tabla
            filas={s.dominio_instrucciones}
            clave={(r) => r.tipo}
            columnas={[
              { titulo: 'Tipo', celda: (r) => <b>{r.tipo}</b> },
              {
                titulo: 'Nombre',
                celda: (r) => <code className="break-all text-xs">{r.nombre}</code>,
              },
              {
                titulo: 'Valor',
                celda: (r) => <code className="break-all text-xs">{r.valor}</code>,
              },
            ]}
          />
          {verificar.errores.dominio_propio && (
            <div className="mt-3">
              <Aviso tono="alerta">{verificar.errores.dominio_propio}</Aviso>
            </div>
          )}
          {s.dominio_estado !== 'VERIFICADO' && (
            <div className="mt-3 flex justify-end">
              <Boton icono="verified" cargando={verificar.isPending} onClick={() => verificar.mutate(undefined)}>
                Verificar dominio
              </Boton>
            </div>
          )}
        </Panel>
      )}
    </div>
  );
}

/** Reordenar una lista con flechas: guarda el orden nuevo de una vez. */
function useOrdenar(tipo: 'banners' | 'paginas' | 'preguntas') {
  return useGuardar(
    async (ids: number[]) =>
      datos(
        api.POST('/admin/sitio/{tipo}/orden', {
          params: { path: { tipo } as never },
          body: { ids } as never,
        }),
      ),
    {
      invalidar: [['sitio', tipo]],
    },
  );
}
function Flechas<T extends { id: number }>({ lista, i, ordenar, nombre }: { lista: T[]; i: number; ordenar: ReturnType<typeof useOrdenar>; nombre: string }) {
  return (
    <span className="inline-flex">
      <Boton variante="fantasma" icono="arrow_upward" aria-label={`Subir ${nombre}`} disabled={i === 0 || ordenar.isPending} onClick={() => ordenar.mutate(mover(lista, i, -1).map((x) => x.id))} />
      <Boton
        variante="fantasma"
        icono="arrow_downward"
        aria-label={`Bajar ${nombre}`}
        disabled={i === lista.length - 1 || ordenar.isPending}
        onClick={() => ordenar.mutate(mover(lista, i, 1).map((x) => x.id))}
      />
    </span>
  );
}

function Banners() {
  const lista = useQuery({
    queryKey: ['sitio', 'banners'],
    queryFn: async () => (await datos(api.GET('/admin/sitio/banners'))).data as unknown as Banner[],
  });
  const [abierto, setAbierto] = useState<Banner | 'nuevo' | null>(null);
  const [borrando, setBorrando] = useState<Banner | null>(null);
  const ordenar = useOrdenar('banners');
  const borrar = useGuardar(
    async (id: number) =>
      datos(
        api.DELETE('/admin/sitio/banners/{banner}', {
          params: { path: { banner: id } as never },
        }),
      ),
    {
      invalidar: [['sitio', 'banners']],
      exito: 'Banner eliminado.',
      alTerminar: () => setBorrando(null),
    },
  );
  if (lista.isLoading) return <Cargando />;
  const filas = lista.data ?? [];
  return (
    <Panel
      titulo="Banners"
      subtitulo="Se muestran en el inicio dentro de su vigencia."
      accion={
        <Boton icono="add" onClick={() => setAbierto('nuevo')}>
          Nuevo banner
        </Boton>
      }
    >
      <Tabla
        filas={filas}
        clave={(b) => b.id}
        vacio="Todavía no hay banners."
        columnas={[
          {
            titulo: '',
            celda: (b) => <img src={b.imagen_url} alt="" className="h-12 w-24 rounded object-cover" />,
          },
          {
            titulo: 'Banner',
            celda: (b) => (
              <div>
                <b>{b.titulo}</b>
                {b.texto && <div className="text-xs text-tenue">{b.texto}</div>}
              </div>
            ),
          },
          {
            titulo: 'Vigencia',
            celda: (b) => `${fecha(b.vigente_desde)} – ${b.vigente_hasta ? fecha(b.vigente_hasta) : 'sin fin'}`,
          },
          {
            titulo: 'Estado',
            celda: (b) => (b.visible ? <Insignia tono="verde">Visible</Insignia> : <Insignia tono="gris">{b.activo ? 'Fuera de vigencia' : 'Inactivo'}</Insignia>),
          },
          {
            titulo: '',
            celda: (b) => (
              <span className="inline-flex">
                <Flechas lista={filas} i={filas.indexOf(b)} ordenar={ordenar} nombre={b.titulo} />
                <Boton variante="fantasma" icono="edit" aria-label={`Editar ${b.titulo}`} onClick={() => setAbierto(b)} />
                <Boton variante="fantasma" icono="delete" aria-label={`Eliminar ${b.titulo}`} onClick={() => setBorrando(b)} />
              </span>
            ),
          },
        ]}
      />
      {abierto && <FormBanner banner={abierto === 'nuevo' ? null : abierto} onCerrar={() => setAbierto(null)} />}
      {borrando && (
        <Confirmar titulo="Eliminar banner" cargando={borrar.isPending} onCerrar={() => setBorrando(null)} onConfirmar={() => borrar.mutate(borrando.id)}>
          Se elimina el banner «{borrando.titulo}» del sitio.
        </Confirmar>
      )}
    </Panel>
  );
}

function FormBanner({ banner, onCerrar }: { banner: Banner | null; onCerrar: () => void }) {
  const [f, setF] = useState({
    titulo: banner?.titulo ?? '',
    texto: banner?.texto ?? '',
    boton_texto: banner?.boton_texto ?? '',
    boton_enlace: banner?.boton_enlace ?? '',
    vigente_desde: banner?.vigente_desde ?? '',
    vigente_hasta: banner?.vigente_hasta ?? '',
    activo: banner?.activo ?? true,
  });
  const [imagen, setImagen] = useState<File | null>(null);
  const guardar = useGuardar(
    async () => {
      const cuerpo = {
        ...f,
        texto: f.texto || null,
        boton_texto: f.boton_texto || null,
        boton_enlace: f.boton_enlace || null,
        vigente_hasta: f.vigente_hasta || null,
      };
      if (banner)
        return datos(
          api.PATCH('/admin/sitio/banners/{banner}', {
            params: { path: { banner: banner.id } as never },
            body: {
              ...cuerpo,
              vigente_desde: f.vigente_desde || banner.vigente_desde,
            } as never,
          }),
        );
      return enviarFormulario('/admin/sitio/banners', {
        ...cuerpo,
        vigente_desde: f.vigente_desde || null,
        activo: f.activo,
        imagen,
      });
    },
    {
      invalidar: [['sitio', 'banners']],
      exito: banner ? 'Banner actualizado.' : 'Banner creado.',
      alTerminar: onCerrar,
    },
  );
  const e = guardar.errores;
  return (
    <Modal
      abierto
      titulo={banner ? 'Editar banner' : 'Nuevo banner'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
          Guardar
        </Boton>
      }
    >
      <div className="space-y-4">
        {!banner && (
          <label className="block text-sm">
            <span className="mb-1 block font-medium">Imagen</span>
            <input type="file" accept="image/png,image/jpeg,image/webp" aria-label="Imagen del banner" onChange={(ev) => setImagen(ev.target.files?.[0] ?? null)} />
            {e.imagen && <span className="mt-1 block text-xs text-peligro">{e.imagen}</span>}
          </label>
        )}
        <Campo etiqueta="Título" value={f.titulo} onChange={(ev) => setF({ ...f, titulo: ev.target.value })} error={e.titulo} />
        <Campo etiqueta="Texto" value={f.texto} onChange={(ev) => setF({ ...f, texto: ev.target.value })} error={e.texto} />
        <Grilla>
          <Campo etiqueta="Texto del botón" value={f.boton_texto} onChange={(ev) => setF({ ...f, boton_texto: ev.target.value })} error={e.boton_texto} />
          <Campo etiqueta="Enlace del botón" placeholder="/cotizar" value={f.boton_enlace} onChange={(ev) => setF({ ...f, boton_enlace: ev.target.value })} error={e.boton_enlace} />
          <Campo etiqueta="Vigente desde" type="date" value={f.vigente_desde} onChange={(ev) => setF({ ...f, vigente_desde: ev.target.value })} error={e.vigente_desde} />
          <Campo etiqueta="Vigente hasta" type="date" value={f.vigente_hasta} onChange={(ev) => setF({ ...f, vigente_hasta: ev.target.value })} error={e.vigente_hasta} />
        </Grilla>
        <Interruptor etiqueta="Activo" checked={f.activo} onChange={(v) => setF({ ...f, activo: v })} />
      </div>
    </Modal>
  );
}

function Paginas() {
  const lista = useQuery({
    queryKey: ['sitio', 'paginas'],
    queryFn: async () => (await datos(api.GET('/admin/sitio/paginas'))).data as unknown as Pagina[],
  });
  const [abierta, setAbierta] = useState<Pagina | 'nueva' | null>(null);
  const [borrando, setBorrando] = useState<Pagina | null>(null);
  const ordenar = useOrdenar('paginas');
  const borrar = useGuardar(
    async (id: number) =>
      datos(
        api.DELETE('/admin/sitio/paginas/{pagina}', {
          params: { path: { pagina: id } as never },
        }),
      ),
    {
      invalidar: [['sitio', 'paginas']],
      exito: 'Página eliminada.',
      alTerminar: () => setBorrando(null),
    },
  );
  if (lista.isLoading) return <Cargando />;
  const filas = lista.data ?? [];
  return (
    <Panel
      titulo="Páginas"
      subtitulo="Contenido fijo del sitio, en Markdown."
      accion={
        <Boton icono="add" onClick={() => setAbierta('nueva')}>
          Nueva página
        </Boton>
      }
    >
      <Tabla
        filas={filas}
        clave={(p) => p.id}
        vacio="Todavía no hay páginas."
        columnas={[
          {
            titulo: 'Página',
            celda: (p) => (
              <div>
                <b>{p.titulo}</b>
                <div className="text-xs text-tenue">/{p.slug}</div>
              </div>
            ),
          },
          {
            titulo: 'Tipo',
            celda: (p) => TIPOS_PAGINA.find((t) => t.valor === p.tipo)?.texto ?? p.tipo,
          },
          {
            titulo: 'Aparece en',
            celda: (p) => [p.en_menu && 'Menú', p.en_pie && 'Pie'].filter(Boolean).join(' · ') || '—',
          },
          {
            titulo: 'Estado',
            celda: (p) => (p.publicada ? <Insignia tono="verde">Publicada</Insignia> : <Insignia tono="gris">Borrador</Insignia>),
          },
          {
            titulo: '',
            celda: (p) => (
              <span className="inline-flex">
                <Flechas lista={filas} i={filas.indexOf(p)} ordenar={ordenar} nombre={p.titulo} />
                <Boton variante="fantasma" icono="edit" aria-label={`Editar ${p.titulo}`} onClick={() => setAbierta(p)} />
                <Boton variante="fantasma" icono="delete" aria-label={`Eliminar ${p.titulo}`} onClick={() => setBorrando(p)} />
              </span>
            ),
          },
        ]}
      />
      {abierta && <FormPagina pagina={abierta === 'nueva' ? null : abierta} onCerrar={() => setAbierta(null)} />}
      {borrando && (
        <Confirmar titulo="Eliminar página" cargando={borrar.isPending} onCerrar={() => setBorrando(null)} onConfirmar={() => borrar.mutate(borrando.id)}>
          Se elimina la página «{borrando.titulo}» del sitio.
        </Confirmar>
      )}
    </Panel>
  );
}

function FormPagina({ pagina, onCerrar }: { pagina: Pagina | null; onCerrar: () => void }) {
  const [f, setF] = useState({
    titulo: pagina?.titulo ?? '',
    slug: pagina?.slug ?? '',
    tipo: pagina?.tipo ?? 'OTRA',
    contenido: pagina?.contenido ?? '',
    en_menu: pagina?.en_menu ?? false,
    en_pie: pagina?.en_pie ?? true,
    publicada: pagina?.publicada ?? false,
  });
  const [slugTocado, setSlugTocado] = useState(!!pagina);
  const slugDe = (t: string) =>
    t
      .normalize('NFD')
      .replace(/[̀-ͯ]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-|-$/g, '');
  const guardar = useGuardar(
    async () =>
      pagina
        ? datos(
            api.PATCH('/admin/sitio/paginas/{pagina}', {
              params: { path: { pagina: pagina.id } as never },
              body: f as never,
            }),
          )
        : datos(api.POST('/admin/sitio/paginas', { body: f as never })),
    {
      invalidar: [['sitio', 'paginas']],
      exito: pagina ? 'Página actualizada.' : 'Página creada.',
      alTerminar: onCerrar,
    },
  );
  const e = guardar.errores;
  return (
    <Modal
      abierto
      lateral
      titulo={pagina ? 'Editar página' : 'Nueva página'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
          Guardar
        </Boton>
      }
    >
      <div className="space-y-4">
        <Campo
          etiqueta="Título"
          value={f.titulo}
          onChange={(ev) =>
            setF({
              ...f,
              titulo: ev.target.value,
              slug: slugTocado ? f.slug : slugDe(ev.target.value),
            })
          }
          error={e.titulo}
        />
        <Grilla>
          <Campo
            etiqueta="Dirección"
            value={f.slug}
            onChange={(ev) => {
              setSlugTocado(true);
              setF({ ...f, slug: ev.target.value });
            }}
            error={e.slug}
          />
          <Selector etiqueta="Tipo" opciones={TIPOS_PAGINA} value={f.tipo} onChange={(ev) => setF({ ...f, tipo: ev.target.value })} error={e.tipo} />
        </Grilla>
        <AreaTexto etiqueta="Contenido (Markdown)" rows={14} className="font-mono text-sm" value={f.contenido} onChange={(ev) => setF({ ...f, contenido: ev.target.value })} error={e.contenido} />
        <div className="grid gap-2 sm:grid-cols-3">
          <Interruptor etiqueta="En el menú" checked={f.en_menu} onChange={(v) => setF({ ...f, en_menu: v })} />
          <Interruptor etiqueta="En el pie" checked={f.en_pie} onChange={(v) => setF({ ...f, en_pie: v })} />
          <Interruptor etiqueta="Publicada" checked={f.publicada} onChange={(v) => setF({ ...f, publicada: v })} />
        </div>
      </div>
    </Modal>
  );
}

function Preguntas() {
  const lista = useQuery({
    queryKey: ['sitio', 'preguntas'],
    queryFn: async () => (await datos(api.GET('/admin/sitio/preguntas'))).data as unknown as Pregunta[],
  });
  const [abierta, setAbierta] = useState<Pregunta | 'nueva' | null>(null);
  const [borrando, setBorrando] = useState<Pregunta | null>(null);
  const ordenar = useOrdenar('preguntas');
  const borrar = useGuardar(
    async (id: number) =>
      datos(
        api.DELETE('/admin/sitio/preguntas/{pregunta}', {
          params: { path: { pregunta: id } as never },
        }),
      ),
    {
      invalidar: [['sitio', 'preguntas']],
      exito: 'Pregunta eliminada.',
      alTerminar: () => setBorrando(null),
    },
  );
  if (lista.isLoading) return <Cargando />;
  const filas = lista.data ?? [];
  const categorias = [...new Set(filas.map((p) => p.categoria))];
  return (
    <Panel
      titulo="Preguntas frecuentes"
      subtitulo="Agrupadas por categoría."
      accion={
        <Boton icono="add" onClick={() => setAbierta('nueva')}>
          Nueva pregunta
        </Boton>
      }
    >
      {categorias.length === 0 && <p className="py-6 text-center text-sm text-tenue">Todavía no hay preguntas.</p>}
      <div className="space-y-5">
        {categorias.map((c) => {
          const grupo = filas.filter((p) => p.categoria === c);
          return (
            <div key={c}>
              <h3 className="mb-2 text-sm font-bold uppercase text-tenue">{c}</h3>
              <Tabla
                filas={grupo}
                clave={(p) => p.id}
                columnas={[
                  {
                    titulo: 'Pregunta',
                    celda: (p) => (
                      <div>
                        <b>{p.pregunta}</b>
                        <div className="line-clamp-1 text-xs text-tenue">{p.respuesta}</div>
                      </div>
                    ),
                  },
                  {
                    titulo: 'Estado',
                    celda: (p) => (p.activa ? <Insignia tono="verde">Activa</Insignia> : <Insignia tono="gris">Inactiva</Insignia>),
                  },
                  {
                    titulo: '',
                    celda: (p) => (
                      <span className="inline-flex">
                        <Flechas lista={grupo} i={grupo.indexOf(p)} ordenar={ordenar} nombre={p.pregunta} />
                        <Boton variante="fantasma" icono="edit" aria-label={`Editar ${p.pregunta}`} onClick={() => setAbierta(p)} />
                        <Boton variante="fantasma" icono="delete" aria-label={`Eliminar ${p.pregunta}`} onClick={() => setBorrando(p)} />
                      </span>
                    ),
                  },
                ]}
              />
            </div>
          );
        })}
      </div>
      {abierta && <FormPregunta pregunta={abierta === 'nueva' ? null : abierta} categorias={categorias} onCerrar={() => setAbierta(null)} />}
      {borrando && (
        <Confirmar titulo="Eliminar pregunta" cargando={borrar.isPending} onCerrar={() => setBorrando(null)} onConfirmar={() => borrar.mutate(borrando.id)}>
          Se elimina la pregunta «{borrando.pregunta}».
        </Confirmar>
      )}
    </Panel>
  );
}

function FormPregunta({ pregunta, categorias, onCerrar }: { pregunta: Pregunta | null; categorias: string[]; onCerrar: () => void }) {
  const [f, setF] = useState({
    categoria: pregunta?.categoria ?? categorias[0] ?? 'General',
    pregunta: pregunta?.pregunta ?? '',
    respuesta: pregunta?.respuesta ?? '',
    activa: pregunta?.activa ?? true,
  });
  const guardar = useGuardar(
    async () =>
      pregunta
        ? datos(
            api.PATCH('/admin/sitio/preguntas/{pregunta}', {
              params: { path: { pregunta: pregunta.id } as never },
              body: f as never,
            }),
          )
        : datos(api.POST('/admin/sitio/preguntas', { body: f as never })),
    {
      invalidar: [['sitio', 'preguntas']],
      exito: pregunta ? 'Pregunta actualizada.' : 'Pregunta creada.',
      alTerminar: onCerrar,
    },
  );
  const e = guardar.errores;
  return (
    <Modal
      abierto
      titulo={pregunta ? 'Editar pregunta' : 'Nueva pregunta'}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} onClick={() => guardar.mutate(undefined)}>
          Guardar
        </Boton>
      }
    >
      <div className="space-y-4">
        <Campo etiqueta="Categoría" list="categorias-faq" value={f.categoria} onChange={(ev) => setF({ ...f, categoria: ev.target.value })} error={e.categoria} />
        <datalist id="categorias-faq">
          {categorias.map((c) => (
            <option key={c} value={c} />
          ))}
        </datalist>
        <Campo etiqueta="Pregunta" value={f.pregunta} onChange={(ev) => setF({ ...f, pregunta: ev.target.value })} error={e.pregunta} />
        <AreaTexto etiqueta="Respuesta" rows={5} value={f.respuesta} onChange={(ev) => setF({ ...f, respuesta: ev.target.value })} error={e.respuesta} />
        <Interruptor etiqueta="Activa" checked={f.activa} onChange={(v) => setF({ ...f, activa: v })} />
      </div>
    </Modal>
  );
}

function Confirmar({ titulo, cargando, onCerrar, onConfirmar, children }: { titulo: string; cargando: boolean; onCerrar: () => void; onConfirmar: () => void; children: React.ReactNode }) {
  return (
    <Modal
      abierto
      titulo={titulo}
      onCerrar={onCerrar}
      pie={
        <Boton variante="peligro" icono="delete" cargando={cargando} onClick={onConfirmar}>
          Eliminar
        </Boton>
      }
    >
      <p className="text-sm">{children}</p>
    </Modal>
  );
}
