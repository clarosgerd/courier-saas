import { cuerpoDireccion, DIRECCION_VACIA, type DireccionNueva } from '@/ui/FormDireccion';
import { PIEZA_VACIA, piezasEnvio, type Pieza } from '@/ui/Piezas';
import type { Perfil } from '@/auth/sesion';
import type { DesdeCotizador } from '../cotizar/Cotizar';

/** Artículo de un seguro electrónico (marca, modelo, serie/IMEI). */
export type Articulo = { articulo: string; marca: string; modelo: string; serie_imei: string; estado: string; cantidad: string; valor_unitario: string };
export const ARTICULO_VACIO: Articulo = { articulo: '', marca: '', modelo: '', serie_imei: '', estado: 'NUEVO', cantidad: '1', valor_unitario: '' };

/** Todo lo que se va completando en los 4 pasos del asistente de pre-guía (CLI-05 a 08). */
export type Borrador = {
  // Paso 1: remitente y recojo
  entrega_courier: 'RECOJO' | 'SUCURSAL';
  recojo: { direccion_id: string; fecha: string; horario: string; desde: string; hasta: string; nota: string };
  sucursal_origen_id: string;
  remitente: { nombre: string; celular: string };
  // Paso 2: destinatario
  destinatario: { contacto_id: string; nombre: string; celular: string; documento: string; empresa: string; email: string; guardar: boolean };
  entrega: { modo: 'DIRECCION' | 'NUEVA' | 'SUCURSAL'; direccion_id: string; nueva: DireccionNueva; guardar_direccion: boolean; sucursal_id: string };
  // Paso 3: piezas y servicio
  piezas: Pieza[];
  servicio_id: string;
  seguro: { activo: boolean; categoria: string; valor_asegurado: string; contenido: string; declaracion: boolean; items: Articulo[] };
  monto_cod: string;
  permite_cambios: boolean;
  ventana: { activa: boolean; fecha: string; desde: string; hasta: string };
  // Paso 4: pago
  pago: { medio: 'QR' | 'MENSAJERO' | 'POR_COBRAR' | 'CREDITO'; cupon: string; saldo_favor: boolean };
  factura: { nit_ci: string; razon_social: string };
  imprime_mensajero: boolean;
};

export function borradorInicial(remitente: { nombre: string; celular: string }, factura: { nit_ci: string; razon_social: string }, desde?: DesdeCotizador): Borrador {
  return {
    entrega_courier: 'RECOJO',
    recojo: { direccion_id: '', fecha: '', horario: '', desde: '', hasta: '', nota: '' },
    sucursal_origen_id: '',
    remitente,
    destinatario: { contacto_id: '', nombre: '', celular: '', documento: '', empresa: '', email: '', guardar: true },
    entrega: { modo: 'NUEVA', direccion_id: '', nueva: { ...DIRECCION_VACIA, ciudad_id: desde?.destino_ciudad_id ?? '' }, guardar_direccion: true, sucursal_id: '' },
    piezas: desde?.piezas ?? [{ ...PIEZA_VACIA }],
    servicio_id: desde?.servicio_id ?? '',
    seguro: {
      activo: !!desde?.seguro,
      categoria: desde?.seguro?.categoria ?? 'GENERAL',
      valor_asegurado: desde?.seguro?.valor_asegurado ?? '',
      contenido: '',
      declaracion: false,
      items: [{ ...ARTICULO_VACIO }],
    },
    monto_cod: '',
    permite_cambios: true,
    ventana: { activa: false, fecha: '', desde: '', hasta: '' },
    pago: { medio: 'QR', cupon: '', saldo_favor: false },
    factura,
    imprime_mensajero: false,
  };
}

/** El borrador vacío con el remitente y los datos de factura de la sesión. */
export const borradorDelPerfil = (perfil: Perfil | null, desde?: DesdeCotizador) =>
  borradorInicial(
    { nombre: perfil?.usuario.nombre ?? '', celular: perfil?.usuario.celular ?? '' },
    { nit_ci: perfil?.cliente.nit || perfil?.cliente.documento?.numero || '', razon_social: perfil?.cliente.razon_social || perfil?.cliente.nombre || '' },
    desde,
  );

const num = (v: string) => (v.trim() === '' ? undefined : Number(v.replace(',', '.')));
const texto = (v: string) => (v.trim() === '' ? undefined : v.trim());

