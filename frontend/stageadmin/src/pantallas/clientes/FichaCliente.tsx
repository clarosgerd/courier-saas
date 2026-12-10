import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales, useTarifarios } from '@/api/catalogos';
import { useGuardar } from '@comun/api/mutacion';
import { useSesion } from '@/auth/sesion';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Grilla, Interruptor, Selector } from '@comun/ui/campos';
import { DialogoTexto } from '@comun/ui/Dialogos';
import { bs, diaCorto } from '@comun/ui/formato';
import { Kpi } from '@comun/ui/Kpi';
import { Modal } from '@comun/ui/Modal';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { UltimoCambio, type Cambio } from '@comun/ui/UltimoCambio';
import { CANAL, ESTADO_CLIENTE, MODALIDAD, type ClienteResumen, type TipoClienteCredito } from './Clientes';
import { UsuariosNit, VentanasRecojo, type UsuarioNit, type Ventana } from './secciones';

export type Ficha = ClienteResumen & {
  datos: { nombre: string; tipo_documento_codigo: string | null; nro_documento: string | null; complemento_doc: string | null; email: string | null; celular: string | null };
  facturacion: { razon_social: string | null; nit: string | null; email: string | null };
  credito: { modalidad_pago: string; limite_credito: number; dias_credito: number | null; saldo: number; vencido: number; disponible: number | null; bloqueado: boolean };
  tarifa_especial: { id: number; nombre: string } | null;
  seguridad_aerea: { expedidor_conocido: boolean; vence: string | null; vigente: boolean };
  alta: { canal: string; aprobado_por: string | null; aprobado_en: string | null; motivo_rechazo: string | null };
  usuarios: UsuarioNit[];
  direcciones: { id: number; alias: string | null; calle: string; numero: string | null; zona_barrio: string | null; referencia: string | null; predeterminada: boolean; sirve_recojo: boolean; ciudad: string | null }[];
  ventanas_recojo: Ventana[];
  envios: { id: number; numero: string; estado: string; importe_total: number; fecha: string | null }[];
  reclamos: { id: number; numero: string; tipo: string; estado: string; monto_reclamado: number; plazo_respuesta: string | null }[];
  ultimo_cambio: Cambio;
};

type Seccion = 'datos' | 'credito' | 'usuarios' | 'recojo' | 'historial';
type Accion = 'aprobar' | 'rechazar' | 'bloquear' | null;

/** Datos con que se abre un alta nueva (los demás campos quedan con su valor por defecto). */
export type AltaInicial = { tipo_persona?: 'NATURAL' | 'CORPORATIVO'; nombre?: string | null; razon_social?: string | null; nit?: string | null; email?: string | null; celular?: string | null };

