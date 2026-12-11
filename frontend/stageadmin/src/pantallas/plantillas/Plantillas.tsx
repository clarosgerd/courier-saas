import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { AreaTexto, Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { entero } from '@comun/ui/formato';
import { Modal } from '@comun/ui/Modal';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';

type Boton_ = { tipo: 'RESPUESTA' | 'URL'; texto: string; url?: string | null };
type Plantilla = {
  id: number;
  plantilla_ext: string | null;
  idioma: string;
  cuerpo: string;
  botones: Boton_[];
  estado_meta: 'BORRADOR' | 'PENDIENTE' | 'APROBADA' | 'RECHAZADA';
  activa: boolean;
  se_envia: boolean;
  variables_meta: { meta: string; variable: string }[];
  actualizada_en: string | null;
};
type Evento = {
  evento: string;
  nombre: string;
  descripcion: string;
  se_dispara_automaticamente: boolean;
  plantilla: Plantilla | null;
  estadistica: { enviados: number; entregados: number; leidos: number; fallidos: number; clics: number } | null;
};
type Lista = { data: Evento[]; meta: { variables: { variable: string; descripcion: string }[] } };
type Previa = { texto: string; variables_meta: { meta: string; variable: string; ejemplo: string }[] };

const ESTADOS_META = [
  { valor: 'BORRADOR', texto: 'Borrador' },
  { valor: 'PENDIENTE', texto: 'Enviada a Meta (pendiente)' },
  { valor: 'APROBADA', texto: 'Aprobada por Meta' },
  { valor: 'RECHAZADA', texto: 'Rechazada por Meta' },
];
const TONO_META = { BORRADOR: 'gris', PENDIENTE: 'amarillo', APROBADA: 'verde', RECHAZADA: 'rojo' } as const;

function Estado({ p }: { p: Plantilla | null }) {
  if (!p) return <Insignia>Sin configurar</Insignia>;
  return (
    <div className="flex flex-wrap gap-1">
      <Insignia tono={TONO_META[p.estado_meta]}>{ESTADOS_META.find((e) => e.valor === p.estado_meta)?.texto ?? p.estado_meta}</Insignia>
      {p.se_envia ? <Insignia tono="azul">Se envía</Insignia> : !p.activa && <Insignia>Inactiva</Insignia>}
    </div>
  );
}

/** ADM-15 Plantillas de WhatsApp: el texto de cada aviso, su estado en Meta, vista previa y envío de prueba. */
export function Plantillas() {
  const [elegido, setElegido] = useState<Evento | null>(null);
  const lista = useQuery({
    queryKey: ['plantillas'],
    queryFn: async () => (await datos(api.GET('/admin/plantillas'))) as unknown as Lista,
  });
  return (
    <>
      <Encabezado titulo="WhatsApp y avisos" subtitulo="El mensaje que recibe el cliente o el destinatario en cada evento. Solo se envían las plantillas activas y aprobadas en Meta." />
      <Panel>
        {lista.isLoading ? (
          <Cargando />
        ) : (
          <Tabla
            filas={lista.data?.data ?? []}
            clave={(e) => e.evento}
            onFila={setElegido}
            columnas={[
              {
                titulo: 'Evento',
                celda: (e) => (
                  <div>
                    <b>{e.nombre}</b>
                    <div className="text-xs text-tenue">{e.descripcion}</div>
                  </div>
                ),
              },
              { titulo: 'Se dispara', celda: (e) => (e.se_dispara_automaticamente ? 'Solo' : 'A mano') },
              { titulo: 'Estado', celda: (e) => <Estado p={e.plantilla} /> },
              {
                titulo: 'Enviados / leídos',
                className: 'text-right',
                celda: (e) =>
                  e.estadistica ? (
                    <span>
                      {entero(e.estadistica.enviados)} / {entero(e.estadistica.leidos)}
                      {e.estadistica.fallidos > 0 && <span className="block text-xs text-peligro">{entero(e.estadistica.fallidos)} fallidos</span>}
                    </span>
                  ) : (
                    '—'
                  ),
              },
            ]}
          />
        )}
      </Panel>
      {elegido && lista.data && <Editor evento={elegido} variables={lista.data.meta.variables} onCerrar={() => setElegido(null)} />}
    </>
  );
}

/** El texto con un retardo: la vista previa se pide cuando se deja de escribir. */
function useDemorado<T>(valor: T, ms = 400): T {
  const [demorado, setDemorado] = useState(valor);
  useEffect(() => {
    const t = setTimeout(() => setDemorado(valor), ms);
    return () => clearTimeout(t);
  }, [valor, ms]);
  return demorado;
}

function Editor({ evento, variables, onCerrar }: { evento: Evento; variables: Lista['meta']['variables']; onCerrar: () => void }) {
  const p = evento.plantilla;
  const [cuerpo, setCuerpo] = useState(p?.cuerpo ?? '');
  const [ext, setExt] = useState(p?.plantilla_ext ?? '');
  const [idioma, setIdioma] = useState(p?.idioma ?? 'es');
  const [estado, setEstado] = useState<string>(p?.estado_meta ?? 'BORRADOR');
  const [activa, setActiva] = useState(p?.activa ?? true);
  const [botones, setBotones] = useState<Boton_[]>(p?.botones ?? []);
  const [celular, setCelular] = useState('');
  const texto = useRef<HTMLTextAreaElement>(null);
  const cuerpoDemorado = useDemorado(cuerpo);

  const previa = useQuery({
    queryKey: ['plantillas', 'previa', evento.evento, cuerpoDemorado],
    enabled: cuerpoDemorado.trim() !== '',
    retry: false,
    queryFn: async () => (await datos(api.POST('/admin/plantillas/{evento}/vista-previa', { params: { path: { evento: evento.evento } as never }, body: { cuerpo: cuerpoDemorado } as never }))).data as unknown as Previa,
  });

  const guardar = useGuardar(
    async () =>
      (
        await datos(
          api.PUT('/admin/plantillas/{evento}', {
            params: { path: { evento: evento.evento } as never },
            body: {
              cuerpo,
              plantilla_ext: ext || null,
              idioma,
              estado_meta: estado,
              activa,
              botones: botones.map((b) => ({ tipo: b.tipo, texto: b.texto, url: b.tipo === 'URL' ? b.url || null : null })),
            } as never,
          }),
        )
      ).data as unknown as Plantilla,
    { invalidar: [['plantillas']], exito: 'Plantilla guardada.', alTerminar: onCerrar },
  );
  const probar = useGuardar(
    async () =>
      (await datos(api.POST('/admin/plantillas/{evento}/probar', { params: { path: { evento: evento.evento } as never }, body: { celular } as never }))).data as unknown as {
        estado: string;
        error: string | null;
      },
    { exito: (r) => (r.error ? `No se envió: ${r.error}` : `Prueba enviada (${r.estado.toLowerCase()}).`) },
  );

  const insertar = (variable: string) => {
    const el = texto.current;
    const ini = el?.selectionStart ?? cuerpo.length;
    const fin = el?.selectionEnd ?? cuerpo.length;
    setCuerpo(cuerpo.slice(0, ini) + variable + cuerpo.slice(fin));
    requestAnimationFrame(() => {
      el?.focus();
      el?.setSelectionRange(ini + variable.length, ini + variable.length);
    });
  };
  const cambiarBoton = (i: number, cambios: Partial<Boton_>) => setBotones(botones.map((b, j) => (j === i ? { ...b, ...cambios } : b)));

  return (
    <Modal
      abierto
      lateral
      ancho="max-w-3xl"
      titulo={evento.nombre}
      onCerrar={onCerrar}
      pie={
        <Boton icono="save" cargando={guardar.isPending} disabled={!cuerpo.trim()} onClick={() => guardar.mutate(undefined)}>
          Guardar plantilla
        </Boton>
      }
    >
      <div className="space-y-5">
        <p className="text-sm text-tenue">{evento.descripcion}</p>
        <div className="grid gap-4 lg:grid-cols-2">
          <div className="space-y-2">
            <AreaTexto ref={texto} etiqueta="Texto del mensaje *" rows={8} maxLength={1024} value={cuerpo} onChange={(e) => setCuerpo(e.target.value)} error={guardar.errores.cuerpo} />
            <div className="flex flex-wrap gap-1">
              {variables.map((v) => (
                <button key={v.variable} type="button" title={v.descripcion} className="rounded-full bg-fondo px-2 py-0.5 font-mono text-xs hover:bg-marca/10" onClick={() => insertar(v.variable)}>
                  {v.variable}
                </button>
              ))}
            </div>
          </div>
          <div className="space-y-2">
            <span className="text-sm font-medium">Vista previa</span>
            <div className="min-h-32 rounded-marca bg-[#e5ddd5] p-3">
              <div className="max-w-xs rounded-lg bg-white p-3 text-sm whitespace-pre-wrap shadow-sm" data-testid="vista-previa">
                {previa.data?.texto ?? (cuerpo.trim() ? '…' : 'Escribí el texto para verlo.')}
                {botones.filter((b) => b.texto).length > 0 && (
                  <div className="mt-2 space-y-1 border-t border-borde pt-2">
                    {botones
                      .filter((b) => b.texto)
                      .map((b, i) => (
                        <div key={i} className="text-center text-sm text-[#00a5f4]">
                          {b.texto}
                        </div>
                      ))}
                  </div>
                )}
              </div>
            </div>
            {!!previa.data?.variables_meta.length && (
              <p className="text-xs text-tenue">
                En Meta: {previa.data.variables_meta.map((v) => `${v.meta} = ${v.variable}`).join(' · ')}
              </p>
            )}
          </div>
        </div>

        <Panel titulo="Plantilla en Meta" subtitulo="El nombre y estado con que Meta aprobó la plantilla. Solo se envían las aprobadas.">
          <div className="space-y-4">
            <Grilla columnas={3}>
              <Campo etiqueta="Nombre en Meta" placeholder="guia_en_camino" value={ext} onChange={(e) => setExt(e.target.value)} error={guardar.errores.plantilla_ext} />
              <Campo etiqueta="Idioma" value={idioma} onChange={(e) => setIdioma(e.target.value)} error={guardar.errores.idioma} />
              <Selector etiqueta="Estado en Meta" opciones={ESTADOS_META} value={estado} onChange={(e) => setEstado(e.target.value)} error={guardar.errores.estado_meta} />
            </Grilla>
            <Interruptor etiqueta="Activa" ayuda="Si está inactiva no se envía aunque esté aprobada." checked={activa} onChange={setActiva} />
          </div>
        </Panel>

        <Panel
          titulo="Botones"
          subtitulo="Hasta 3: respuesta rápida o enlace."
          accion={
            botones.length < 3 && (
              <Boton variante="secundario" icono="add" onClick={() => setBotones([...botones, { tipo: 'RESPUESTA', texto: '' }])}>
                Agregar botón
              </Boton>
            )
          }
        >
          {botones.length === 0 ? (
            <p className="text-sm text-tenue">Sin botones.</p>
          ) : (
            <div className="space-y-2">
              {botones.map((b, i) => (
                <div key={i} className="grid grid-cols-[140px_1fr_1fr_auto] items-end gap-2">
                  <Selector
                    etiqueta="Tipo"
                    opciones={[
                      { valor: 'RESPUESTA', texto: 'Respuesta' },
                      { valor: 'URL', texto: 'Enlace' },
                    ]}
                    value={b.tipo}
                    onChange={(e) => cambiarBoton(i, { tipo: e.target.value as Boton_['tipo'] })}
                  />
                  <Campo etiqueta={`Texto del botón ${i + 1}`} maxLength={25} value={b.texto} onChange={(e) => cambiarBoton(i, { texto: e.target.value })} error={guardar.errores[`botones.${i}.texto`]} />
                  {b.tipo === 'URL' ? (
                    <Campo etiqueta="Enlace" value={b.url ?? ''} onChange={(e) => cambiarBoton(i, { url: e.target.value })} error={guardar.errores[`botones.${i}.url`]} placeholder="{enlace}" />
                  ) : (
                    <span />
                  )}
                  <Boton variante="fantasma" icono="delete" aria-label={`Quitar botón ${i + 1}`} onClick={() => setBotones(botones.filter((_, j) => j !== i))} />
                </div>
              ))}
              {guardar.errores.botones && <Aviso>{guardar.errores.botones}</Aviso>}
            </div>
          )}
        </Panel>

        <Panel titulo="Enviar prueba" subtitulo="Con datos de ejemplo, a un celular. La plantilla guardada tiene que estar aprobada en Meta.">
          <div className="flex items-end gap-2">
            <div className="flex-1">
              <Campo etiqueta="Celular" value={celular} onChange={(e) => setCelular(e.target.value)} error={probar.errores.celular ?? probar.errores.plantilla} placeholder="70000000" />
            </div>
            <Boton variante="secundario" icono="send" cargando={probar.isPending} disabled={!celular.trim() || !p?.se_envia} onClick={() => probar.mutate(undefined)}>
              Enviar prueba
            </Boton>
          </div>
        </Panel>
      </div>
    </Modal>
  );
}
