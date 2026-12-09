/**
 * Parámetros de la empresa (ADM-02 pestaña Operación y demás grupos de `ParametrosEmpresa`),
 * descritos para armar el formulario. Las claves son las del cuerpo de `PATCH /admin/empresa`.
 */
export type TipoCampo = 'hora' | 'entero' | 'decimal' | 'texto' | 'si_no' | 'opcion';
export type CampoParametro = { clave: string; etiqueta: string; tipo: TipoCampo; unidad?: string; ayuda?: string; opciones?: { valor: string; texto: string }[] };
export type GrupoParametros = { grupo: string; titulo: string; descripcion?: string; campos: CampoParametro[] };

const ALTA = [
  { valor: 'automatica', texto: 'Automática (entra directo)' },
  { valor: 'aprobacion', texto: 'Con aprobación de la empresa' },
];

export const GRUPOS: GrupoParametros[] = [
  {
    grupo: 'operacion',
    titulo: 'Operación',
    descripcion: 'Cortes del día, entregas y recojos.',
    campos: [
      { clave: 'hora_corte_recojos', etiqueta: 'Hora de corte de recojos', tipo: 'hora', ayuda: 'Pedidos después de esta hora pasan al día hábil siguiente.' },
      { clave: 'hora_corte_autogestion', etiqueta: 'Corte de autogestión del destinatario', tipo: 'hora' },
      { clave: 'hora_inicio_reparto', etiqueta: 'Inicio del reparto', tipo: 'hora' },
      { clave: 'intentos_max_entrega', etiqueta: 'Intentos máximos de entrega', tipo: 'entero' },
      { clave: 'radio_pod_metros', etiqueta: 'Radio permitido del POD', tipo: 'entero', unidad: 'm', ayuda: 'Distancia máxima entre el mensajero y la dirección al entregar.' },
      { clave: 'dias_custodia', etiqueta: 'Días de custodia', tipo: 'entero', unidad: 'días' },
      { clave: 'custodia_dias_gratis', etiqueta: 'Días de custodia sin cargo', tipo: 'entero', unidad: 'días' },
      { clave: 'custodia_cargo_diario', etiqueta: 'Cargo diario de custodia', tipo: 'decimal', unidad: 'Bs' },
      { clave: 'limite_recojos_por_mensajero', etiqueta: 'Recojos simultáneos por mensajero', tipo: 'entero' },
      { clave: 'radio_bolsa_recojos_metros', etiqueta: 'Radio de la bolsa de recojos', tipo: 'entero', unidad: 'm' },
      { clave: 'velocidad_reparto_kmh', etiqueta: 'Velocidad media de reparto', tipo: 'decimal', unidad: 'km/h' },
      { clave: 'minutos_por_parada', etiqueta: 'Minutos por parada', tipo: 'entero', unidad: 'min' },
      { clave: 'exigir_dispositivo', etiqueta: 'Exigir dispositivo aprobado a los mensajeros', tipo: 'si_no' },
    ],
  },
  {
    grupo: 'clientes',
    titulo: 'Alta de clientes',
    campos: [
      { clave: 'alta_persona', etiqueta: 'Personas', tipo: 'opcion', opciones: ALTA },
      { clave: 'alta_corporativo', etiqueta: 'Empresas (corporativos)', tipo: 'opcion', opciones: ALTA },
    ],
  },
  {
    grupo: 'cod',
    titulo: 'Contra entrega (COD)',
    campos: [
      { clave: 'comision_pct', etiqueta: 'Comisión', tipo: 'decimal', unidad: '%' },
      { clave: 'comision_minima', etiqueta: 'Comisión mínima', tipo: 'decimal', unidad: 'Bs' },
    ],
  },
  {
    grupo: 'flota',
    titulo: 'Flota',
    campos: [
      { clave: 'dias_aviso_documentos', etiqueta: 'Avisar vencimiento de documentos con', tipo: 'entero', unidad: 'días' },
      { clave: 'km_aviso_mantenimiento', etiqueta: 'Avisar mantenimiento con', tipo: 'entero', unidad: 'km' },
      { clave: 'aviso_diario', etiqueta: 'Aviso diario de alertas de flota', tipo: 'si_no' },
    ],
  },
  {
    grupo: 'simplificado',
    titulo: 'Sucursales en modo simplificado',
    campos: [
      { clave: 'muestra_pct', etiqueta: 'Muestra aleatoria al recibir', tipo: 'entero', unidad: '%' },
      { clave: 'muestra_min', etiqueta: 'Muestra mínima', tipo: 'entero', unidad: 'piezas' },
      { clave: 'max_diferencias_30d', etiqueta: 'Diferencias toleradas en 30 días', tipo: 'entero' },
      { clave: 'dias_fisica_obligatoria', etiqueta: 'Días con recepción física obligatoria al escalar', tipo: 'entero', unidad: 'días' },
    ],
  },
  {
    grupo: 'etiquetas',
    titulo: 'Etiquetas',
    campos: [{ clave: 'rollos_minimos_almacen', etiqueta: 'Rollos mínimos en almacén', tipo: 'entero' }],
  },
  {
    grupo: 'aereo',
    titulo: 'Carga aérea (StageAIR)',
    campos: [
      { clave: 'awb_prefijo', etiqueta: 'Prefijo de AWB', tipo: 'texto' },
      { clave: 'almacenaje_dias_gratis', etiqueta: 'Almacenaje sin cargo', tipo: 'entero', unidad: 'días' },
      { clave: 'almacenaje_cargo_kg_dia', etiqueta: 'Cargo de almacenaje', tipo: 'decimal', unidad: 'Bs/kg/día' },
      { clave: 'cierre_carga_minutos', etiqueta: 'Cierre de carga antes del vuelo', tipo: 'entero', unidad: 'min' },
    ],
  },
  {
    grupo: 'box',
    titulo: 'Casillero internacional (StageBOX)',
    campos: [
      { clave: 'direccion_warehouse', etiqueta: 'Dirección del warehouse', tipo: 'texto' },
      { clave: 'telefono_warehouse', etiqueta: 'Teléfono del warehouse', tipo: 'texto' },
      { clave: 'prefijo_casillero', etiqueta: 'Prefijo del casillero', tipo: 'texto' },
      { clave: 'numero_inicial_casillero', etiqueta: 'Número inicial de casillero', tipo: 'entero' },
      { clave: 'dias_urgente_sin_identificar', etiqueta: 'Sin identificar es urgente a los', tipo: 'entero', unidad: 'días' },
    ],
  },
];