export function FichaCliente({
  id,
  inicial,
  tipos,
  onCerrar,
  onCreado,
}: {
  id: number | null;
  inicial?: AltaInicial;
  tipos: TipoClienteCredito[];
  onCerrar: () => void;
  onCreado: (id: number) => void;
}) {
  const [seccion, setSeccion] = useState<Seccion>('datos');
  const [accion, setAccion] = useState<Accion>(null);
  const q = useQuery({
    queryKey: ['clientes', 'ficha', id],
    enabled: id != null,
    queryFn: async () => (await datos(api.GET('/admin/clientes/{cliente}', { params: { path: { cliente: id! } as never } }))).data as unknown as Ficha,
  });
  const c = q.data;
  const estado = useGuardar(
    ({ que, motivo }: { que: 'rechazar' | 'bloquear' | 'desbloquear'; motivo?: string }) =>
      datos(api.POST(`/admin/clientes/{cliente}/${que}` as '/admin/clientes/{cliente}/bloquear', { params: { path: { cliente: id! } as never }, body: (motivo ? { motivo } : {}) as never })),
    { invalidar: [['clientes']], exito: 'Cliente actualizado', alTerminar: () => setAccion(null) },
  );

  return (
    <Modal abierto lateral ancho="max-w-3xl" titulo={id == null ? 'Nuevo cliente' : (c?.nombre ?? 'Cliente')} onCerrar={onCerrar}>
      {id == null ? (
        <FormCliente tipos={tipos} inicial={inicial} onGuardado={onCreado} />
      ) : q.isPending ? (
        <Cargando />
      ) : q.isError ? (
        <Aviso>{q.error.message}</Aviso>
      ) : (
        c && (
          <>
            <div className="flex flex-wrap items-center gap-2 text-sm">
              <Insignia tono={ESTADO_CLIENTE[c.estado][1]}>{ESTADO_CLIENTE[c.estado][0]}</Insignia>
              <span className="text-tenue">{[c.codigo, c.documento, c.tipo_persona === 'CORPORATIVO' ? 'Empresa' : 'Persona', `alta por ${CANAL[c.alta.canal] ?? c.alta.canal}`].filter(Boolean).join(' · ')}</span>
              <span className="ml-auto flex gap-2">
                {c.estado === 'PENDIENTE' && (
                  <>
                    <Boton variante="secundario" onClick={() => setAccion('rechazar')}>
                      Rechazar
                    </Boton>
                    <Boton icono="how_to_reg" onClick={() => setAccion('aprobar')}>
                      Aprobar
                    </Boton>
                  </>
                )}
                {c.estado === 'ACTIVO' && (
                  <Boton variante="secundario" icono="block" onClick={() => setAccion('bloquear')}>
                    Bloquear
                  </Boton>
                )}
                {c.estado === 'BLOQUEADO' && (
                  <Boton variante="secundario" icono="lock_open" cargando={estado.isPending} onClick={() => estado.mutate({ que: 'desbloquear' })}>
                    Desbloquear
                  </Boton>
                )}
              </span>
            </div>
            {c.estado === 'RECHAZADO' && c.alta.motivo_rechazo && <Aviso tono="alerta">Rechazado: {c.alta.motivo_rechazo}</Aviso>}
            {c.estado === 'BLOQUEADO' && <Aviso>Bloqueado: no puede generar envíos nuevos hasta desbloquearlo.</Aviso>}
            <div className="grid gap-3 sm:grid-cols-3">
              <Kpi icono="account_balance_wallet" etiqueta="Saldo" valor={bs(c.credito.saldo)} tono={c.credito.saldo > 0 ? 'naranja' : 'verde'} />
              <Kpi icono="event_busy" etiqueta="Vencido" valor={bs(c.credito.vencido)} tono={c.credito.vencido > 0 ? 'rojo' : 'verde'} />
              <Kpi icono="credit_score" etiqueta="Crédito disponible" valor={c.credito.disponible == null ? '—' : bs(c.credito.disponible)} detalle={MODALIDAD[c.modalidad_pago]} />
            </div>
            <Pestanas
              actual={seccion}
              onCambiar={setSeccion}
              pestanas={[
                { valor: 'datos', texto: 'Datos' },
                { valor: 'credito', texto: 'Crédito y tarifa' },
                ...(c.tipo_persona === 'CORPORATIVO' ? [{ valor: 'usuarios' as const, texto: `Usuarios (${c.usuarios.length})` }] : []),
                { valor: 'recojo', texto: 'Recojo' },
                { valor: 'historial', texto: 'Envíos y reclamos' },
              ]}
            />
            {seccion === 'datos' && <FormCliente key={JSON.stringify(c)} c={c} tipos={tipos} partes="datos" />}
            {seccion === 'credito' && <FormCliente key={JSON.stringify(c)} c={c} tipos={tipos} partes="comercial" />}
            {seccion === 'usuarios' && <UsuariosNit c={c} />}
            {seccion === 'recojo' && <VentanasRecojo c={c} />}
            {seccion === 'historial' && <Historial c={c} />}
            <UltimoCambio cambio={c.ultimo_cambio} />
            {accion === 'aprobar' && <Aprobar c={c} tipos={tipos} onCerrar={() => setAccion(null)} />}
            {(accion === 'rechazar' || accion === 'bloquear') && (
              <DialogoTexto
                titulo={accion === 'rechazar' ? `Rechazar a ${c.nombre}` : `Bloquear a ${c.nombre}`}
                etiqueta="Motivo"
                textoBoton={accion === 'rechazar' ? 'Rechazar' : 'Bloquear'}
                obligatorio
                peligro
                cargando={estado.isPending}
                error={estado.errores.motivo ?? estado.errores.estado}
                onAceptar={(motivo) => estado.mutate({ que: accion, motivo })}
                onCerrar={() => setAccion(null)}
              >
                <p className="text-sm text-tenue">{accion === 'rechazar' ? 'Se le avisa por WhatsApp con el motivo.' : 'No podrá generar envíos nuevos hasta desbloquearlo.'}</p>
              </DialogoTexto>
            )}
          </>
        )
      )}
    </Modal>
  );
}

const txt = (n: number | null | undefined) => (n == null ? '' : String(n));
const num = (s: string) => (s.trim() === '' ? null : Number(s.replace(',', '.')));
const DOCUMENTOS = [
  { valor: 'CI', texto: 'Carnet de identidad' },
  { valor: 'PAS', texto: 'Pasaporte' },
  { valor: 'CEX', texto: 'Carnet de extranjero' },
  { valor: 'NIT', texto: 'NIT' },
];

