import { useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos, subir } from '@/api/cliente';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Icono, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { Encabezado } from '@/ui/Shell';
import { Insignia } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { useAviso } from '@comun/ui/aviso';
import { Integraciones } from './Integraciones';
import { GRUPOS, type GrupoParametros } from './parametros';

/** Lo que devuelve `GET /admin/empresa` (el contrato no detalla los grupos de parámetros). */
export type Empresa = {
  id: string;
  nombre: string;
  sigla: string;
  dominio: string;
  estado: string;
  plan: { nombre: string; guias_incluidas: number } | null;
  logo_url: string | null;
  color_primario: string | null;
  datos: { razon_social: string | null; nit: string | null; direccion: string | null; telefono: string | null; email: string | null };
  integraciones: { facturacion_sin: boolean; qr: boolean; whatsapp: boolean };
} & Record<string, unknown>;

type Pestana = 'datos' | 'operacion' | 'integraciones';

/** ADM-02 · Empresa y parámetros. */
export function EmpresaParametros() {
  const [pestana, setPestana] = useState<Pestana>('datos');
  const q = useQuery({ queryKey: ['empresa'], queryFn: async () => (await datos(api.GET('/admin/empresa'))).data as unknown as Empresa });

  return (
    <>
      <Encabezado titulo="Empresa y parámetros" subtitulo="Datos de la empresa, reglas de operación e integraciones." />
      <Pestanas
        actual={pestana}
        onCambiar={setPestana}
        pestanas={[
          { valor: 'datos', texto: 'Datos' },
          { valor: 'operacion', texto: 'Operación' },
          { valor: 'integraciones', texto: 'Integraciones' },
        ]}
      />
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && pestana === 'datos' && <Datos e={q.data} />}
      {q.data && pestana === 'operacion' && (
        <div className="space-y-5">
          {GRUPOS.map((g) => (
            // La key cambia cuando llegan valores nuevos del servidor: el formulario arranca de ellos.
            <GrupoForm key={`${g.grupo}:${JSON.stringify(q.data[g.grupo] ?? {})}`} g={g} valores={(q.data[g.grupo] ?? {}) as Record<string, unknown>} />
          ))}
        </div>
      )}
      {pestana === 'integraciones' && <Integraciones />}
    </>
  );
}

const guardarEmpresa = (body: Record<string, unknown>) => datos(api.PATCH('/admin/empresa', { body: body as never }));

function Datos({ e }: { e: Empresa }) {
  const [f, setF] = useState({ nombre: e.nombre, ...Object.fromEntries(Object.entries(e.datos).map(([k, v]) => [k, v ?? ''])) } as Record<string, string>);
  const g = useGuardar(guardarEmpresa, { invalidar: [['empresa']], exito: 'Datos guardados' });
  const { nombre, ...fiscales } = f;
  const campo = (k: string, etiqueta: string, extra: object = {}) => (
    <Campo etiqueta={etiqueta} name={k} value={f[k] ?? ''} onChange={(ev) => setF({ ...f, [k]: ev.target.value })} error={g.errores[k] ?? g.errores[`datos.${k}`]} {...extra} />
  );

  return (
    <div className="grid gap-5 xl:grid-cols-[2fr_1fr]">
      <Panel titulo="Datos de la empresa">
        <form
          className="space-y-4"
          onSubmit={(ev) => {
            ev.preventDefault();
            g.mutate({ nombre, datos: Object.fromEntries(Object.entries(fiscales).map(([k, v]) => [k, v === '' ? null : v])) });
          }}
        >
          <Grilla>
            {campo('nombre', 'Nombre comercial *', { required: true })}
            <Campo etiqueta="Sigla" value={e.sigla} disabled ayuda="Sale del subdominio; no se cambia." />
            {campo('razon_social', 'Razón social')}
            {campo('nit', 'NIT')}
            {campo('direccion', 'Dirección')}
            {campo('telefono', 'Teléfono')}
            {campo('email', 'Correo', { type: 'email' })}
            <Campo etiqueta="Dominio" value={e.dominio} disabled />
          </Grilla>
          <div className="flex justify-end">
            <Boton type="submit" cargando={g.isPending} icono="save">
              Guardar
            </Boton>
          </div>
        </form>
      </Panel>
      <div className="space-y-5">
        <Logo e={e} />
        <Panel titulo="Plan" accion={e.estado === 'trial' ? <Insignia tono="amarillo">Período de prueba</Insignia> : undefined}>
          <p className="text-sm">
            {e.plan ? (
              <>
                <b>{e.plan.nombre}</b> · {e.plan.guias_incluidas.toLocaleString('es-BO')} guías incluidas por mes
              </>
            ) : (
              'Sin plan asignado.'
            )}
          </p>
          <p className="mt-2 text-xs text-tenue">Los colores, tipografía e isotipo se configuran en Identidad de marca.</p>
        </Panel>
      </div>
    </div>
  );
}

