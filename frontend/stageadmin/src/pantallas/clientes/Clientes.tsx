import { useState } from 'react';
import { useLocation } from 'react-router';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api, datos } from '@/api/cliente';
import { useSucursales, type TipoCliente } from '@/api/catalogos';
import { Aviso, Boton, Campo, Cargando, Panel } from '@comun/ui/basicos';
import { Selector } from '@comun/ui/campos';
import { bs, diaCorto, entero } from '@comun/ui/formato';
import { Encabezado } from '@/ui/Shell';
import { Insignia, Tabla } from '@comun/ui/Tabla';
import { Pestanas } from '@comun/ui/Tabs';
import { HorariosEspeciales, ServiciosPedidos } from './Bandejas';
import { FichaCliente, type AltaInicial } from './FichaCliente';

export type ClienteResumen = {
  id: number;
  codigo: string | null;
  tipo_persona: 'NATURAL' | 'CORPORATIVO';
  nombre: string;
  razon_social: string | null;
  documento: string | null;
  tipo_cliente: { id: number; descripcion: string } | null;
  modalidad_pago: Modalidad;
  sucursal_id: number | null;
  saldo: number;
  estado: EstadoCliente;
  canal_alta: string;
  celular: string | null;
  ultimo_envio: string | null;
  created_at: string | null;
};
export type Modalidad = 'PREPAGO' | 'COLLECT' | 'COD' | 'CREDITO';
export type EstadoCliente = 'PENDIENTE' | 'ACTIVO' | 'RECHAZADO' | 'BLOQUEADO' | 'INACTIVO';
export type TipoClienteCredito = TipoCliente & { permite_credito: boolean };
type Lista = { data: ClienteResumen[]; meta: { current_page: number; last_page: number; total: number; pendientes: number; tipos_cliente: TipoClienteCredito[] } };

export const ESTADO_CLIENTE: Record<EstadoCliente, [string, 'verde' | 'amarillo' | 'rojo' | 'gris']> = {
  PENDIENTE: ['Pendiente', 'amarillo'],
  ACTIVO: ['Activo', 'verde'],
  RECHAZADO: ['Rechazado', 'gris'],
  BLOQUEADO: ['Bloqueado', 'rojo'],
  INACTIVO: ['Inactivo', 'gris'],
};
export const MODALIDAD: Record<Modalidad, string> = { PREPAGO: 'Prepago', COLLECT: 'Paga el destinatario', COD: 'Contra entrega', CREDITO: 'Crédito' };
export const CANAL: Record<string, string> = { ADMIN: 'Oficina', WEB: 'Sitio web', CLI: 'StageCLI', APP: 'App', MOSTRADOR: 'Mostrador' };

type Seccion = 'clientes' | 'altas' | 'servicios' | 'horarios';

/** ADM-10 Clientes: cartera, solicitudes de alta, servicios pedidos y horarios especiales de recojo. */
export function Clientes() {
  const [seccion, setSeccion] = useState<Seccion>('clientes');
  // Alta precargada (p. ej. desde una solicitud corporativa de Mensajes de contacto).
  const alta = (useLocation().state as { alta?: AltaInicial } | null)?.alta;
  const [abierto, setAbierto] = useState<number | 'nuevo' | null>(alta ? 'nuevo' : null);
  const pendientes = useQuery({
    queryKey: ['clientes', { estado: 'PENDIENTE', page: 1 }],
    queryFn: () => cargar({ estado: 'PENDIENTE' }, 1),
  });
  const tipos = pendientes.data?.meta.tipos_cliente ?? [];
  const nPend = pendientes.data?.meta.pendientes ?? 0;

  return (
    <>
      <Encabezado
        titulo="Clientes"
        subtitulo="Personas y empresas que envían con la empresa: datos, crédito, tarifa especial, usuarios y recojos."
        accion={
          <Boton icono="person_add" onClick={() => setAbierto('nuevo')}>
            Nuevo cliente
          </Boton>
        }
      />
      <Pestanas
        actual={seccion}
        onCambiar={setSeccion}
        pestanas={[
          { valor: 'clientes', texto: 'Clientes', icono: 'groups' },
          { valor: 'altas', texto: nPend ? `Solicitudes de alta (${nPend})` : 'Solicitudes de alta', icono: 'how_to_reg' },
          { valor: 'servicios', texto: 'Servicios pedidos', icono: 'package_2' },
          { valor: 'horarios', texto: 'Horarios especiales', icono: 'schedule' },
        ]}
      />
      <div className="mt-5">
        {seccion === 'clientes' && <ListaClientes onAbrir={setAbierto} />}
        {seccion === 'altas' && <ListaClientes onAbrir={setAbierto} estado="PENDIENTE" />}
        {seccion === 'servicios' && <ServiciosPedidos />}
        {seccion === 'horarios' && <HorariosEspeciales />}
      </div>
      {abierto && <FichaCliente id={abierto === 'nuevo' ? null : abierto} inicial={alta} tipos={tipos} onCerrar={() => setAbierto(null)} onCreado={setAbierto} />}
    </>
  );
}

async function cargar(filtro: Record<string, string>, page: number) {
  const query = { ...Object.fromEntries(Object.entries(filtro).filter(([, v]) => v)), page };
  return (await datos(api.GET('/admin/clientes', { params: { query: query as never } }))) as unknown as Lista;
}