/** El cuerpo de `POST /cli/envios` (y de `/cli/envios/validar`). */
export function cuerpoEnvio(b: Borrador) {
  const recojo = b.entrega_courier === 'RECOJO';
  const programado = b.recojo.horario === 'PROGRAMADO';
  const contacto = b.destinatario.contacto_id;
  const ventana = b.ventana.activa ? { fecha: b.ventana.fecha, desde: b.ventana.desde, hasta: b.ventana.hasta } : undefined;
  const medioConDescuento = b.pago.medio === 'QR' || b.pago.medio === 'MENSAJERO';
  return {
    entrega_courier: b.entrega_courier,
    recojo: recojo
      ? {
          direccion_id: Number(b.recojo.direccion_id) || undefined,
          fecha: texto(b.recojo.fecha),
          ...(programado ? { programado: true } : { desde: texto(b.recojo.desde), hasta: texto(b.recojo.hasta) }),
          nota: texto(b.recojo.nota),
        }
      : undefined,
    sucursal_origen_id: recojo ? undefined : Number(b.sucursal_origen_id) || undefined,
    remitente: { nombre: texto(b.remitente.nombre), celular: texto(b.remitente.celular) },
    destinatario: contacto
      ? { contacto_id: Number(contacto), documento: texto(b.destinatario.documento) }
      : {
          nombre: texto(b.destinatario.nombre),
          celular: texto(b.destinatario.celular),
          documento: texto(b.destinatario.documento),
          empresa: texto(b.destinatario.empresa),
          email: texto(b.destinatario.email),
          guardar: b.destinatario.guardar,
        },
    entrega:
      b.entrega.modo === 'SUCURSAL'
        ? { sucursal_id: Number(b.entrega.sucursal_id) || undefined, ventana }
        : b.entrega.modo === 'DIRECCION'
          ? { direccion_id: Number(b.entrega.direccion_id) || undefined, ventana }
          : { direccion: cuerpoDireccion(b.entrega.nueva), guardar_direccion: b.entrega.guardar_direccion, ventana },
    piezas: piezasEnvio(b.piezas),
    servicio_id: Number(b.servicio_id) || undefined,
    seguro: b.seguro.activo
      ? {
          categoria: b.seguro.categoria,
          valor_asegurado: num(b.seguro.valor_asegurado),
          contenido: texto(b.seguro.contenido),
          declaracion: b.seguro.declaracion,
          items:
            b.seguro.categoria === 'ELECTRONICO'
              ? b.seguro.items.map((i) => ({
                  articulo: i.articulo,
                  marca: texto(i.marca),
                  modelo: i.modelo,
                  serie_imei: i.serie_imei,
                  estado: i.estado,
                  cantidad: num(i.cantidad) ?? 1,
                  valor_unitario: num(i.valor_unitario),
                }))
              : undefined,
        }
      : null,
    monto_cod: num(b.monto_cod) ?? null,
    permite_cambios: b.seguro.activo ? undefined : b.permite_cambios,
    pago: { medio: b.pago.medio, cupon: medioConDescuento ? texto(b.pago.cupon) : undefined, saldo_favor: medioConDescuento && b.pago.saldo_favor },
    factura: texto(b.factura.nit_ci) ? { nit_ci: texto(b.factura.nit_ci), razon_social: texto(b.factura.razon_social) } : null,
    imprime_mensajero: recojo ? b.imprime_mensajero : undefined,
  };
}

/** El cuerpo de `POST /cli/cotizar` para listar los servicios del paso 3 con sus precios. */
export function cuerpoCotizar(b: Borrador) {
  const origen = b.entrega_courier === 'RECOJO' ? { direccion_id: Number(b.recojo.direccion_id) } : { sucursal_id: Number(b.sucursal_origen_id) };
  const destino =
    b.entrega.modo === 'SUCURSAL'
      ? { sucursal_id: Number(b.entrega.sucursal_id) }
      : b.entrega.modo === 'DIRECCION'
        ? { direccion_id: Number(b.entrega.direccion_id) }
        : { ciudad_id: Number(b.entrega.nueva.ciudad_id), lat: b.entrega.nueva.lat, lng: b.entrega.nueva.lng };
  return {
    origen,
    destino,
    piezas: piezasEnvio(b.piezas).map(({ descripcion: _d, ...p }) => p),
    seguro: b.seguro.activo && num(b.seguro.valor_asegurado) ? { categoria: b.seguro.categoria, valor_asegurado: num(b.seguro.valor_asegurado) } : null,
    monto_cod: num(b.monto_cod) ?? null,
    modalidad_pago: num(b.monto_cod) ? 'COD' : undefined,
  };
}