/** Datos del cliente (`partes = datos`), su crédito y tarifa (`comercial`), o todo junto al crearlo. */
function FormCliente({ c, inicial, tipos, partes, onGuardado }: { c?: Ficha; inicial?: AltaInicial; tipos: TipoClienteCredito[]; partes?: 'datos' | 'comercial'; onGuardado?: (id: number) => void }) {
  const { puede } = useSesion();
  const sucursales = useSucursales();
  const verTarifas = puede('tarifa.editar');
  const tarifarios = useTarifarios(verTarifas);
  const [f, setF] = useState({
    tipo_persona: c?.tipo_persona ?? inicial?.tipo_persona ?? 'NATURAL',
    nombre: c?.datos.nombre ?? inicial?.nombre ?? '',
    codigo: c?.codigo ?? '',
    tipo_documento_codigo: c?.datos.tipo_documento_codigo ?? 'CI',
    nro_documento: c?.datos.nro_documento ?? '',
    complemento_doc: c?.datos.complemento_doc ?? '',
    razon_social: c?.facturacion.razon_social ?? inicial?.razon_social ?? '',
    nit: c?.facturacion.nit ?? inicial?.nit ?? '',
    email: c?.datos.email ?? inicial?.email ?? '',
    celular: c?.datos.celular ?? inicial?.celular ?? '',
    expedidor_conocido: c?.seguridad_aerea.expedidor_conocido ?? false,
    expedidor_conocido_vence: c?.seguridad_aerea.vence ?? '',
    sucursal_id: txt(c?.sucursal_id),
    tipo_cliente_id: txt(c?.tipo_cliente?.id),
    tarifario_id: txt(c?.tarifa_especial?.id),
    modalidad_pago: c?.credito.modalidad_pago ?? 'PREPAGO',
    limite_credito: txt(c?.credito.limite_credito ?? 0),
    dias_credito: txt(c?.credito.dias_credito ?? 0),
  });
  const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value });
  const datosP = !partes || partes === 'datos';
  const comercial = !partes || partes === 'comercial';
  const corporativo = f.tipo_persona === 'CORPORATIVO';
  const g = useGuardar(
    async () => {
      const body: Record<string, unknown> = {};
      if (datosP)
        Object.assign(body, {
          tipo_persona: f.tipo_persona,
          nombre: f.nombre,
          codigo: f.codigo || null,
          razon_social: f.razon_social || null,
          nit: f.nit || null,
          tipo_documento_codigo: corporativo ? null : f.tipo_documento_codigo,
          nro_documento: corporativo ? null : f.nro_documento || null,
          complemento_doc: corporativo ? null : f.complemento_doc || null,
          email: f.email || null,
          celular: f.celular || null,
          expedidor_conocido: f.expedidor_conocido,
          expedidor_conocido_vence: f.expedidor_conocido ? f.expedidor_conocido_vence || null : null,
        });
      if (comercial)
        Object.assign(body, {
          sucursal_id: num(f.sucursal_id),
          tipo_cliente_id: num(f.tipo_cliente_id),
          modalidad_pago: f.modalidad_pago,
          limite_credito: num(f.limite_credito) ?? 0,
          dias_credito: num(f.dias_credito) ?? 0,
          ...(verTarifas ? { tarifario_id: num(f.tarifario_id) } : {}),
        });
      const p = c ? api.PATCH('/admin/clientes/{cliente}', { params: { path: { cliente: c.id } as never }, body: body as never }) : api.POST('/admin/clientes', { body: body as never });
      return (await datos(p)) as unknown as { data: Ficha };
    },
    { invalidar: [['clientes']], exito: c ? 'Cliente guardado' : 'Cliente creado', alTerminar: (r) => onGuardado?.(r.data.id) },
  );
  const e = g.errores;
  const tipoElegido = tipos.find((t) => String(t.id) === f.tipo_cliente_id);

  return (
    <div className="space-y-4">
      {datosP && (
        <>
          {!c && (
            <Selector
              etiqueta="Tipo de cliente *"
              value={f.tipo_persona}
              onChange={set('tipo_persona')}
              opciones={[
                { valor: 'NATURAL', texto: 'Persona' },
                { valor: 'CORPORATIVO', texto: 'Empresa (con NIT)' },
              ]}
              error={e.tipo_persona}
            />
          )}
          <Grilla>
            <Campo etiqueta={corporativo ? 'Nombre comercial *' : 'Nombre completo *'} value={f.nombre} onChange={set('nombre')} error={e.nombre} />
            <Campo etiqueta="Código" placeholder="Se genera solo" value={f.codigo} onChange={set('codigo')} error={e.codigo} />
            {!corporativo && (
              <>
                <Selector etiqueta="Documento *" value={f.tipo_documento_codigo} onChange={set('tipo_documento_codigo')} opciones={DOCUMENTOS} error={e.tipo_documento_codigo} />
                <div className="grid grid-cols-[1fr_5rem] gap-2">
                  <Campo etiqueta="Número *" value={f.nro_documento} onChange={set('nro_documento')} error={e.nro_documento} />
                  <Campo etiqueta="Compl." value={f.complemento_doc} onChange={set('complemento_doc')} error={e.complemento_doc} />
                </div>
              </>
            )}
            <Campo etiqueta="Celular" inputMode="tel" value={f.celular} onChange={set('celular')} error={e.celular} ayuda="Para los avisos por WhatsApp." />
            <Campo etiqueta="Correo" type="email" value={f.email} onChange={set('email')} error={e.email} />
          </Grilla>
          <fieldset className="space-y-3 rounded-marca border border-borde p-4">
            <legend className="px-1 text-sm font-semibold">Facturación</legend>
            <Grilla>
              <Campo etiqueta={corporativo ? 'Razón social *' : 'Razón social'} value={f.razon_social} onChange={set('razon_social')} error={e.razon_social} />
              <Campo etiqueta={corporativo ? 'NIT *' : 'NIT'} value={f.nit} onChange={set('nit')} error={e.nit} />
            </Grilla>
          </fieldset>
          <fieldset className="space-y-3 rounded-marca border border-borde p-4">
            <legend className="px-1 text-sm font-semibold">Seguridad aérea</legend>
            <Interruptor etiqueta="Expedidor conocido" ayuda="Registrado ante la autoridad: su carga aérea pasa con menos controles." checked={f.expedidor_conocido} onChange={(v) => setF({ ...f, expedidor_conocido: v })} />
            {f.expedidor_conocido && <Campo etiqueta="Vence el *" type="date" value={f.expedidor_conocido_vence} onChange={set('expedidor_conocido_vence')} error={e.expedidor_conocido_vence} />}
            {c && c.seguridad_aerea.expedidor_conocido && !c.seguridad_aerea.vigente && <Aviso tono="alerta">El registro de expedidor conocido está vencido.</Aviso>}
          </fieldset>
        </>
      )}
      {comercial && (
        <>
          <Grilla>
            <Selector etiqueta="Sucursal que lo atiende" value={f.sucursal_id} vacio="Toda la empresa" onChange={set('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: `${s.abreviatura} · ${s.nombre}` }))} error={e.sucursal_id} />
            <Selector etiqueta="Tipo de cliente" value={f.tipo_cliente_id} vacio="General" onChange={set('tipo_cliente_id')} opciones={tipos.map((t) => ({ valor: t.id, texto: t.descripcion }))} error={e.tipo_cliente_id} />
            <Selector etiqueta="Forma de pago" value={f.modalidad_pago} onChange={set('modalidad_pago')} opciones={Object.entries(MODALIDAD).map(([valor, texto]) => ({ valor, texto }))} error={e.modalidad_pago} />
            {verTarifas ? (
              <Selector
                etiqueta="Tarifa especial"
                value={f.tarifario_id}
                vacio="La general"
                onChange={set('tarifario_id')}
                opciones={(tarifarios.data ?? []).filter((t) => t.activo).map((t) => ({ valor: t.id, texto: `${t.nombre}${t.servicio ? ` (${t.servicio.nombre})` : ''}` }))}
                error={e.tarifario_id}
              />
            ) : (
              <Campo etiqueta="Tarifa especial" value={c?.tarifa_especial?.nombre ?? 'La general'} disabled ayuda="Para cambiarla hace falta el permiso de tarifas." />
            )}
          </Grilla>
          {f.modalidad_pago === 'CREDITO' && (
            <fieldset className="space-y-3 rounded-marca border border-borde p-4">
              <legend className="px-1 text-sm font-semibold">Crédito</legend>
              {tipoElegido && !tipoElegido.permite_credito && <Aviso tono="alerta">El tipo «{tipoElegido.descripcion}» no permite crédito.</Aviso>}
              <Grilla>
                <Campo etiqueta="Límite (Bs) *" inputMode="decimal" value={f.limite_credito} onChange={set('limite_credito')} error={e.limite_credito} />
                <Campo etiqueta="Días de crédito *" inputMode="numeric" value={f.dias_credito} onChange={set('dias_credito')} error={e.dias_credito} />
              </Grilla>
            </fieldset>
          )}
        </>
      )}
      <div className="flex justify-end">
        <Boton icono="save" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
          {c ? 'Guardar' : 'Crear cliente'}
        </Boton>
      </div>
    </div>
  );
}

function Aprobar({ c, tipos, onCerrar }: { c: Ficha; tipos: TipoClienteCredito[]; onCerrar: () => void }) {
  const [f, setF] = useState({ tipo_cliente_id: txt(c.tipo_cliente?.id), modalidad_pago: c.modalidad_pago, limite_credito: '', dias_credito: '' });
  const g = useGuardar(
    () =>
      datos(
        api.POST('/admin/clientes/{cliente}/aprobar', {
          params: { path: { cliente: c.id } as never },
          body: { tipo_cliente_id: num(f.tipo_cliente_id), modalidad_pago: f.modalidad_pago, ...(f.modalidad_pago === 'CREDITO' ? { limite_credito: num(f.limite_credito) ?? 0, dias_credito: num(f.dias_credito) ?? 0 } : {}) } as never,
        }),
      ),
    { invalidar: [['clientes']], exito: `${c.nombre} aprobado`, alTerminar: onCerrar },
  );
  const e = g.errores;
  return (
    <Modal
      abierto
      titulo={`Aprobar a ${c.nombre}`}
      onCerrar={onCerrar}
      pie={
        <>
          <Boton variante="fantasma" onClick={onCerrar}>
            Cancelar
          </Boton>
          <Boton icono="how_to_reg" cargando={g.isPending} onClick={() => g.mutate(undefined)}>
            Aprobar
          </Boton>
        </>
      }
    >
      <p className="text-sm text-tenue">Queda activo al instante y se le avisa por WhatsApp. Podés definir ya cómo paga.</p>
      {e.estado && <Aviso>{e.estado}</Aviso>}
      <Selector etiqueta="Tipo de cliente" value={f.tipo_cliente_id} vacio="General" onChange={(x) => setF({ ...f, tipo_cliente_id: x.target.value })} opciones={tipos.map((t) => ({ valor: t.id, texto: t.descripcion }))} error={e.tipo_cliente_id} />
      <Selector etiqueta="Forma de pago" value={f.modalidad_pago} onChange={(x) => setF({ ...f, modalidad_pago: x.target.value as Ficha['modalidad_pago'] })} opciones={Object.entries(MODALIDAD).map(([valor, texto]) => ({ valor, texto }))} error={e.modalidad_pago} />
      {f.modalidad_pago === 'CREDITO' && (
        <Grilla>
          <Campo etiqueta="Límite (Bs) *" inputMode="decimal" value={f.limite_credito} onChange={(x) => setF({ ...f, limite_credito: x.target.value })} error={e.limite_credito} />
          <Campo etiqueta="Días de crédito *" inputMode="numeric" value={f.dias_credito} onChange={(x) => setF({ ...f, dias_credito: x.target.value })} error={e.dias_credito} />
        </Grilla>
      )}
    </Modal>
  );
}

function Historial({ c }: { c: Ficha }) {
  return (
    <div className="space-y-4">
      <Panel titulo="Últimos envíos">
        <Tabla
          filas={c.envios}
          clave={(g) => g.id}
          vacio="Todavía no hizo envíos."
          columnas={[
            { titulo: 'Guía', celda: (g) => <b>{g.numero}</b> },
            { titulo: 'Fecha', celda: (g) => (g.fecha ? diaCorto(g.fecha) : '—') },
            { titulo: 'Estado', celda: (g) => <Insignia>{g.estado}</Insignia> },
            { titulo: 'Importe', className: 'text-right', celda: (g) => bs(g.importe_total) },
          ]}
        />
      </Panel>
      <Panel titulo="Reclamos">
        <Tabla
          filas={c.reclamos}
          clave={(r) => r.id}
          vacio="Sin reclamos."
          columnas={[
            { titulo: 'Reclamo', celda: (r) => <b>{r.numero}</b> },
            { titulo: 'Tipo', celda: (r) => r.tipo },
            { titulo: 'Estado', celda: (r) => <Insignia>{r.estado}</Insignia> },
            { titulo: 'Monto', className: 'text-right', celda: (r) => bs(r.monto_reclamado) },
            { titulo: 'Responder hasta', celda: (r) => (r.plazo_respuesta ? diaCorto(r.plazo_respuesta) : '—') },
          ]}
        />
      </Panel>
    </div>
  );
}