function Logo({ e }: { e: Empresa }) {
  const archivo = useRef<HTMLInputElement>(null);
  const subirLogo = useGuardar((f: File) => subir('/admin/empresa/logo', 'logo', f), { invalidar: [['empresa']], exito: 'Logo actualizado' });
  const quitar = useGuardar(() => datos(api.DELETE('/admin/empresa/logo')), { invalidar: [['empresa']], exito: 'Logo quitado' });
  return (
    <Panel titulo="Logo">
      <div className="grid h-28 place-items-center rounded-marca border border-dashed border-borde bg-fondo">
        {e.logo_url ? <img src={e.logo_url} alt="Logo" className="max-h-24 object-contain" /> : <Icono nombre="image" className="text-4xl text-tenue" />}
      </div>
      {subirLogo.errores.logo && <p className="mt-2 text-xs text-peligro">{subirLogo.errores.logo}</p>}
      <input ref={archivo} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(ev) => ev.target.files?.[0] && subirLogo.mutate(ev.target.files[0])} />
      <div className="mt-3 flex gap-2">
        <Boton variante="secundario" icono="upload" cargando={subirLogo.isPending} onClick={() => archivo.current?.click()}>
          {e.logo_url ? 'Cambiar' : 'Subir'}
        </Boton>
        {e.logo_url && (
          <Boton variante="fantasma" icono="delete" cargando={quitar.isPending} onClick={() => quitar.mutate(undefined)}>
            Quitar
          </Boton>
        )}
      </div>
      <p className="mt-2 text-xs text-tenue">PNG, JPG o WebP, hasta 1 MB.</p>
    </Panel>
  );
}

function GrupoForm({ g, valores }: { g: GrupoParametros; valores: Record<string, unknown> }) {
  const { puede } = useSesion();
  const avisar = useAviso();
  const [f, setF] = useState<Record<string, unknown>>(valores);
  const guardar = useGuardar(guardarEmpresa, { invalidar: [['empresa']], exito: `${g.titulo}: guardado` });
  const cambiado = g.campos.some((c) => f[c.clave] !== valores[c.clave]);
  const error = (k: string) => guardar.errores[`${g.grupo}.${k}`];

  return (
    <Panel
      titulo={g.titulo}
      subtitulo={g.descripcion}
      accion={
        cambiado && (
          <div className="flex gap-2">
            <Boton variante="fantasma" onClick={() => setF(valores)}>
              Descartar
            </Boton>
            <Boton
              icono="save"
              cargando={guardar.isPending}
              disabled={!puede('empresa.configurar')}
              onClick={() => {
                const cuerpo = Object.fromEntries(g.campos.map((c) => [c.clave, f[c.clave] === '' ? null : f[c.clave]]));
                if (Object.values(cuerpo).some((v) => typeof v === 'number' && Number.isNaN(v))) return avisar('Hay un número inválido.', 'peligro');
                guardar.mutate({ [g.grupo]: cuerpo });
              }}
            >
              Guardar
            </Boton>
          </div>
        )
      }
    >
      <Grilla columnas={3}>
        {g.campos.map((c) => {
          const v = f[c.clave];
          if (c.tipo === 'si_no') return <Interruptor key={c.clave} etiqueta={c.etiqueta} ayuda={c.ayuda} checked={!!v} onChange={(x) => setF({ ...f, [c.clave]: x })} />;
          if (c.tipo === 'opcion')
            return <Selector key={c.clave} etiqueta={c.etiqueta} name={c.clave} value={String(v ?? '')} opciones={(c.opciones ?? []).map((o) => ({ valor: o.valor, texto: o.texto }))} onChange={(ev) => setF({ ...f, [c.clave]: ev.target.value })} error={error(c.clave)} />;
          const numerico = c.tipo === 'entero' || c.tipo === 'decimal';
          return (
            <Campo
              key={c.clave}
              name={c.clave}
              etiqueta={c.unidad ? `${c.etiqueta} (${c.unidad})` : c.etiqueta}
              ayuda={c.ayuda}
              type={c.tipo === 'hora' ? 'time' : numerico ? 'number' : 'text'}
              step={c.tipo === 'decimal' ? '0.01' : undefined}
              min={numerico ? 0 : undefined}
              value={v == null ? '' : String(v)}
              onChange={(ev) => setF({ ...f, [c.clave]: numerico ? (ev.target.value === '' ? '' : Number(ev.target.value)) : ev.target.value })}
              error={error(c.clave)}
            />
          );
        })}
      </Grilla>
    </Panel>
  );
}

export function EstadoIntegracion({ estado }: { estado: string | undefined }) {
  const t = { OK: 'verde', ERROR: 'rojo', SIMULADO: 'amarillo', NO_CONFIGURADA: 'gris' } as const;
  const txt = { OK: 'Conectada', ERROR: 'Con error', SIMULADO: 'Simulada', NO_CONFIGURADA: 'Sin configurar' } as Record<string, string>;
  return estado ? <Insignia tono={t[estado as keyof typeof t] ?? 'gris'}>{txt[estado] ?? estado}</Insignia> : <Insignia>Sin probar</Insignia>;
}