function ListaClientes({ onAbrir, estado }: { onAbrir: (id: number) => void; estado?: 'PENDIENTE' }) {
  const sucursales = useSucursales();
  const [filtro, setFiltro] = useState({ q: '', estado: estado ?? '', tipo_persona: '', modalidad_pago: '', sucursal_id: '' });
  const [page, setPage] = useState(1);
  const q = useQuery({ queryKey: ['clientes', { ...filtro, page }], queryFn: () => cargar(filtro, page), placeholderData: keepPreviousData });
  const cambiar = (k: keyof typeof filtro) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
    setFiltro({ ...filtro, [k]: e.target.value });
    setPage(1);
  };
  const sigla = (id: number | null) => sucursales.data?.find((s) => s.id === id)?.abreviatura ?? '—';

  return (
    <Panel titulo={estado ? 'Solicitudes de alta' : undefined} subtitulo={estado ? 'Clientes que se registraron desde el sitio o StageCLI y esperan aprobación.' : undefined}>
      {!estado && (
        <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_9rem_10rem_11rem_10rem]">
          <Campo etiqueta="Buscar" placeholder="Nombre, código, CI o NIT" value={filtro.q} onChange={cambiar('q')} />
          <Selector etiqueta="Estado" value={filtro.estado} vacio="Todos" onChange={cambiar('estado')} opciones={Object.entries(ESTADO_CLIENTE).map(([valor, [texto]]) => ({ valor, texto }))} />
          <Selector
            etiqueta="Tipo"
            value={filtro.tipo_persona}
            vacio="Todos"
            onChange={cambiar('tipo_persona')}
            opciones={[
              { valor: 'NATURAL', texto: 'Persona' },
              { valor: 'CORPORATIVO', texto: 'Empresa' },
            ]}
          />
          <Selector etiqueta="Pago" value={filtro.modalidad_pago} vacio="Todos" onChange={cambiar('modalidad_pago')} opciones={Object.entries(MODALIDAD).map(([valor, texto]) => ({ valor, texto }))} />
          <Selector etiqueta="Sucursal" value={filtro.sucursal_id} vacio="Todas" onChange={cambiar('sucursal_id')} opciones={(sucursales.data ?? []).map((s) => ({ valor: s.id, texto: s.abreviatura }))} />
        </div>
      )}
      {q.isPending && <Cargando />}
      {q.isError && <Aviso>{q.error.message}</Aviso>}
      {q.data && (
        <>
          <Tabla
            filas={q.data.data}
            clave={(c) => c.id}
            onFila={(c) => onAbrir(c.id)}
            vacio={estado ? 'No hay solicitudes de alta pendientes.' : 'No hay clientes con esos filtros.'}
            columnas={[
              {
                titulo: 'Cliente',
                celda: (c) => (
                  <div>
                    <b>{c.nombre}</b>
                    <small className="block text-tenue">{[c.codigo, c.documento, c.tipo_persona === 'CORPORATIVO' ? 'Empresa' : 'Persona'].filter(Boolean).join(' · ')}</small>
                  </div>
                ),
              },
              ...(estado
                ? [
                    { titulo: 'Se registró por', celda: (c: ClienteResumen) => CANAL[c.canal_alta] ?? c.canal_alta },
                    { titulo: 'Fecha', celda: (c: ClienteResumen) => (c.created_at ? diaCorto(c.created_at) : '—') },
                    { titulo: 'Celular', celda: (c: ClienteResumen) => c.celular ?? '—' },
                  ]
                : [
                    { titulo: 'Tipo de cliente', celda: (c: ClienteResumen) => c.tipo_cliente?.descripcion ?? <span className="text-tenue">General</span> },
                    { titulo: 'Pago', celda: (c: ClienteResumen) => MODALIDAD[c.modalidad_pago] ?? c.modalidad_pago },
                    { titulo: 'Sucursal', celda: (c: ClienteResumen) => sigla(c.sucursal_id) },
                    { titulo: 'Saldo', className: 'text-right', celda: (c: ClienteResumen) => <span className={c.saldo > 0 ? 'font-semibold' : 'text-tenue'}>{bs(c.saldo)}</span> },
                    { titulo: 'Último envío', celda: (c: ClienteResumen) => (c.ultimo_envio ? diaCorto(c.ultimo_envio) : <span className="text-tenue">Nunca</span>) },
                  ]),
              { titulo: 'Estado', celda: (c) => <Insignia tono={ESTADO_CLIENTE[c.estado][1]}>{ESTADO_CLIENTE[c.estado][0]}</Insignia> },
            ]}
          />
          {q.data.meta.last_page > 1 && (
            <div className="mt-4 flex items-center justify-between text-sm text-tenue">
              <span>{entero(q.data.meta.total)} clientes</span>
              <div className="flex items-center gap-2">
                <Boton variante="secundario" icono="chevron_left" disabled={page <= 1} onClick={() => setPage(page - 1)} aria-label="Página anterior" />
                <span>
                  Página {q.data.meta.current_page} de {q.data.meta.last_page}
                </span>
                <Boton variante="secundario" icono="chevron_right" disabled={page >= q.data.meta.last_page} onClick={() => setPage(page + 1)} aria-label="Página siguiente" />
              </div>
            </div>
          )}
        </>
      )}
    </Panel>
  );
}