/** En qué paso se corrige cada error de la API (por el prefijo de la clave). */
export function pasoDelError(clave: string): number {
  if (/^(entrega_courier|recojo|sucursal_origen_id|remitente)/.test(clave)) return 0;
  if (/^(destinatario|entrega\.(direccion|sucursal_id|direccion_id)|entrega$)/.test(clave)) return 1;
  if (/^(piezas|servicio_id|seguro|monto_cod|permite_cambios|entrega\.ventana)/.test(clave)) return 2;
  return 3;
}

/**
 * Mismo id aunque uno venga como número (JSON de la API) y el otro como texto (formularios): los ids
 * del contrato dicen `string` pero llegan como número.
 */
export const mismoId = (a: unknown, b: unknown) => a != null && a !== '' && String(a) === String(b);

/** Respuesta de `POST /cli/envios/{guia}/duplicar`: lo necesario para precargar el asistente. */
export type Duplicado = {
  entrega_courier: 'RECOJO' | 'SUCURSAL';
  recojo: { direccion_id: string | number } | null;
  sucursal_origen_id: string | number | null;
  destinatario: { contacto_id?: string | number; nombre?: string; celular?: string; documento?: string };
  entrega: { sucursal_id?: string | number; direccion_id?: string | number } | [];
  piezas: { tipo_embalaje?: string; peso_kg?: number; largo_cm?: number; ancho_cm?: number; alto_cm?: number; descripcion?: string }[];
  servicio_id: string | number | null;
  monto_cod: number | null;
  pago: { medio: Borrador['pago']['medio'] };
  factura: { nit_ci?: string; razon_social?: string } | null;
};

const str = (v: unknown) => (v == null ? '' : String(v));

/** "Duplicar envío": el borrador con los datos de otra guía (el día y horario del recojo se eligen de nuevo). */
export function borradorDuplicado(base: Borrador, d: Duplicado): Borrador {
  const entrega = Array.isArray(d.entrega) ? {} : d.entrega;
  const contacto = str(d.destinatario.contacto_id);
  return {
    ...base,
    entrega_courier: d.entrega_courier,
    recojo: { ...base.recojo, direccion_id: str(d.recojo?.direccion_id) },
    sucursal_origen_id: str(d.sucursal_origen_id),
    destinatario: {
      ...base.destinatario,
      contacto_id: contacto,
      nombre: d.destinatario.nombre ?? '',
      celular: d.destinatario.celular ?? '',
      documento: d.destinatario.documento ?? '',
      guardar: !contacto,
    },
    entrega: entrega.sucursal_id
      ? { ...base.entrega, modo: 'SUCURSAL', sucursal_id: str(entrega.sucursal_id) }
      : entrega.direccion_id && contacto
        ? { ...base.entrega, modo: 'DIRECCION', direccion_id: str(entrega.direccion_id) }
        : base.entrega,
    piezas: d.piezas.length
      ? d.piezas.map((p) => ({
          tipo_embalaje: p.tipo_embalaje ?? '',
          peso_kg: str(p.peso_kg),
          largo_cm: str(p.largo_cm),
          ancho_cm: str(p.ancho_cm),
          alto_cm: str(p.alto_cm),
          cantidad: '1',
          descripcion: p.descripcion ?? '',
        }))
      : base.piezas,
    servicio_id: str(d.servicio_id),
    monto_cod: d.monto_cod ? String(d.monto_cod) : '',
    pago: { ...base.pago, medio: d.pago.medio },
    factura: d.factura?.nit_ci ? { nit_ci: d.factura.nit_ci, razon_social: d.factura.razon_social ?? '' } : base.factura,
  };
}

/** "Enviar a este destinatario" (libreta): el borrador con el destinatario y, si se eligió, su dirección. */
export function borradorParaDestinatario(base: Borrador, c: { id: string | number; nombre: string; celular: string; documento?: { numero: string } | null }, direccionId?: string | number): Borrador {
  return {
    ...base,
    destinatario: { ...base.destinatario, contacto_id: String(c.id), nombre: c.nombre, celular: c.celular, documento: c.documento?.numero ?? '', guardar: false },
    entrega: direccionId != null ? { ...base.entrega, modo: 'DIRECCION', direccion_id: String(direccionId) } : base.entrega,
  };
}
