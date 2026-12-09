-- =====================================================================
--  STAGE_CARGO_modelo_v14.sql
--  Ejecutar en una base vacía:  psql -d stage -v ON_ERROR_STOP=1 -f STAGE_CARGO_modelo_v14.sql
--  Probado en PostgreSQL 16.10 + PostGIS 3.
--
--  ERRORES CORREGIDOS DEL MODELO ORIGINAL (Courrier.sql)
--   1. Montos en FLOAT(10,2) (redondeo incorrecto)        -> NUMERIC(12,2)
--   2. coumtrack.FECHAHORA DATE (sin hora); coumdespacho.FECHA VARCHAR(40);
--      couttarea.FECHACERRADO DATE                         -> TIMESTAMPTZ
--   3. Celulares INTEGER (pierden + y ceros)               -> VARCHAR(20) E.164
--   4. Clave de empresa VARCHAR(3) en unas tablas e INTEGER en coumtrack
--                                                         -> tenant_id UUID en todas
--   5. Contraseñas en texto plano (coutpersonal.PASS, coudclienteuser.PASSWORD)
--                                                         -> usuario.password_hash
--   6. Dos FK sobre la misma columna coumguia.COUCODSUC (faltaba sucursal destino)
--                                                         -> sucursal_origen_id y sucursal_destino_id
--   7. Destinatarios duplicados en coumdestinatario y couddestinararios
--                                                         -> una sola tabla contacto
--   8. coumtrack con columnas de paquete repetidas y guía sin FK
--                                                         -> evento_tracking inmutable por pieza
--   9. PK sin autoincremento: coumguia, coudguia, coudclienteuser, manifiestodet
--                                                         -> UUID con valor por defecto
--  10. ORIGEN/DESTINO de la guía como texto libre          -> FK a ciudad y sucursal
--  11. Peso y volumen solo a nivel guía y detalle          -> peso y medidas por pieza
--  12. Sin unicidad: número de guía, código de barras, login
--                                                         -> UNIQUE por empresa
--  13. coudtraslados.CANTIDAD VARCHAR y traslados sin piezas
--                                                         -> lectura + contenedor_pieza
--  14. Ubicación como VARCHAR(40)                          -> geography(Point,4326)
--  15. Columna con espacio `RAZON SOCIAL`                  -> razon_social
--  16. Tablas sino/publico para booleanos                  -> BOOLEAN / CHECK
--  17. Catálogos sin descripción (couttipocarga, couttipoembalaje)
--  18. Textos muy cortos (DIRECCION 40, NOTAS 40, FOTO 40) -> TEXT
--  19. Dos catálogos de estado (coutestadoguia y coutestadotrack)
--                                                         -> estado_tracking único
--  20. Tablas legadas duplicadas: guia, manifiesto, manifiestodet, estadomanif,
--      tipopago, ingresos                                  -> eliminadas
--  21. Errores de nombre: couddestinararios, EXTENCION, COUDESDORMAPAG, COUNUNPERSONAL
--  22. Sin auditoría ni borrado lógico                     -> created_*, updated_at, deleted_at
--  23. coutdettarifario con columnas NORMAL e IMPORTE ambiguas
--                                                         -> tarifa_rango y tarifa_distancia
--  24. Seguro como tabla suelta sin reglas                -> seguro opcional con reglas (ver v5)
--
--  NOVEDADES v3 (comparación con DHL y UPS)
--   * Autogestión del destinatario por WhatsApp: enlace_destinatario,
--     solicitud_cambio_entrega (fecha, lugar, retiro en sucursal, autorizado,
--     instrucciones) con reglas en trigger; mensaje_entrante.
--   * Red de hubs: sucursal tipo HUB, guia_tramo y fn_plan_tramos().
--   * Estados nuevos: HUB (en hub de tránsito) y CUS (en custodia).
--   * Código de ruteo y ventana horaria en la guía; ETA en la tarea.
--   * Excepciones: regla_excepcion y excepcion.
--   * Reclamos: reclamo y reclamo_documento.
--   * Re-peso: ajuste_guia; notas de débito y crédito en factura.
--   * Recargo por combustible con vigencias (recargo_vigencia) y condiciones.
--   * Devoluciones iniciadas por el cliente (guia_original_id, es_retorno).
--   * Custodia de no reclamados.
--   * Seguridad de carga aérea: inspeccion_seguridad y expedidor conocido.
--   * Flota: inspeccion_vehiculo, mantenimiento_vehiculo, km por jornada.
--   * Vista de indicadores v_kpi_entregas.
--
--  NOVEDADES v4 (ventanas horarias y direcciones)
--   * ventana_recojo: el courrier asigna a cada cliente ventanas FIJAS
--     (recojo programado diario) o A_DEMANDA (solo puede pedir dentro de
--     ellas); validación en trigger y fn_generar_recojos_programados().
--   * Ventanas de entrega del cliente: por envío (guia.ventana_solicitada_*)
--     o como horario habitual de una dirección (ventana_entrega).
--   * direccion: sirve_recojo, contacto en sitio y una sola predeterminada.
--
--  NOVEDADES v5 (refinamiento con los mockups de Figma)
--   * Cliente NATURAL (llave: carnet) y CORPORATIVO (llave: NIT; sus empleados
--     son cliente_usuario y comparten direcciones y cuenta corriente).
--     Corrige la unicidad del carnet sin complemento (NULLS NOT DISTINCT).
--   * Alta de cliente automática o manual según parámetro (fn_cliente_alta).
--   * Sobre sin dimensiones y con peso tope (tipo_embalaje, fn_pieza_valida_embalaje).
--   * Seguro OPCIONAL en servicios que lo admiten; tasas por categoría
--     (tarifa_seguro); electrónicos con detalle por artículo (guia_seguro_item).
--   * Recojo creado al confirmar la pre-guía (fn_confirmar_preguia); el
--     seguimiento empieza en RAS "Por recoger".
--   * Manifiestos por destino final que viajan en varios despachos
--     (despacho_manifiesto); recepción teórica por número de despacho y física
--     uno a uno (fn_recepcion_teorica, fn_recepcion_fisica_cerrar).
--   * Inventarios (inventario, inventario_item, fn_inventario_abrir/leer).
--   * Zonas de almacén y administración de ubicaciones.
--   * Actas de carga y descarga del vehículo con el celular; arqueo declarado
--     por el mensajero y confirmado por caja.
--   * Entrega en ventanilla (mostrador), observaciones y categoría de fotos.
--   * Vehículos con capacidad de peso y volumen obligatoria y mensajero asignado.
--   * Chat central <-> mensajero (con clientes: WhatsApp). Sesiones y logout.
--   * Corrección: no se generan ni aceptan recojos en direcciones eliminadas.
--   * Corrección: 13 columnas con valores permitidos más largos que la columna
--     (por ejemplo ruta.estado no admitía su propio valor por defecto PLANIFICADA,
--     e intento_entrega.resultado no admitía ENTREGADO). Verificado contra el catálogo.
--
--  NOVEDADES v6 (StageWEB: sitio público de cada empresa)
--   * sitio_web (subdominio o dominio propio, marca, portada, redes, SEO) y
--     fn_tenant_por_dominio() para saber de qué empresa es cada visita.
--   * pagina_web, banner_web, pregunta_frecuente: contenido editable desde ADMIN.
--   * mensaje_contacto: formulario Contáctenos y solicitudes de cuenta corporativa.
--
--  NOVEDADES v7 (proceso operativo)
--   * Tipos de envío (SOBRE, CAJA_AEREA, CAJA_TERRESTRE) con modo de transporte:
--     una guía no mezcla aéreo y terrestre; contenidos como baterías de litio
--     solo van por tierra (fn_pieza_valida_modo).
--   * Envíos observados y división de guías (observacion_envio, fn_dividir_guia):
--     las piezas pasan a una guía nueva y se avisa al cliente. Estado OBS.
--   * Minidespachos entre oficina y mensajero, de REPARTO y de RECOLECCION, con
--     recepción teórica, física o aleatoria (reemplazan al acta de vehículo).
--   * Cupones como forma de pago: SALDO, ENVIO y DESCUENTO (cupon, cupon_uso,
--     v_cupon_saldo, fn_aplicar_cupon).
--   * Documentos impresos: guía en media carta, sticker, manifiesto,
--     minidespacho (plantilla_impresion) y registro de reimpresiones (impresion).
--   * Factura: enlaces al XML y a la verificación del SIN para la consulta.
--
--  NOVEDADES v8 (identidad de marca por empresa)
--   * marca: fuente única de logos (horizontal, isotipo, monocromo), colores,
--     tipografía, estilo de bordes, fondo de ingreso e historia. tenant y
--     sitio_web dejan de guardar logo y colores propios.
--   * fn_contraste y fn_color_accesible (WCAG) y vista v_marca_accesibilidad
--     para advertir colores poco legibles y sugerir el tono para textos.
--
--  NOVEDADES v9 (temas pendientes cerrados)
--   * Categorías de contenido (NORMAL, COMESTIBLE, REFRIGERADO, ELECTRONICO,
--     PELIGROSO, PESADO, FRAGIL, ANIMAL_VIVO) con reglas de modo de transporte,
--     embalaje y seguro; ajustes por empresa (categoria_contenido_tenant).
--     Pesado desde 30 kg por pieza; animales vivos no aceptados por defecto;
--     artículos que no se transportan (inflamables, explosivos).
--   * Cupones: modo de facturación (VENTA, USO, DESCUENTO), pago.facturable y
--     vista v_guia_por_facturar.
--   * Direcciones y destinatarios: eliminación con reglas y restauración.
--
--  NOVEDADES v10 (sucursales pequeñas y seguridad)
--   * CORRECCIÓN DE SEGURIDAD: las vistas se ejecutaban con los permisos de su
--     dueño y mostraban datos de otras empresas. Ahora todas usan
--     security_invoker = true y respetan el aislamiento por empresa.
--   * Talonarios de guías prenumeradas (rango_numeracion.talonario) y
--     fn_siguiente_numero_guia(), que nunca entrega un número de talonario.
--   * Importación de manifiestos desde Excel o foto (importacion_manifiesto,
--     importacion_fila, fn_importacion_validar, fn_importacion_confirmar).
--   * Regla "sin guía no viaja": bulto_sin_guia y excepción BULTO_SIN_GUIA.
--   * Indicador de registro en origen por sucursal (v_registro_en_origen).
--   * Comisión de agencias solo por guías registradas (comision_agencia).
--   * Canales de guía: MOSTRADOR_MOVIL, TALONARIO, IMPORTACION, REGULARIZACION.
--
--  NOVEDADES v11 (guía asistida por el mensajero)
--   * Canal de guía MENSAJERO: el mensajero llena y cobra la guía de un
--     remitente sin computadora (por ejemplo, una persona mayor).
--   * Recojos pedidos por WhatsApp (solicitud_recojo.origen = WHATSAPP).
--   * Firma de conformidad del remitente como evidencia (FIRMA_REMITENTE).
--
--  NOVEDADES v12 (contingencia de impresión)
--   * Stickers prenumerados: lotes de fabricación para la imprenta
--     (lote_etiquetas, archivo v_lote_etiquetas_archivo), rollos asignados a
--     mensajeros o sucursales y uso vinculado a la pieza (fn_usar_etiqueta).
--     Códigos SIGLA-E + 9 dígitos + verificador; sobreviven a la división de guías.
--   * Etiqueta manual con foto (fn_etiqueta_manual) y regularización en oficina;
--     una pieza con etiqueta manual no se consolida ni se despacha.
--   * Búsqueda por últimos dígitos en la descarga, limitada a las piezas del
--     mensajero en el día (fn_buscar_pieza_por_digitos); fn_resolver_codigo.
--   * Activos (impresoras, lectores, celulares, balanzas) y sus movimientos.
--   * Indicadores v_indicador_etiquetas y v_consumo_etiquetas.
--
--  NOVEDADES v13 (StageBOX: casillero internacional)
--   * Empresas de tipo CASILLERO con warehouse en el exterior (Miami).
--   * casillero, prealerta, guía de tipo CASILLERO con guia_casillero (peso
--     cobrable, USD y Bs), tarifa_casillero, tipo_cambio, paquete_sin_identificar.
--   * embarque_internacional (carga aérea, marítimo, equipaje), documento_aduana
--     y estados MIA, EMB, ADU, LIB, TRF.
--   * Envío encadenado entre empresas (convenio_interlinea, envio_encadenado) con
--     rastreo unificado (fn_tracking_encadenado) sin compartir datos internos.
--   * CORRECCIÓN DE SEGURIDAD: la partición de posicion_gps no tenía RLS y se
--     podía consultar directamente; ahora todas las particiones la tienen.
--
--  NOVEDADES v14 (modo simplificado de operación)
--   * sucursal.modo_operacion (COMPLETO o SIMPLIFICADO) y recepción física
--     obligatoria por escalamiento (recepcion_fisica_hasta).
--   * Rótulo a mano aceptado solo en modo simplificado (fn_rotular_pieza,
--     etiqueta ROTULO); el número manual de contingencia sigue bloqueado.
--   * Manifiestos automáticos por destino (fn_manifiestos_automaticos).
--   * Conteo de bultos en cada traspaso (conteo_bultos, fn_registrar_conteo).
--   * Muestra aleatoria en la recepción de despachos verificada por dígitos
--     (muestra_recepcion, fn_despacho_muestra, fn_verificar_muestra, fn_cerrar_muestra).
--   * Ubicación por regla: estante = origen + último dígito (fn_ubicar_por_regla).
--   * Escalamiento automático por diferencias (fn_evaluar_escalamiento) y vista v_modo_sucursal.
-- =====================================================================

-- =====================================================================
--  STAGE-CARGO  ·  Modelo de datos v2.0
--  Motor: PostgreSQL 16 + PostGIS 3
--  Reemplaza a Courrier.sql (MySQL 5, DeZign v6) corrigiendo sus errores.
--
--  Convenciones
--   * Tablas en singular y snake_case; claves primarias UUID (se pueden
--     generar en el celular del mensajero sin conexión).
--   * Toda tabla operativa lleva tenant_id (empresa) y está protegida con
--     Row Level Security: la aplicación fija  SET app.tenant_id = '<uuid>'.
--   * Montos NUMERIC(12,2); fechas con hora TIMESTAMPTZ; teléfonos texto
--     en formato E.164 (+591...); ubicaciones geography(Point,4326).
--   * Auditoría mínima en todas las tablas: created_at, created_by,
--     updated_at, deleted_at (borrado lógico).
--
--  Fuera de alcance en esta versión (se verá después):
--   * Ingresos y cobro del SaaS (planes, suscripciones, comisiones).
--   * Tabla legada `ingresos` del modelo original.
-- =====================================================================

CREATE EXTENSION IF NOT EXISTS pgcrypto;   -- gen_random_uuid(), hash de claves
CREATE EXTENSION IF NOT EXISTS postgis;    -- geography, polígonos de zonas
CREATE EXTENSION IF NOT EXISTS citext;     -- correos sin distinguir mayúsculas
CREATE EXTENSION IF NOT EXISTS btree_gist; -- vigencias sin superposición (recargo_vigencia)

-- ---------------------------------------------------------------------
-- Funciones utilitarias
-- ---------------------------------------------------------------------

-- Actualiza updated_at en cada UPDATE
CREATE OR REPLACE FUNCTION fn_set_updated_at() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  NEW.updated_at := now();
  RETURN NEW;
END $$;

-- Tenant de la sesión actual (lo fija la API en cada transacción)
CREATE OR REPLACE FUNCTION fn_tenant_actual() RETURNS uuid
LANGUAGE sql STABLE AS $$
  SELECT NULLIF(current_setting('app.tenant_id', true), '')::uuid
$$;

-- Dígito verificador módulo 7 (mismo método que la AWB IATA)
CREATE OR REPLACE FUNCTION fn_digito_mod7(p_numero bigint) RETURNS smallint
LANGUAGE sql IMMUTABLE AS $$
  SELECT (p_numero % 7)::smallint
$$;

-- Peso tarifable: mayor entre real y volumétrico, redondeado al 0,5 kg superior
CREATE OR REPLACE FUNCTION fn_peso_tarifable(
  p_peso_real numeric, p_largo numeric, p_ancho numeric, p_alto numeric,
  p_factor numeric DEFAULT 5000) RETURNS numeric
LANGUAGE sql IMMUTABLE AS $$
  SELECT round(ceil(2 * greatest(coalesce(p_peso_real, 0),
                     coalesce(p_largo * p_ancho * p_alto / NULLIF(p_factor, 0), 0))) / 2, 2)
$$;

-- =====================================================================
-- 1. CATÁLOGOS GLOBALES (sin tenant)
-- =====================================================================

-- Antes: coutpais
CREATE TABLE pais (
  codigo        CHAR(2)      PRIMARY KEY,            -- ISO 3166-1 (BO)
  nombre        VARCHAR(80)  NOT NULL,
  prefijo_tel   VARCHAR(5)
);

-- Antes: coutciudad (HUSO INTEGER -> zona horaria IANA)
CREATE TABLE ciudad (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  codigo        CHAR(3)      NOT NULL UNIQUE,        -- código IATA de la ciudad (LPB, VVI...)
  nombre        VARCHAR(80)  NOT NULL,
  departamento  VARCHAR(60),
  pais_codigo   CHAR(2)      NOT NULL REFERENCES pais(codigo),
  zona_horaria  VARCHAR(40)  NOT NULL DEFAULT 'America/La_Paz',
  centro        geography(Point, 4326),
  activo        BOOLEAN      NOT NULL DEFAULT true
);

-- Antes: couttipodoc
CREATE TABLE tipo_documento (
  codigo        VARCHAR(5)   PRIMARY KEY,            -- CI, NIT, PAS, CEX
  descripcion   VARCHAR(60)  NOT NULL
);

-- =====================================================================
-- 2. EMPRESA (TENANT) Y ORGANIZACIÓN
-- =====================================================================

-- Antes: coumempresa (PK VARCHAR(3) usada con tipos distintos en otras tablas)
CREATE TABLE tenant (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  sigla           CHAR(3)      NOT NULL UNIQUE,       -- EMP del código de pieza
  nombre          VARCHAR(120) NOT NULL,
  razon_social    VARCHAR(200),
  nit             VARCHAR(20),
  tipo_operador   VARCHAR(10)  NOT NULL DEFAULT 'COURRIER'
                  CHECK (tipo_operador IN ('COURRIER','AEROLINEA','CASILLERO','MIXTO')),
  prefijo_awb     CHAR(3),                            -- solo aerolíneas
  direccion       TEXT,
  telefono        VARCHAR(20),
  email           CITEXT,
  configuracion   JSONB        NOT NULL DEFAULT '{}'::jsonb,
  activo          BOOLEAN      NOT NULL DEFAULT true,
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  updated_at      TIMESTAMPTZ,
  CHECK (sigla ~ '^[A-Z]{3}$')
);

-- Identidad de marca de cada empresa (fuente única para StageWEB, StageCLI,
-- enlace del destinatario, consola, app del mensajero, documentos y correos).
-- Los colores de estado (entregado, fallido...) NO se personalizan.
CREATE TABLE marca (
  tenant_id          UUID         PRIMARY KEY REFERENCES tenant(id),
  nombre_comercial   VARCHAR(80)  NOT NULL,
  eslogan            VARCHAR(160),
  anio_fundacion     SMALLINT     CHECK (anio_fundacion BETWEEN 1900 AND 2100),
  historia           TEXT,                                -- alimenta la página Nosotros
  logo_horizontal_url TEXT,                               -- encabezados y documentos a color
  isotipo_url        TEXT,                                -- cuadrado: ícono, favicon, foto de WhatsApp
  logo_monocromo_url TEXT,                                -- guía, sticker y manifiesto en impresora térmica
  favicon_url        TEXT,
  fondo_ingreso_url  TEXT,                                -- imagen del login de StageCLI y de la consola
  color_primario     CHAR(7)      NOT NULL DEFAULT '#0F4C81',
  color_secundario   CHAR(7),
  color_acento       CHAR(7)      NOT NULL DEFAULT '#F28C28',
  tipografia         VARCHAR(16)  NOT NULL DEFAULT 'INTER'
                     CHECK (tipografia IN ('INTER','ROBOTO','POPPINS','MONTSERRAT','OPEN_SANS','LATO','NUNITO','SOURCE_SANS')),
  estilo_bordes      VARCHAR(10)  NOT NULL DEFAULT 'SUAVE' CHECK (estilo_bordes IN ('RECTO','SUAVE','REDONDEADO')),
  updated_at         TIMESTAMPTZ,
  updated_by         UUID,
  CHECK (color_primario ~ '^#[0-9A-Fa-f]{6}$'),
  CHECK (color_acento ~ '^#[0-9A-Fa-f]{6}$'),
  CHECK (color_secundario IS NULL OR color_secundario ~ '^#[0-9A-Fa-f]{6}$')
);

-- Contraste WCAG entre dos colores (1 a 21). Texto normal legible: 4,5 o más.
CREATE OR REPLACE FUNCTION fn_luminancia(p_hex text) RETURNS numeric
LANGUAGE sql IMMUTABLE AS $$
  SELECT 0.2126 * c[1] + 0.7152 * c[2] + 0.0722 * c[3]
  FROM (SELECT array_agg(CASE WHEN v <= 0.03928 THEN v / 12.92 ELSE power((v + 0.055) / 1.055, 2.4) END ORDER BY i) AS c
        FROM (SELECT i, ('x' || substr(p_hex, 2 * i, 2))::bit(8)::int / 255.0 AS v
              FROM generate_series(1, 3) AS i) canales) t
$$;

CREATE OR REPLACE FUNCTION fn_contraste(p_color text, p_fondo text DEFAULT '#FFFFFF') RETURNS numeric
LANGUAGE sql IMMUTABLE AS $$
  SELECT round((greatest(a, b) + 0.05) / (least(a, b) + 0.05), 2)
  FROM (SELECT fn_luminancia(p_color) AS a, fn_luminancia(p_fondo) AS b) x
$$;

-- Oscurece un color de marca hasta que se lea sobre el fondo (contraste >= 4,5).
-- Se usa para textos y botones; el color original queda para acentos.
CREATE OR REPLACE FUNCTION fn_color_accesible(p_color text, p_fondo text DEFAULT '#FFFFFF') RETURNS text
LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE r numeric; g numeric; b numeric; v_hex text := upper(p_color); i int := 0;
BEGIN
  r := ('x' || substr(p_color, 2, 2))::bit(8)::int;
  g := ('x' || substr(p_color, 4, 2))::bit(8)::int;
  b := ('x' || substr(p_color, 6, 2))::bit(8)::int;
  WHILE fn_contraste(v_hex, p_fondo) < 4.5 AND i < 60 LOOP
    r := r * 0.95; g := g * 0.95; b := b * 0.95; i := i + 1;
    v_hex := '#' || lpad(upper(to_hex(round(r)::int)), 2, '0')
                 || lpad(upper(to_hex(round(g)::int)), 2, '0')
                 || lpad(upper(to_hex(round(b)::int)), 2, '0');
  END LOOP;
  RETURN v_hex;
END $$;

-- Antes: coumempresasuc
CREATE TABLE sucursal (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  abreviatura   VARCHAR(6)   NOT NULL,
  nombre        VARCHAR(80)  NOT NULL,
  tipo          VARCHAR(12)  NOT NULL DEFAULT 'OFICINA'
                CHECK (tipo IN ('OFICINA','HUB','ALMACEN','AEROPUERTO','AGENCIA','WAREHOUSE')),   -- WAREHOUSE: bodega en el exterior (Miami)
  ciudad_id     UUID         NOT NULL REFERENCES ciudad(id),
  direccion     TEXT,
  ubicacion     geography(Point, 4326),
  telefono      VARCHAR(20),
  email         CITEXT,
  -- COMPLETO: stickers y escaneo · SIMPLIFICADO: rótulo a mano, conteo de bultos y muestra aleatoria
  modo_operacion VARCHAR(12)  NOT NULL DEFAULT 'COMPLETO' CHECK (modo_operacion IN ('COMPLETO','SIMPLIFICADO')),
  recepcion_fisica_hasta DATE,                        -- escalamiento automático por diferencias
  motivo_escalamiento    TEXT,
  activa        BOOLEAN      NOT NULL DEFAULT true,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by    UUID,
  updated_at    TIMESTAMPTZ,
  deleted_at    TIMESTAMPTZ,
  UNIQUE (tenant_id, abreviatura)
);

-- Una sucursal con recepción física forzada (por diferencias recientes) no puede
-- recibir en forma teórica ni aleatoria hasta la fecha indicada
CREATE OR REPLACE FUNCTION fn_exigir_recepcion_permitida(p_sucursal uuid, p_modo text) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE v_hasta date;
BEGIN
  SELECT recepcion_fisica_hasta INTO v_hasta FROM sucursal WHERE id = p_sucursal;
  IF p_modo <> 'FISICA' AND v_hasta IS NOT NULL AND v_hasta >= current_date THEN
    RAISE EXCEPTION 'Por diferencias recientes, esta sucursal debe recibir en forma física (uno a uno) hasta el %', to_char(v_hasta, 'DD/MM/YYYY');
  END IF;
END $$;

CREATE TABLE horario_atencion (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  sucursal_id   UUID         NOT NULL REFERENCES sucursal(id),
  dia_semana    SMALLINT     NOT NULL CHECK (dia_semana BETWEEN 1 AND 7),  -- 1 = lunes
  hora_desde    TIME         NOT NULL,
  hora_hasta    TIME         NOT NULL,
  CHECK (hora_hasta > hora_desde)
);

-- Polígonos de reparto: cada dirección se asigna a una zona automáticamente
CREATE TABLE zona_reparto (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  sucursal_id   UUID         NOT NULL REFERENCES sucursal(id),
  codigo        VARCHAR(10)  NOT NULL,
  nombre        VARCHAR(80)  NOT NULL,
  area          geography(MultiPolygon, 4326) NOT NULL,
  es_extendida  BOOLEAN      NOT NULL DEFAULT false,   -- aplica recargo de zona extendida
  activa        BOOLEAN      NOT NULL DEFAULT true,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  updated_at    TIMESTAMPTZ,
  UNIQUE (tenant_id, codigo)
);
CREATE INDEX ix_zona_reparto_area ON zona_reparto USING gist (area);

CREATE TABLE parametro (
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  clave         VARCHAR(60)  NOT NULL,
  valor         JSONB        NOT NULL,
  descripcion   TEXT,
  updated_at    TIMESTAMPTZ,
  PRIMARY KEY (tenant_id, clave)
);

-- =====================================================================
-- 3. SEGURIDAD
--    Antes: login y contraseña en texto plano en coutpersonal.PASS y
--    coudclienteuser.PASSWORD. Ahora un único usuario con hash.
-- =====================================================================

CREATE TABLE rol (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         REFERENCES tenant(id),   -- NULL = rol de plataforma o plantilla
  codigo        VARCHAR(30)  NOT NULL,
  nombre        VARCHAR(80)  NOT NULL,
  UNIQUE NULLS NOT DISTINCT (tenant_id, codigo)
);

CREATE TABLE permiso (
  codigo        VARCHAR(60)  PRIMARY KEY,              -- 'guia.anular', 'tarifa.editar'
  modulo        VARCHAR(20)  NOT NULL,                 -- CLI, MESSENGER, LOG, ADMIN, AIR, BACK
  descripcion   TEXT
);

CREATE TABLE rol_permiso (
  rol_id        UUID         NOT NULL REFERENCES rol(id) ON DELETE CASCADE,
  permiso       VARCHAR(60)  NOT NULL REFERENCES permiso(codigo),
  PRIMARY KEY (rol_id, permiso)
);

CREATE TABLE usuario (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         REFERENCES tenant(id),  -- NULL = usuario de plataforma (StageBACK)
  tipo            VARCHAR(12)  NOT NULL
                  CHECK (tipo IN ('PLATAFORMA','PERSONAL','CLIENTE')),
  login           CITEXT       NOT NULL,
  email           CITEXT,
  celular         VARCHAR(20),
  password_hash   TEXT         NOT NULL,               -- Argon2id / bcrypt, nunca texto plano
  mfa_secreto     TEXT,
  estado          VARCHAR(10)  NOT NULL DEFAULT 'ACTIVO'
                  CHECK (estado IN ('ACTIVO','BLOQUEADO','INACTIVO')),
  ultimo_acceso   TIMESTAMPTZ,
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by      UUID,
  updated_at      TIMESTAMPTZ,
  deleted_at      TIMESTAMPTZ,
  UNIQUE NULLS NOT DISTINCT (tenant_id, login)
);

CREATE TABLE usuario_rol (
  usuario_id    UUID         NOT NULL REFERENCES usuario(id) ON DELETE CASCADE,
  rol_id        UUID         NOT NULL REFERENCES rol(id),
  sucursal_id   UUID         REFERENCES sucursal(id),  -- NULL = todas las sucursales
  PRIMARY KEY (usuario_id, rol_id)
);

-- Celulares de mensajeros registrados (revocables)
CREATE TABLE dispositivo (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  usuario_id    UUID         NOT NULL REFERENCES usuario(id),
  identificador VARCHAR(100) NOT NULL,
  modelo        VARCHAR(80),
  token_push    TEXT,
  activo        BOOLEAN      NOT NULL DEFAULT true,
  registrado_en TIMESTAMPTZ  NOT NULL DEFAULT now(),
  revocado_en   TIMESTAMPTZ,
  UNIQUE (tenant_id, identificador)
);

-- Sesiones activas: el logout las cierra y el administrador puede revocarlas
CREATE TABLE sesion (
  id                 UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          UUID         REFERENCES tenant(id),
  usuario_id         UUID         NOT NULL REFERENCES usuario(id) ON DELETE CASCADE,
  dispositivo_id     UUID         REFERENCES dispositivo(id),
  aplicacion         VARCHAR(10)  NOT NULL CHECK (aplicacion IN ('CLI','MESSENGER','LOG','ADMIN','AIR','BACK')),
  refresh_token_hash CHAR(64)     NOT NULL UNIQUE,
  ip                 INET,
  user_agent         TEXT,
  creada_en          TIMESTAMPTZ  NOT NULL DEFAULT now(),
  expira_en          TIMESTAMPTZ  NOT NULL,
  ultimo_uso         TIMESTAMPTZ,
  cerrada_en         TIMESTAMPTZ,
  motivo_cierre      VARCHAR(12)  CHECK (motivo_cierre IN ('LOGOUT','EXPIRADA','REVOCADA','CAMBIO_CLAVE'))
);
CREATE INDEX ix_sesion_usuario ON sesion (usuario_id) WHERE cerrada_en IS NULL;

-- Bitácora inmutable de cambios sensibles
CREATE TABLE auditoria (
  id            BIGINT       GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id     UUID         REFERENCES tenant(id),
  usuario_id    UUID,
  tabla         VARCHAR(60)  NOT NULL,
  registro_id   UUID,
  accion        VARCHAR(10)  NOT NULL CHECK (accion IN ('INSERT','UPDATE','DELETE','LOGIN','EXPORT')),
  antes         JSONB,
  despues       JSONB,
  ip            INET,
  ubicacion     geography(Point, 4326),
  ocurrido_en   TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_auditoria_registro ON auditoria (tenant_id, tabla, registro_id);
-- =====================================================================
-- 4. PERSONAL Y FLOTA
-- =====================================================================

-- Antes: couttipopersonal
CREATE TABLE tipo_personal (
  codigo        VARCHAR(12)  PRIMARY KEY,             -- MENSAJERO, OPERADOR, SUPERVISOR...
  descripcion   VARCHAR(60)  NOT NULL
);

-- Antes: coutpersonal (CELULAR INTEGER, PASS en texto plano, LOGIN sin índice único)
CREATE TABLE personal (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  usuario_id      UUID         UNIQUE REFERENCES usuario(id),
  codigo_interno  VARCHAR(20),                        -- antes GRLCODANA
  nombre          VARCHAR(120) NOT NULL,
  nombre_corto    VARCHAR(12),
  tipo_documento  VARCHAR(5)   REFERENCES tipo_documento(codigo),
  nro_documento   VARCHAR(20),
  celular         VARCHAR(20),
  tipo_personal   VARCHAR(12)  NOT NULL REFERENCES tipo_personal(codigo),
  sucursal_id     UUID         NOT NULL REFERENCES sucursal(id),
  estado          VARCHAR(10)  NOT NULL DEFAULT 'ACTIVO'
                  CHECK (estado IN ('ACTIVO','VACACION','BAJA','SUSPENDIDO')),
  puntaje         INTEGER      NOT NULL DEFAULT 0,
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by      UUID,
  updated_at      TIMESTAMPTZ,
  deleted_at      TIMESTAMPTZ,
  UNIQUE (tenant_id, codigo_interno)
);

-- Zonas habituales de cada mensajero
CREATE TABLE personal_zona (
  personal_id   UUID         NOT NULL REFERENCES personal(id) ON DELETE CASCADE,
  zona_id       UUID         NOT NULL REFERENCES zona_reparto(id),
  PRIMARY KEY (personal_id, zona_id)
);

-- Antes: couttipotransporte
CREATE TABLE tipo_transporte (
  codigo        VARCHAR(8)   PRIMARY KEY,             -- MOTO, FURGON, CAMION, BUS, AVION
  descripcion   VARCHAR(60)  NOT NULL,
  ambito        VARCHAR(10)  NOT NULL CHECK (ambito IN ('LOCAL','TRONCAL','AEREO'))
);

CREATE TABLE vehiculo (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  sucursal_id     UUID         NOT NULL REFERENCES sucursal(id),
  placa           VARCHAR(12)  NOT NULL,
  tipo_transporte VARCHAR(8)   NOT NULL REFERENCES tipo_transporte(codigo),
  descripcion     VARCHAR(80),
  marca           VARCHAR(40),
  modelo          VARCHAR(60),
  anio            SMALLINT,
  capacidad_kg    NUMERIC(10,2) NOT NULL CHECK (capacidad_kg > 0),   -- peso máximo de carga
  caja_largo_cm   NUMERIC(8,1),                                      -- medidas útiles de la caja o maletero
  caja_ancho_cm   NUMERIC(8,1),
  caja_alto_cm    NUMERIC(8,1),
  capacidad_m3    NUMERIC(8,3) NOT NULL CHECK (capacidad_m3 > 0),    -- volumen útil (se calcula de la caja si se cargó)
  es_propio       BOOLEAN      NOT NULL DEFAULT true,
  activo          BOOLEAN      NOT NULL DEFAULT true,
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  updated_at      TIMESTAMPTZ,
  UNIQUE (tenant_id, placa)
);

-- Mensajero asignado a cada vehículo, con vigencia. Un mensajero no puede
-- tener dos vehículos asignados en el mismo período.
CREATE TABLE vehiculo_asignacion (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  vehiculo_id   UUID         NOT NULL REFERENCES vehiculo(id),
  personal_id   UUID         NOT NULL REFERENCES personal(id),
  desde         DATE         NOT NULL DEFAULT current_date,
  hasta         DATE,
  asignado_por  UUID,
  CHECK (hasta IS NULL OR hasta >= desde),
  EXCLUDE USING gist (personal_id WITH =,
                      daterange(desde, coalesce(hasta, 'infinity'::date), '[]') WITH &&)
);

-- Antes: couavisos (DESCRIPCION VARCHAR(40))
CREATE TABLE aviso (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  sucursal_id   UUID         REFERENCES sucursal(id),  -- NULL = todas
  titulo        VARCHAR(120) NOT NULL,
  contenido     TEXT         NOT NULL,
  vigente_desde TIMESTAMPTZ  NOT NULL DEFAULT now(),
  vigente_hasta TIMESTAMPTZ,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by    UUID
);

-- =====================================================================
-- 5. CLIENTES, DIRECCIONES Y DESTINATARIOS
-- =====================================================================

-- Antes: couttipocliente
CREATE TABLE tipo_cliente (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  codigo          VARCHAR(10)  NOT NULL,              -- A, B, C, EVENTUAL
  descripcion     VARCHAR(60)  NOT NULL,
  permite_credito BOOLEAN      NOT NULL DEFAULT false,
  UNIQUE (tenant_id, codigo)
);

-- Antes: coumcliente (`RAZON SOCIAL` con espacio, CELULAR INTEGER, EXTENCION,
-- estado/público como tablas sino/publico, UBICACION VARCHAR(40))
CREATE TABLE cliente (
  id                UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID         NOT NULL REFERENCES tenant(id),
  codigo            VARCHAR(20),                       -- código visible del cliente
  -- NATURAL: la llave es el carnet (CI + complemento)
  -- CORPORATIVO: la llave es el NIT; sus empleados son cliente_usuario y
  -- comparten direcciones, destinatarios y cuenta corriente del NIT
  tipo_persona      VARCHAR(12)  NOT NULL DEFAULT 'NATURAL'
                    CHECK (tipo_persona IN ('NATURAL','CORPORATIVO')),
  nombre            VARCHAR(150) NOT NULL,
  razon_social      VARCHAR(200),                      -- para la factura
  tipo_documento    VARCHAR(5)   REFERENCES tipo_documento(codigo),
  nro_documento     VARCHAR(20),
  complemento_doc   VARCHAR(5),                        -- antes EXTENCION
  nit               VARCHAR(20),
  email             CITEXT,
  celular           VARCHAR(20),
  tipo_cliente_id   UUID         REFERENCES tipo_cliente(id),
  tarifario_id      UUID,                              -- FK al final (tabla tarifario)
  modalidad_pago    VARCHAR(10)  NOT NULL DEFAULT 'PREPAGO'
                    CHECK (modalidad_pago IN ('PREPAGO','COLLECT','COD','CREDITO')),
  limite_credito    NUMERIC(12,2) NOT NULL DEFAULT 0,
  dias_credito      SMALLINT     NOT NULL DEFAULT 0,
  expedidor_conocido       BOOLEAN NOT NULL DEFAULT false,   -- seguridad de carga aérea
  expedidor_conocido_vence DATE,
  estado            VARCHAR(10)  NOT NULL DEFAULT 'PENDIENTE'
                    CHECK (estado IN ('PENDIENTE','ACTIVO','RECHAZADO','BLOQUEADO','INACTIVO')),
  canal_alta        VARCHAR(10)  NOT NULL DEFAULT 'WEB' CHECK (canal_alta IN ('WEB','MOSTRADOR','CALLCENTER','ADMIN')),
  aprobado_por      UUID,                              -- usuario que aprobó el alta (si es manual)
  aprobado_en       TIMESTAMPTZ,
  motivo_rechazo    TEXT,
  created_at        TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by        UUID,
  updated_at        TIMESTAMPTZ,
  deleted_at        TIMESTAMPTZ,
  UNIQUE (tenant_id, codigo),
  CHECK (tipo_persona <> 'NATURAL'     OR (tipo_documento IS NOT NULL AND nro_documento IS NOT NULL)),
  CHECK (tipo_persona <> 'CORPORATIVO' OR (nit IS NOT NULL AND razon_social IS NOT NULL))
);
-- Llave del remitente persona: el carnet (NULLS NOT DISTINCT: sin complemento también es único)
CREATE UNIQUE INDEX ux_cliente_documento ON cliente (tenant_id, tipo_documento, nro_documento, complemento_doc)
  NULLS NOT DISTINCT WHERE tipo_persona = 'NATURAL' AND deleted_at IS NULL;
-- Llave del cliente corporativo: el NIT
CREATE UNIQUE INDEX ux_cliente_nit ON cliente (tenant_id, nit)
  WHERE tipo_persona = 'CORPORATIVO' AND deleted_at IS NULL;

-- Alta automática o manual según el parámetro 'alta_cliente_modo' de la empresa:
--   {"NATURAL":"AUTOMATICA","CORPORATIVO":"MANUAL"}   (por defecto: persona automática, corporativo manual)
CREATE OR REPLACE FUNCTION fn_cliente_alta() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_modo text;
BEGIN
  IF NEW.canal_alta IN ('WEB','CALLCENTER') AND NEW.estado = 'PENDIENTE' THEN
    SELECT p.valor ->> NEW.tipo_persona INTO v_modo
    FROM parametro p WHERE p.tenant_id = NEW.tenant_id AND p.clave = 'alta_cliente_modo';
    v_modo := coalesce(v_modo, CASE NEW.tipo_persona WHEN 'NATURAL' THEN 'AUTOMATICA' ELSE 'MANUAL' END);
    IF v_modo = 'AUTOMATICA' THEN
      NEW.estado := 'ACTIVO';
      NEW.aprobado_en := now();
    END IF;
  ELSIF NEW.canal_alta IN ('MOSTRADOR','ADMIN') AND NEW.estado = 'PENDIENTE' THEN
    NEW.estado := 'ACTIVO';                       -- alta hecha por personal de la empresa
    NEW.aprobado_por := NEW.created_by;
    NEW.aprobado_en := now();
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_cliente_alta BEFORE INSERT ON cliente FOR EACH ROW EXECUTE FUNCTION fn_cliente_alta();

-- Antes: coudclienteuser (PK sin autoincremento, PASSWORD en texto plano)
-- Empleados de un cliente CORPORATIVO (secretaria, encargado de envíos...).
-- Envían a nombre del NIT, comparten sus direcciones y destinatarios, y lo
-- que envían a crédito se carga a la cuenta corriente del NIT.
CREATE TABLE cliente_usuario (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  cliente_id    UUID         NOT NULL REFERENCES cliente(id),
  usuario_id    UUID         UNIQUE REFERENCES usuario(id),
  nombre        VARCHAR(120) NOT NULL,
  tipo_documento VARCHAR(5)  REFERENCES tipo_documento(codigo),
  nro_documento VARCHAR(20),
  celular       VARCHAR(20),
  area          VARCHAR(80),
  puede_credito BOOLEAN      NOT NULL DEFAULT true,   -- puede enviar a la cuenta corriente del NIT
  ciudad_id     UUID         REFERENCES ciudad(id),
  es_admin      BOOLEAN      NOT NULL DEFAULT false,  -- puede crear otros dependientes
  activo        BOOLEAN      NOT NULL DEFAULT true,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  updated_at    TIMESTAMPTZ
);

-- Antes: coumdestinatario y couddestinararios (dos tablas para lo mismo)
-- Destinatarios frecuentes del cliente
CREATE TABLE contacto (
  id                 UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          UUID         NOT NULL REFERENCES tenant(id),
  cliente_id         UUID         NOT NULL REFERENCES cliente(id),
  cliente_usuario_id UUID         REFERENCES cliente_usuario(id),  -- NULL = de todo el cliente
  nombre             VARCHAR(150) NOT NULL,
  empresa            VARCHAR(150),
  tipo_documento     VARCHAR(5)   REFERENCES tipo_documento(codigo),
  nro_documento      VARCHAR(20),
  nit                VARCHAR(20),
  celular            VARCHAR(20),
  email              CITEXT,
  created_at         TIMESTAMPTZ  NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ,
  deleted_at         TIMESTAMPTZ
);
CREATE INDEX ix_contacto_cliente ON contacto (tenant_id, cliente_id);

-- Antes: coudclientedir (UBICACION VARCHAR(40), AUDIO VARCHAR(40))
-- Direcciones del remitente (cliente) o de sus destinatarios (contacto)
CREATE TABLE direccion (
  id                 UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          UUID         NOT NULL REFERENCES tenant(id),
  cliente_id         UUID         REFERENCES cliente(id),
  cliente_usuario_id UUID         REFERENCES cliente_usuario(id),
  contacto_id        UUID         REFERENCES contacto(id),
  alias              VARCHAR(60),                      -- 'Oficina central', 'Casa'
  ciudad_id          UUID         NOT NULL REFERENCES ciudad(id),
  calle              VARCHAR(200) NOT NULL,
  numero             VARCHAR(20),
  piso_depto         VARCHAR(40),
  zona_barrio        VARCHAR(80),
  referencia         TEXT,                             -- 'puerta verde, frente a la farmacia'
  punto              geography(Point, 4326) NOT NULL,  -- obligatorio: elegido en el mapa
  zona_reparto_id    UUID         REFERENCES zona_reparto(id),
  audio_url          TEXT,                             -- nota de voz con indicaciones
  foto_url           TEXT,                             -- foto de la fachada
  celular            VARCHAR(20),
  email              CITEXT,
  predeterminada     BOOLEAN      NOT NULL DEFAULT false,
  sirve_recojo       BOOLEAN      NOT NULL DEFAULT true,   -- se puede usar como dirección de recojo
  contacto_sitio     VARCHAR(150),                         -- quien entrega o recibe en esa dirección
  celular_sitio      VARCHAR(20),
  created_at         TIMESTAMPTZ  NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ,
  deleted_at         TIMESTAMPTZ,
  CHECK (num_nonnulls(cliente_id, contacto_id) = 1)  -- pertenece a un cliente o a un contacto
);
CREATE INDEX ix_direccion_punto ON direccion USING gist (punto);
-- Una sola dirección predeterminada por cliente (o por usuario dependiente) y por destinatario
CREATE UNIQUE INDEX ux_direccion_pred_cliente ON direccion
  (cliente_id, coalesce(cliente_usuario_id, '00000000-0000-0000-0000-000000000000'::uuid))
  WHERE predeterminada AND cliente_id IS NOT NULL AND deleted_at IS NULL;
CREATE UNIQUE INDEX ux_direccion_pred_contacto ON direccion (contacto_id)
  WHERE predeterminada AND contacto_id IS NOT NULL AND deleted_at IS NULL;

-- Horario habitual en que una dirección de destino puede recibir
-- (lo indica el cliente; por ejemplo: "la tienda recibe lun-vie de 09:00 a 12:00")
CREATE TABLE ventana_entrega (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  direccion_id  UUID         NOT NULL REFERENCES direccion(id) ON DELETE CASCADE,
  dias_semana   SMALLINT[]   NOT NULL CHECK (dias_semana <@ ARRAY[1,2,3,4,5,6,7]::smallint[]),
  hora_desde    TIME         NOT NULL,
  hora_hasta    TIME         NOT NULL,
  activa        BOOLEAN      NOT NULL DEFAULT true,
  CHECK (hora_hasta >= hora_desde + interval '1 hour')
);
CREATE INDEX ix_ventana_entrega_dir ON ventana_entrega (direccion_id);

-- =====================================================================
-- 6. CATÁLOGOS DEL ENVÍO
-- =====================================================================

-- Antes: couttipocarga (solo PK, sin descripción)
CREATE TABLE tipo_carga (
  codigo              VARCHAR(10)  PRIMARY KEY,       -- DOC, PAQ, CARGA, PERECIBLE, VALOR, AVI, HUM
  descripcion         VARCHAR(80)  NOT NULL,
  restringida         BOOLEAN      NOT NULL DEFAULT false,  -- requiere aprobación
  prohibida_aerea     BOOLEAN      NOT NULL DEFAULT false,  -- solo por tierra
  prohibida_total     BOOLEAN      NOT NULL DEFAULT false   -- no se transporta (inflamables, explosivos)
);

-- Antes: couttipoembalaje (solo PK)
CREATE TABLE tipo_embalaje (
  codigo               VARCHAR(10)   PRIMARY KEY,     -- SOBRE, CAJA, BOLSA, PALLET, TUBO
  descripcion          VARCHAR(80)   NOT NULL,
  requiere_dimensiones BOOLEAN       NOT NULL DEFAULT true,  -- false en SOBRE: no se piden medidas
  peso_maximo_kg       NUMERIC(10,2)                        -- tope del embalaje (sobre: 1 kg)
);

-- Tipo de envío de cada pieza y su modo de transporte. Todas las piezas de una
-- guía deben viajar por el mismo modo: un sobre (aéreo) puede ir con una caja
-- aérea, pero no con una caja terrestre. Catálogo ampliable.
CREATE TABLE tipo_envio (
  codigo               VARCHAR(16)   PRIMARY KEY,     -- SOBRE, CAJA_AEREA, CAJA_TERRESTRE
  descripcion          VARCHAR(60)   NOT NULL,
  modo_transporte      VARCHAR(10)   NOT NULL CHECK (modo_transporte IN ('AEREO','TERRESTRE')),
  requiere_dimensiones BOOLEAN       NOT NULL DEFAULT true,
  peso_maximo_kg       NUMERIC(10,2),
  activo               BOOLEAN       NOT NULL DEFAULT true
);

-- Naturaleza del contenido de cada pieza. Define por qué modo puede viajar, qué
-- embalaje exige y qué tasa de seguro aplica. Valores por defecto globales; cada
-- empresa los ajusta en categoria_contenido_tenant.
CREATE TABLE categoria_contenido (
  codigo                     VARCHAR(12)  PRIMARY KEY,   -- NORMAL, COMESTIBLE, REFRIGERADO, ELECTRONICO,
                                                         -- PELIGROSO, PESADO, FRAGIL, ANIMAL_VIVO
  descripcion                VARCHAR(60)  NOT NULL,
  admite_aereo               BOOLEAN      NOT NULL,
  admite_terrestre           BOOLEAN      NOT NULL,
  aceptada_por_defecto       BOOLEAN      NOT NULL DEFAULT true,
  requiere_embalaje_especial BOOLEAN      NOT NULL DEFAULT false,
  requiere_declaracion       BOOLEAN      NOT NULL DEFAULT false,
  foto_obligatoria_recojo    BOOLEAN      NOT NULL DEFAULT false,
  categoria_seguro           VARCHAR(12)  NOT NULL DEFAULT 'GENERAL' CHECK (categoria_seguro IN ('GENERAL','ELECTRONICO','FRAGIL')),
  peso_minimo_kg             NUMERIC(10,2),              -- PESADO: desde este peso por pieza
  plazo_max_horas            SMALLINT,                   -- REFRIGERADO: por tierra solo en servicios de hasta N horas
  largo_max_aereo_cm         NUMERIC(8,1),               -- FRAGIL: más largo que esto solo por tierra
  custodia_max_dias          SMALLINT,                   -- días máximos en custodia (0 = no se guarda)
  etiqueta                   VARCHAR(16),                -- marca impresa en el sticker
  orden                      SMALLINT     NOT NULL DEFAULT 0
);

-- Antes: coutservicios.
-- El seguro es OPCIONAL: el cliente decide asegurar el envío en los servicios
-- que lo admiten (admite_seguro). Las tasas están en tarifa_seguro por categoría.
CREATE TABLE servicio (
  id                    UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id             UUID          NOT NULL REFERENCES tenant(id),
  codigo                VARCHAR(10)   NOT NULL,       -- EXP, STD, SDY, VAL, CARGA
  nombre                VARCHAR(80)   NOT NULL,
  ambito                VARCHAR(10)   NOT NULL CHECK (ambito IN ('LOCAL','NACIONAL','AEREO')),
  tipo_carga            VARCHAR(10)   REFERENCES tipo_carga(codigo),
  horas_compromiso      SMALLINT,                     -- tiempo de entrega comprometido
  factor_volumetrico    NUMERIC(8,2)  NOT NULL DEFAULT 5000,
  admite_seguro         BOOLEAN       NOT NULL DEFAULT true,   -- el cliente puede asegurar el envío
  -- Reglas operativas del servicio
  exige_foto_recojo     BOOLEAN       NOT NULL DEFAULT false,
  exige_doc_entrega     BOOLEAN       NOT NULL DEFAULT false,  -- entrega solo con CI
  -- Autogestión del destinatario (WhatsApp)
  permite_cambio_fecha  BOOLEAN       NOT NULL DEFAULT true,
  permite_cambio_lugar  BOOLEAN       NOT NULL DEFAULT true,
  permite_autorizado    BOOLEAN       NOT NULL DEFAULT true,
  cambio_lugar_requiere_aprobacion BOOLEAN NOT NULL DEFAULT false,
  max_dias_reprogramar  SMALLINT      NOT NULL DEFAULT 5,
  permite_ventana_entrega BOOLEAN     NOT NULL DEFAULT true,   -- el remitente puede fijar horario de entrega
  visible_cliente       BOOLEAN       NOT NULL DEFAULT true,   -- antes PUBLICO
  activo                BOOLEAN       NOT NULL DEFAULT true,
  created_at            TIMESTAMPTZ   NOT NULL DEFAULT now(),
  updated_at            TIMESTAMPTZ,
  UNIQUE (tenant_id, codigo)
);

-- Tasas del seguro opcional por categoría de contenido
CREATE TABLE tarifa_seguro (
  id                   UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id            UUID          NOT NULL REFERENCES tenant(id),
  categoria            VARCHAR(12)   NOT NULL CHECK (categoria IN ('ELECTRONICO','FRAGIL','GENERAL')),
  tasa                 NUMERIC(6,4)  NOT NULL,         -- 0.0150 = 1,5 % del valor asegurado
  prima_minima         NUMERIC(12,2) NOT NULL DEFAULT 0,
  valor_max_asegurable NUMERIC(12,2),
  aseguradora          VARCHAR(120),
  activa               BOOLEAN       NOT NULL DEFAULT true,
  UNIQUE (tenant_id, categoria)
);

-- Antes: coutestadotrack + coutestadoguia (dos catálogos para lo mismo)
CREATE TABLE estado_tracking (
  codigo          CHAR(3)      PRIMARY KEY,
  nombre_interno  VARCHAR(60)  NOT NULL,
  nombre_publico  VARCHAR(40)  NOT NULL,
  visible_publico BOOLEAN      NOT NULL DEFAULT true,
  orden           SMALLINT     NOT NULL,
  es_final        BOOLEAN      NOT NULL DEFAULT false
);

-- Cada empresa puede ocultar o renombrar estados para su cliente
CREATE TABLE estado_tracking_tenant (
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  estado          CHAR(3)      NOT NULL REFERENCES estado_tracking(codigo),
  nombre_publico  VARCHAR(40),
  visible_publico BOOLEAN,
  PRIMARY KEY (tenant_id, estado)
);

CREATE TABLE motivo_no_entrega (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         REFERENCES tenant(id),   -- NULL = motivo global
  codigo        VARCHAR(10)  NOT NULL,
  descripcion   VARCHAR(120) NOT NULL,
  reprogramable BOOLEAN      NOT NULL DEFAULT true,
  UNIQUE NULLS NOT DISTINCT (tenant_id, codigo)
);

-- =====================================================================
-- 7. TARIFAS
--    Antes: couttarifario + coutdettarifario (FLOAT, columna NORMAL ambigua)
-- =====================================================================

CREATE TABLE tarifario (
  id               UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        UUID         NOT NULL REFERENCES tenant(id),
  nombre           VARCHAR(80)  NOT NULL,
  servicio_id      UUID         NOT NULL REFERENCES servicio(id),
  tipo_cliente_id  UUID         REFERENCES tipo_cliente(id),   -- NULL = general
  metodo           VARCHAR(10)  NOT NULL CHECK (metodo IN ('MATRIZ','DISTANCIA')),
  moneda           CHAR(3)      NOT NULL DEFAULT 'BOB',
  vigente_desde    DATE         NOT NULL DEFAULT current_date,
  vigente_hasta    DATE,
  activo           BOOLEAN      NOT NULL DEFAULT true,
  created_at       TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by       UUID,
  updated_at       TIMESTAMPTZ
);

ALTER TABLE cliente
  ADD CONSTRAINT fk_cliente_tarifario FOREIGN KEY (tarifario_id) REFERENCES tarifario(id);

-- Envíos interdepartamentales o aéreos: matriz origen-destino por rango de peso
CREATE TABLE tarifa_rango (
  id                   UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id            UUID          NOT NULL REFERENCES tenant(id),
  tarifario_id         UUID          NOT NULL REFERENCES tarifario(id) ON DELETE CASCADE,
  ciudad_origen_id     UUID          NOT NULL REFERENCES ciudad(id),
  ciudad_destino_id    UUID          NOT NULL REFERENCES ciudad(id),
  peso_desde           NUMERIC(10,2) NOT NULL DEFAULT 0,
  peso_hasta           NUMERIC(10,2),                -- NULL = sin tope
  importe_base         NUMERIC(12,2) NOT NULL,
  importe_kg_adicional NUMERIC(12,2) NOT NULL DEFAULT 0,
  CHECK (peso_hasta IS NULL OR peso_hasta > peso_desde)
);
CREATE INDEX ix_tarifa_rango_busqueda
  ON tarifa_rango (tarifario_id, ciudad_origen_id, ciudad_destino_id, peso_desde);

-- Envíos urbanos: por distancia real por calles
CREATE TABLE tarifa_distancia (
  id            UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID          NOT NULL REFERENCES tenant(id),
  tarifario_id  UUID          NOT NULL REFERENCES tarifario(id) ON DELETE CASCADE,
  km_desde      NUMERIC(8,2)  NOT NULL DEFAULT 0,
  km_hasta      NUMERIC(8,2),
  importe_base  NUMERIC(12,2) NOT NULL,
  importe_km    NUMERIC(12,2) NOT NULL DEFAULT 0,
  importe_kg    NUMERIC(12,2) NOT NULL DEFAULT 0,    -- por kg sobre el peso mínimo
  peso_minimo   NUMERIC(10,2) NOT NULL DEFAULT 1
);

CREATE TABLE recargo (
  id            UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID          NOT NULL REFERENCES tenant(id),
  codigo        VARCHAR(12)   NOT NULL,              -- COD, ZEXT, FINDE, EMBAL
  nombre        VARCHAR(80)   NOT NULL,
  tipo          VARCHAR(10)   NOT NULL CHECK (tipo IN ('PORCENTAJE','MONTO')),
  valor         NUMERIC(12,4) NOT NULL,
  minimo        NUMERIC(12,2) NOT NULL DEFAULT 0,
  condicion     JSONB,                               -- {"largo_cm_mayor":120} {"zona_extendida":true} {"dia_semana":[6]}
  usa_vigencias BOOLEAN       NOT NULL DEFAULT false, -- true: el valor sale de recargo_vigencia (combustible)
  activo        BOOLEAN       NOT NULL DEFAULT true,
  UNIQUE (tenant_id, codigo)
);

-- Ajustes de cada empresa sobre las categorías de contenido (NULL = valor global)
CREATE TABLE categoria_contenido_tenant (
  tenant_id          UUID          NOT NULL REFERENCES tenant(id),
  categoria          VARCHAR(12)   NOT NULL REFERENCES categoria_contenido(codigo),
  aceptada           BOOLEAN,
  admite_aereo       BOOLEAN,
  admite_terrestre   BOOLEAN,
  peso_minimo_kg     NUMERIC(10,2),
  plazo_max_horas    SMALLINT,
  largo_max_aereo_cm NUMERIC(8,1),
  custodia_max_dias  SMALLINT,
  recargo_id         UUID          REFERENCES recargo(id),     -- recargo por manejo de la categoría
  notas              TEXT,
  PRIMARY KEY (tenant_id, categoria)
);
-- =====================================================================
-- 8. ENVÍOS: GUÍA Y PIEZAS
--    Antes: coumguia + coudguia + coudguiapaquete + coudguiaseguro
--    Errores corregidos: GUIANUMOPE sin autoincremento, dos FK sobre la
--    misma columna COUCODSUC, ORIGEN/DESTINO como texto libre, peso solo
--    en la guía, montos FLOAT, número de guía sin unicidad por empresa.
-- =====================================================================

-- Rangos de numeración por sucursal o dispositivo (permite numerar offline)
CREATE TABLE rango_numeracion (
  id             UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      UUID         NOT NULL REFERENCES tenant(id),
  tipo           VARCHAR(10)  NOT NULL DEFAULT 'GUIA' CHECK (tipo IN ('GUIA','AWB','CONTENEDOR','MANIFIESTO')),
  sucursal_id    UUID         REFERENCES sucursal(id),
  dispositivo_id UUID         REFERENCES dispositivo(id),
  desde          BIGINT       NOT NULL,
  hasta          BIGINT       NOT NULL,
  siguiente      BIGINT       NOT NULL,
  talonario      BOOLEAN      NOT NULL DEFAULT false,   -- guías prenumeradas impresas en papel
  impreso_en     TIMESTAMPTZ,
  entregado_a    VARCHAR(120),                          -- responsable del talonario en la sucursal
  activo         BOOLEAN      NOT NULL DEFAULT true,
  created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
  CHECK (hasta >= desde AND siguiente BETWEEN desde AND hasta + 1),
  EXCLUDE USING gist (tenant_id WITH =, tipo WITH =, int8range(desde, hasta, '[]') WITH &&)   -- rangos sin superposición
);

-- Siguiente número automático de guía: nunca cae dentro de un talonario impreso
CREATE OR REPLACE FUNCTION fn_siguiente_numero_guia(p_tenant uuid) RETURNS bigint
LANGUAGE plpgsql AS $$
DECLARE v_num bigint; v_hasta bigint;
BEGIN
  PERFORM pg_advisory_xact_lock(hashtext(p_tenant::text || ':numero_guia'));
  SELECT coalesce(max(g.numero), 0) + 1 INTO v_num
  FROM guia g
  WHERE g.tenant_id = p_tenant AND g.tipo = 'COURRIER'
    AND NOT EXISTS (SELECT 1 FROM rango_numeracion r
                    WHERE r.tenant_id = p_tenant AND r.tipo = 'GUIA' AND r.talonario
                      AND g.numero BETWEEN r.desde AND r.hasta);
  LOOP
    SELECT r.hasta INTO v_hasta FROM rango_numeracion r
    WHERE r.tenant_id = p_tenant AND r.tipo = 'GUIA' AND r.talonario AND v_num BETWEEN r.desde AND r.hasta;
    EXIT WHEN v_hasta IS NULL;
    v_num := v_hasta + 1;
  END LOOP;
  RETURN v_num;
END $$;

CREATE TABLE guia (
  id                   UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id            UUID          NOT NULL REFERENCES tenant(id),
  numero               BIGINT        NOT NULL,
  digito_verif         SMALLINT      NOT NULL,
  tipo                 VARCHAR(10)   NOT NULL DEFAULT 'COURRIER' CHECK (tipo IN ('COURRIER','AWB','CASILLERO')),
  canal                VARCHAR(16)   NOT NULL DEFAULT 'WEB'
                       CHECK (canal IN ('WEB','APP','MENSAJERO','CALLCENTER','MOSTRADOR','MOSTRADOR_MOVIL','TALONARIO',
                                        'IMPORTACION','REGULARIZACION','WAREHOUSE','INTERLINEA','API')),
  estado               CHAR(3)       NOT NULL DEFAULT 'PRE' REFERENCES estado_tracking(codigo),
  -- Partes
  cliente_id           UUID          NOT NULL REFERENCES cliente(id),
  cliente_usuario_id   UUID          REFERENCES cliente_usuario(id),
  direccion_recojo_id  UUID          REFERENCES direccion(id),
  contacto_destino_id  UUID          REFERENCES contacto(id),
  direccion_entrega_id UUID          REFERENCES direccion(id),
  remitente            JSONB         NOT NULL,      -- copia al momento del envío: nombre, doc, celular, dirección, punto
  destinatario         JSONB         NOT NULL,      -- copia al momento del envío
  punto_entrega        geography(Point, 4326),
  zona_entrega_id      UUID          REFERENCES zona_reparto(id),
  -- Ruta
  servicio_id          UUID          NOT NULL REFERENCES servicio(id),
  sucursal_origen_id   UUID          NOT NULL REFERENCES sucursal(id),
  sucursal_destino_id  UUID          NOT NULL REFERENCES sucursal(id),
  ciudad_origen_id     UUID          NOT NULL REFERENCES ciudad(id),
  ciudad_destino_id    UUID          NOT NULL REFERENCES ciudad(id),
  distancia_km         NUMERIC(8,2),
  -- Contenido
  descripcion          TEXT,
  tipo_carga           VARCHAR(10)   REFERENCES tipo_carga(codigo),
  modo_transporte      VARCHAR(10)   CHECK (modo_transporte IN ('AEREO','TERRESTRE')),  -- lo fijan sus piezas
  guia_origen_id       UUID          REFERENCES guia(id),      -- si nació de dividir otra guía
  total_piezas         SMALLINT      NOT NULL CHECK (total_piezas > 0),
  peso_real_kg         NUMERIC(10,2),
  peso_volumetrico_kg  NUMERIC(10,2),
  peso_tarifable_kg    NUMERIC(10,2),
  -- Importes
  modalidad_pago       VARCHAR(10)   NOT NULL
                       CHECK (modalidad_pago IN ('PREPAGO','COLLECT','COD','CREDITO')),
  importe_flete        NUMERIC(12,2) NOT NULL DEFAULT 0,
  importe_recargos     NUMERIC(12,2) NOT NULL DEFAULT 0,
  asegurado            BOOLEAN       NOT NULL DEFAULT false,  -- el cliente eligió asegurar
  importe_seguro       NUMERIC(12,2) NOT NULL DEFAULT 0,   -- prima; solo si asegurado
  importe_total        NUMERIC(12,2) NOT NULL DEFAULT 0,
  valor_declarado      NUMERIC(12,2) NOT NULL DEFAULT 0,
  monto_cod            NUMERIC(12,2) NOT NULL DEFAULT 0,   -- valor de la mercancía a cobrar al destinatario
  tarifa_confirmada    BOOLEAN       NOT NULL DEFAULT false, -- el mensajero validó peso y medidas
  -- Red y última milla
  codigo_ruteo         VARCHAR(20),                     -- VVI·CBB·Z07 impreso en la etiqueta
  ventana_solicitada_desde TIMESTAMPTZ,                 -- horario de entrega pedido por el remitente
  ventana_solicitada_hasta TIMESTAMPTZ,
  ventana_desde        TIMESTAMPTZ,                     -- ventana estimada que se avisa al destinatario
  ventana_hasta        TIMESTAMPTZ,
  permite_cambios_destinatario BOOLEAN NOT NULL DEFAULT true,
  sucursal_retiro_id   UUID          REFERENCES sucursal(id),  -- si el destinatario retira en sucursal
  -- Devoluciones iniciadas por el cliente
  guia_original_id     UUID          REFERENCES guia(id),
  es_retorno           BOOLEAN       NOT NULL DEFAULT false,
  -- Seguimiento
  fecha_estimada       DATE,
  intentos_entrega     SMALLINT      NOT NULL DEFAULT 0,
  entregada_en         TIMESTAMPTZ,
  anulada_motivo       TEXT,
  -- Carga aérea (tipo AWB)
  awb_prefijo          CHAR(3),
  -- Auditoría
  created_at           TIMESTAMPTZ   NOT NULL DEFAULT now(),
  created_by           UUID,
  updated_at           TIMESTAMPTZ,
  deleted_at           TIMESTAMPTZ,
  UNIQUE (tenant_id, tipo, numero),
  CHECK (importe_total >= 0 AND valor_declarado >= 0 AND monto_cod >= 0),
  CHECK (modalidad_pago <> 'COD' OR monto_cod > 0),
  CHECK (tipo <> 'AWB' OR awb_prefijo IS NOT NULL),
  CHECK (NOT es_retorno OR guia_original_id IS NOT NULL),
  CHECK (ventana_solicitada_desde IS NULL OR
         ventana_solicitada_hasta >= ventana_solicitada_desde + interval '1 hour')
);
CREATE INDEX ix_guia_cliente  ON guia (tenant_id, cliente_id, created_at DESC);

-- Un número de talonario solo lo usa la sucursal a la que se entregó el talonario
CREATE OR REPLACE FUNCTION fn_guia_valida_talonario() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE r record;
BEGIN
  IF NEW.tipo <> 'COURRIER' THEN RETURN NEW; END IF;
  SELECT * INTO r FROM rango_numeracion
  WHERE tenant_id = NEW.tenant_id AND tipo = 'GUIA' AND talonario AND NEW.numero BETWEEN desde AND hasta;
  IF r.id IS NOT NULL THEN
    IF r.sucursal_id IS NOT NULL AND r.sucursal_id <> NEW.sucursal_origen_id THEN
      RAISE EXCEPTION 'La guía % pertenece al talonario de otra sucursal', NEW.numero;
    END IF;
    IF NOT r.activo THEN
      RAISE EXCEPTION 'El talonario de la guía % está anulado', NEW.numero;
    END IF;
  ELSIF NEW.canal = 'TALONARIO' THEN
    RAISE EXCEPTION 'La guía % no pertenece a ningún talonario entregado', NEW.numero;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_guia_valida_talonario BEFORE INSERT ON guia FOR EACH ROW EXECUTE FUNCTION fn_guia_valida_talonario();
CREATE INDEX ix_guia_estado   ON guia (tenant_id, estado);
CREATE INDEX ix_guia_destino  ON guia (tenant_id, sucursal_destino_id, estado);
CREATE INDEX ix_guia_punto    ON guia USING gist (punto_entrega);

-- Seguro opcional: solo en servicios que lo admiten; si se asegura, exige valor
-- y la guía se maneja como envío valioso (foto en recojo, entrega solo con CI)
CREATE OR REPLACE FUNCTION fn_guia_valida_seguro() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_admite boolean;
BEGIN
  SELECT admite_seguro INTO v_admite FROM servicio WHERE id = NEW.servicio_id;
  IF NEW.asegurado AND NOT v_admite THEN
    RAISE EXCEPTION 'El servicio de la guía % no admite seguro', NEW.numero;
  END IF;
  IF NOT NEW.asegurado AND NEW.importe_seguro <> 0 THEN
    RAISE EXCEPTION 'La guía % no está asegurada; importe_seguro debe ser 0', NEW.numero;
  END IF;
  IF NEW.asegurado AND NEW.valor_declarado <= 0 THEN
    RAISE EXCEPTION 'Un envío asegurado exige valor declarado (guía %)', NEW.numero;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_guia_valida_seguro BEFORE INSERT OR UPDATE OF servicio_id, asegurado, importe_seguro, valor_declarado
  ON guia FOR EACH ROW EXECUTE FUNCTION fn_guia_valida_seguro();

-- Antes: coudguiapaquete (BARCODE sin unicidad, sin peso ni medidas)
-- La pieza es la unidad de control: código EMP-GUIA-PIEZA/TOTAL
CREATE TABLE pieza (
  id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  guia_id         UUID          NOT NULL REFERENCES guia(id) ON DELETE CASCADE,
  nro_pieza       SMALLINT      NOT NULL CHECK (nro_pieza > 0),
  codigo          VARCHAR(30)   NOT NULL,            -- SCB-00012345-3/10
  tipo_embalaje   VARCHAR(10)   REFERENCES tipo_embalaje(codigo),
  tipo_envio      VARCHAR(16)   REFERENCES tipo_envio(codigo),   -- SOBRE, CAJA_AEREA, CAJA_TERRESTRE
  categoria       VARCHAR(12)   NOT NULL DEFAULT 'NORMAL' REFERENCES categoria_contenido(codigo),
  tipo_carga      VARCHAR(10)   REFERENCES tipo_carga(codigo),   -- artículo restringido (p. ej. baterías sueltas)
  descripcion     VARCHAR(200),
  peso_kg         NUMERIC(10,2) CHECK (peso_kg >= 0),
  largo_cm        NUMERIC(8,1)  CHECK (largo_cm >= 0),
  ancho_cm        NUMERIC(8,1)  CHECK (ancho_cm >= 0),
  alto_cm         NUMERIC(8,1)  CHECK (alto_cm >= 0),
  estado          CHAR(3)       NOT NULL DEFAULT 'PRE' REFERENCES estado_tracking(codigo),
  contenedor_id   UUID,                              -- FK al final (tabla contenedor)
  ubicacion_id    UUID,                              -- FK al final (ubicacion_almacen)
  etiqueta_impresa BOOLEAN      NOT NULL DEFAULT false,
  -- PENDIENTE: sin sticker · IMPRESA: sticker del sistema · PRENUMERADA: sticker del kit
  -- MANUAL: número escrito a mano (debe regularizarse antes de consolidar)
  etiqueta_estado  VARCHAR(12)  NOT NULL DEFAULT 'PENDIENTE'
                   CHECK (etiqueta_estado IN ('PENDIENTE','IMPRESA','PRENUMERADA','MANUAL','ROTULO')),   -- ROTULO: modo simplificado
  etiqueta_codigo  VARCHAR(20),                       -- código del sticker prenumerado, si se usó
  created_at      TIMESTAMPTZ   NOT NULL DEFAULT now(),
  updated_at      TIMESTAMPTZ,
  UNIQUE (tenant_id, codigo),
  UNIQUE (guia_id, nro_pieza)
);
CREATE INDEX ix_pieza_contenedor ON pieza (contenedor_id);

-- Sobre: sin medidas y con peso tope. Otros embalajes: medidas obligatorias
-- una vez que el mensajero o el mostrador confirman la tarifa.
CREATE OR REPLACE FUNCTION fn_pieza_valida_embalaje() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE e record; v_conf boolean;
BEGIN
  IF NEW.tipo_embalaje IS NULL THEN RETURN NEW; END IF;
  SELECT * INTO e FROM tipo_embalaje WHERE codigo = NEW.tipo_embalaje;
  IF NOT e.requiere_dimensiones THEN
    NEW.largo_cm := NULL; NEW.ancho_cm := NULL; NEW.alto_cm := NULL;   -- se ignoran
  ELSE
    SELECT tarifa_confirmada INTO v_conf FROM guia WHERE id = NEW.guia_id;
    IF v_conf AND (NEW.largo_cm IS NULL OR NEW.ancho_cm IS NULL OR NEW.alto_cm IS NULL OR NEW.peso_kg IS NULL) THEN
      RAISE EXCEPTION 'La pieza % (%) necesita peso y medidas', NEW.codigo, e.descripcion;
    END IF;
  END IF;
  IF e.peso_maximo_kg IS NOT NULL AND NEW.peso_kg > e.peso_maximo_kg THEN
    RAISE EXCEPTION 'Un % admite hasta % kg; elige otro embalaje', lower(e.descripcion), e.peso_maximo_kg;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_pieza_valida_embalaje BEFORE INSERT OR UPDATE ON pieza
  FOR EACH ROW EXECUTE FUNCTION fn_pieza_valida_embalaje();

-- Reglas de transporte de cada pieza:
--  * una guía no mezcla modos (aéreo y terrestre);
--  * la categoría de contenido decide si puede ir por avión o por tierra
--    (peligroso y pesado solo por tierra; frágil sobredimensionado solo por
--    tierra; refrigerado por tierra solo en servicios rápidos; animales vivos y
--    artículos prohibidos no se aceptan);
--  * un sobre solo lleva contenido normal (documentos);
--  * una pieza desde el peso mínimo de PESADO pasa a esa categoría.
CREATE OR REPLACE FUNCTION fn_pieza_valida_modo() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_modo text; v_otro text; tc record; c record; ct record;
        v_umbral numeric; v_largo numeric; v_horas int; v_horas_serv int;
        v_solo_tierra boolean := false; v_articulo text;
BEGIN
  IF NEW.tipo_carga IS NOT NULL THEN
    SELECT * INTO tc FROM tipo_carga WHERE codigo = NEW.tipo_carga;
    IF tc.prohibida_total THEN
      RAISE EXCEPTION 'No transportamos %', lower(tc.descripcion);
    END IF;
    v_solo_tierra := tc.prohibida_aerea;
    v_articulo := lower(tc.descripcion);
    IF tc.prohibida_aerea AND NEW.categoria IN ('NORMAL','ELECTRONICO') THEN
      NEW.categoria := 'PELIGROSO';                  -- baterías sueltas, aerosoles...
    END IF;
  END IF;

  SELECT coalesce(ct2.peso_minimo_kg, c2.peso_minimo_kg) INTO v_umbral
  FROM categoria_contenido c2
  LEFT JOIN categoria_contenido_tenant ct2 ON ct2.categoria = c2.codigo AND ct2.tenant_id = NEW.tenant_id
  WHERE c2.codigo = 'PESADO';
  IF NEW.categoria = 'NORMAL' AND v_umbral IS NOT NULL AND NEW.peso_kg >= v_umbral THEN
    NEW.categoria := 'PESADO';
  END IF;

  SELECT * INTO c  FROM categoria_contenido WHERE codigo = NEW.categoria;
  SELECT * INTO ct FROM categoria_contenido_tenant WHERE tenant_id = NEW.tenant_id AND categoria = NEW.categoria;
  IF NOT coalesce(ct.aceptada, c.aceptada_por_defecto) THEN
    RAISE EXCEPTION 'La empresa no acepta envíos de la categoría %', lower(c.descripcion);
  END IF;

  IF NEW.tipo_envio IS NULL THEN RETURN NEW; END IF;
  SELECT modo_transporte INTO v_modo FROM tipo_envio WHERE codigo = NEW.tipo_envio;

  IF v_modo = 'AEREO' AND v_solo_tierra THEN
    RAISE EXCEPTION 'La pieza % contiene % y solo puede viajar por tierra', NEW.codigo, v_articulo;
  END IF;
  IF NEW.tipo_envio = 'SOBRE' AND NEW.categoria <> 'NORMAL' THEN
    RAISE EXCEPTION 'Un sobre solo lleva documentos; la pieza % es de categoría %', NEW.codigo, lower(c.descripcion);
  END IF;
  IF v_modo = 'AEREO' AND NOT coalesce(ct.admite_aereo, c.admite_aereo) THEN
    RAISE EXCEPTION 'La pieza % es de categoría % y solo puede viajar por tierra', NEW.codigo, lower(c.descripcion);
  END IF;
  IF v_modo = 'TERRESTRE' AND NOT coalesce(ct.admite_terrestre, c.admite_terrestre) THEN
    RAISE EXCEPTION 'La pieza % es de categoría % y no puede viajar por tierra', NEW.codigo, lower(c.descripcion);
  END IF;

  v_largo := coalesce(ct.largo_max_aereo_cm, c.largo_max_aereo_cm);
  IF v_modo = 'AEREO' AND v_largo IS NOT NULL AND greatest(NEW.largo_cm, NEW.ancho_cm, NEW.alto_cm) > v_largo THEN
    RAISE EXCEPTION 'La pieza % es de categoría % y mide más de % cm: solo puede viajar por tierra', NEW.codigo, lower(c.descripcion), round(v_largo);
  END IF;

  v_horas := coalesce(ct.plazo_max_horas, c.plazo_max_horas);
  IF v_modo = 'TERRESTRE' AND v_horas IS NOT NULL THEN
    SELECT s.horas_compromiso INTO v_horas_serv FROM guia g JOIN servicio s ON s.id = g.servicio_id WHERE g.id = NEW.guia_id;
    IF v_horas_serv IS NULL OR v_horas_serv > v_horas THEN
      RAISE EXCEPTION 'Un envío de categoría % por tierra exige un servicio de hasta % horas', lower(c.descripcion), v_horas;
    END IF;
  END IF;

  SELECT te.modo_transporte INTO v_otro
  FROM pieza p JOIN tipo_envio te ON te.codigo = p.tipo_envio
  WHERE p.guia_id = NEW.guia_id AND p.id <> NEW.id AND te.modo_transporte <> v_modo
  LIMIT 1;
  IF v_otro IS NOT NULL THEN
    RAISE EXCEPTION 'La guía no puede mezclar envíos % y %; divídela en dos guías', lower(v_modo), lower(v_otro);
  END IF;
  UPDATE guia SET modo_transporte = v_modo WHERE id = NEW.guia_id AND modo_transporte IS DISTINCT FROM v_modo;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_pieza_valida_modo BEFORE INSERT OR UPDATE OF tipo_envio, tipo_carga, categoria, peso_kg, largo_cm, ancho_cm, alto_cm, guia_id
  ON pieza FOR EACH ROW EXECUTE FUNCTION fn_pieza_valida_modo();

-- Desglose del precio de la guía (flete, recargos, seguro)
CREATE TABLE guia_cargo (
  id            UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID          NOT NULL REFERENCES tenant(id),
  guia_id       UUID          NOT NULL REFERENCES guia(id) ON DELETE CASCADE,
  concepto      VARCHAR(12)   NOT NULL,              -- FLETE, SEGURO, COD, ZEXT...
  descripcion   VARCHAR(120),
  base_calculo  NUMERIC(12,2),
  importe       NUMERIC(12,2) NOT NULL
);

-- Antes: coudguiaseguro. Una fila por guía asegurada.
--  ELECTRONICO (celulares, laptops...): detalle por artículo en guia_seguro_item
--  FRAGIL / GENERAL: valor declarado y prima
CREATE TABLE guia_seguro (
  guia_id          UUID          PRIMARY KEY REFERENCES guia(id) ON DELETE CASCADE,
  tenant_id        UUID          NOT NULL REFERENCES tenant(id),
  categoria        VARCHAR(12)   NOT NULL CHECK (categoria IN ('ELECTRONICO','FRAGIL','GENERAL')),
  aseguradora      VARCHAR(120),
  nro_certificado  VARCHAR(40),
  valor_asegurado  NUMERIC(12,2) NOT NULL CHECK (valor_asegurado > 0),
  tasa             NUMERIC(6,4)  NOT NULL,
  prima            NUMERIC(12,2) NOT NULL,
  contenido        TEXT          NOT NULL,           -- declaración del contenido
  created_at       TIMESTAMPTZ   NOT NULL DEFAULT now()
);

CREATE TABLE guia_seguro_item (
  id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  guia_id         UUID          NOT NULL REFERENCES guia_seguro(guia_id) ON DELETE CASCADE,
  articulo        VARCHAR(40)   NOT NULL,            -- Celular, Laptop, Tablet, Consola...
  marca           VARCHAR(60),
  modelo          VARCHAR(80)   NOT NULL,
  serie_imei      VARCHAR(60)   NOT NULL,
  estado          VARCHAR(16)   NOT NULL CHECK (estado IN ('NUEVO','USADO','REACONDICIONADO')),
  cantidad        SMALLINT      NOT NULL DEFAULT 1 CHECK (cantidad > 0),
  valor_unitario  NUMERIC(12,2) NOT NULL CHECK (valor_unitario > 0),
  valor_total     NUMERIC(12,2) GENERATED ALWAYS AS (cantidad * valor_unitario) STORED
);

-- Al cerrar la transacción: un seguro ELECTRONICO debe tener artículos y su
-- suma debe ser igual al valor asegurado
CREATE OR REPLACE FUNCTION fn_valida_seguro_electronico() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE s record; v_total numeric; v_guia uuid;
BEGIN
  v_guia := CASE TG_TABLE_NAME WHEN 'guia_seguro' THEN NEW.guia_id ELSE coalesce(NEW.guia_id, OLD.guia_id) END;
  SELECT * INTO s FROM guia_seguro WHERE guia_id = v_guia;
  IF s IS NULL OR s.categoria <> 'ELECTRONICO' THEN RETURN NULL; END IF;
  SELECT coalesce(sum(valor_total), 0) INTO v_total FROM guia_seguro_item WHERE guia_id = v_guia;
  IF v_total = 0 THEN
    RAISE EXCEPTION 'El seguro de electrónicos necesita el detalle de cada artículo (modelo, serie, estado, cantidad, valor)';
  END IF;
  IF v_total <> s.valor_asegurado THEN
    RAISE EXCEPTION 'La suma de los artículos (Bs %) no coincide con el valor asegurado (Bs %)', v_total, s.valor_asegurado;
  END IF;
  RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER tg_seguro_electronico AFTER INSERT OR UPDATE ON guia_seguro
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fn_valida_seguro_electronico();
CREATE CONSTRAINT TRIGGER tg_seguro_electronico_item AFTER INSERT OR UPDATE OR DELETE ON guia_seguro_item
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION fn_valida_seguro_electronico();

-- =====================================================================
-- 9. TRACKING
--    Antes: coumtrack (FECHAHORA DATE sin hora, COUCODEMPRE INTEGER,
--    columnas de paquete duplicadas, FIRMA/FOTO VARCHAR(40)) y
--    coummovimiento. Ahora eventos inmutables por pieza.
-- =====================================================================

CREATE TABLE evento_tracking (
  id              UUID          PRIMARY KEY,         -- generado en el dispositivo: reenvío sin duplicar
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  pieza_id        UUID          NOT NULL REFERENCES pieza(id),
  guia_id         UUID          NOT NULL REFERENCES guia(id),
  estado          CHAR(3)       NOT NULL REFERENCES estado_tracking(codigo),
  ocurrido_en     TIMESTAMPTZ   NOT NULL,            -- hora real del hecho
  registrado_en   TIMESTAMPTZ   NOT NULL DEFAULT now(),
  usuario_id      UUID          REFERENCES usuario(id),
  personal_id     UUID          REFERENCES personal(id),
  sucursal_id     UUID          REFERENCES sucursal(id),
  dispositivo_id  UUID          REFERENCES dispositivo(id),
  punto           geography(Point, 4326),
  referencia      JSONB,                             -- {manifiesto, vuelo, ruta, motivo...}
  descripcion     VARCHAR(200),
  nota_interna    TEXT,                              -- nunca visible al cliente
  anula_evento_id UUID          REFERENCES evento_tracking(id)
);
CREATE INDEX ix_evento_pieza ON evento_tracking (tenant_id, pieza_id, ocurrido_en);
CREATE INDEX ix_evento_guia  ON evento_tracking (tenant_id, guia_id, ocurrido_en);

-- Los eventos no se modifican ni se borran: se corrigen con otro evento
CREATE OR REPLACE FUNCTION fn_evento_inmutable() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  RAISE EXCEPTION 'evento_tracking es inmutable; registre un evento que anule al anterior';
END $$;
CREATE TRIGGER tg_evento_inmutable BEFORE UPDATE OR DELETE ON evento_tracking
  FOR EACH ROW EXECUTE FUNCTION fn_evento_inmutable();

-- Cada evento actualiza el estado actual de su pieza
CREATE OR REPLACE FUNCTION fn_evento_actualiza_pieza() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.anula_evento_id IS NULL THEN
    UPDATE pieza SET estado = NEW.estado, updated_at = now() WHERE id = NEW.pieza_id;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_evento_actualiza_pieza AFTER INSERT ON evento_tracking
  FOR EACH ROW EXECUTE FUNCTION fn_evento_actualiza_pieza();

-- Fotos, firmas y audios de cada evento (POD)
CREATE TABLE evidencia (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  evento_id     UUID         NOT NULL REFERENCES evento_tracking(id),
  tipo          VARCHAR(10)   NOT NULL CHECK (tipo IN ('FOTO','FIRMA','AUDIO','DOCUMENTO')),
  categoria     VARCHAR(16)  CHECK (categoria IN ('RECEPTOR','PUERTA','PAQUETE','DOCUMENTO_ID','FACHADA','CONTENIDO','BALANZA',
                                                  'FIRMA_REMITENTE')),   -- conformidad del remitente en la guía asistida
  url           TEXT         NOT NULL,
  sha256        CHAR(64),
  tamano_bytes  INTEGER,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_evidencia_evento ON evidencia (evento_id);

-- Posiciones GPS de mensajeros, particionadas por mes
CREATE TABLE posicion_gps (
  tenant_id     UUID         NOT NULL,
  personal_id   UUID         NOT NULL,
  registrado_en TIMESTAMPTZ  NOT NULL,
  punto         geography(Point, 4326) NOT NULL,
  precision_m   REAL,
  velocidad_kmh REAL,
  bateria_pct   SMALLINT,
  PRIMARY KEY (personal_id, registrado_en)
) PARTITION BY RANGE (registrado_en);
CREATE TABLE posicion_gps_default PARTITION OF posicion_gps DEFAULT;
-- Las particiones mensuales se crean con un job: posicion_gps_2027_01, etc.
-- IMPORTANTE: cada partición nueva debe crearse con RLS y la política p_tenant,
-- porque quien consulta una partición directamente no pasa por la de la tabla madre:
--   ALTER TABLE posicion_gps_2027_01 ENABLE ROW LEVEL SECURITY;
--   CREATE POLICY p_tenant ON posicion_gps_2027_01 USING (tenant_id = fn_tenant_actual())
--     WITH CHECK (tenant_id = fn_tenant_actual());

-- =====================================================================
-- 10. OPERACIÓN DE CAMPO
--    Antes: couttarea + couttareadetalle + couttipotarea
-- =====================================================================

CREATE TABLE jornada (
  id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  personal_id     UUID          NOT NULL REFERENCES personal(id),
  vehiculo_id     UUID          REFERENCES vehiculo(id),
  sucursal_id     UUID          NOT NULL REFERENCES sucursal(id),
  fecha           DATE          NOT NULL,
  inicio          TIMESTAMPTZ,
  fin             TIMESTAMPTZ,
  km_inicio       INTEGER,
  km_fin          INTEGER       CHECK (km_fin IS NULL OR km_inicio IS NULL OR km_fin >= km_inicio),
  estado          VARCHAR(10)   NOT NULL DEFAULT 'ABIERTA' CHECK (estado IN ('ABIERTA','CERRADA','CUADRADA')),
  UNIQUE (personal_id, fecha)
);

-- Ventanas de recojo que el courrier asigna a cada cliente.
--  FIJO      = recojo programado: el sistema crea la solicitud cada día de la ventana
--  A_DEMANDA = el cliente solo puede pedir recojos dentro de estas ventanas
CREATE TABLE ventana_recojo (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  cliente_id      UUID         NOT NULL REFERENCES cliente(id),
  direccion_id    UUID         REFERENCES direccion(id),   -- NULL = cualquier dirección de recojo del cliente
  tipo            VARCHAR(10)  NOT NULL CHECK (tipo IN ('FIJO','A_DEMANDA')),
  dias_semana     SMALLINT[]   NOT NULL CHECK (dias_semana <@ ARRAY[1,2,3,4,5,6,7]::smallint[]),  -- 1 = lunes
  hora_desde      TIME         NOT NULL,
  hora_hasta      TIME         NOT NULL,
  personal_id     UUID         REFERENCES personal(id),    -- mensajero habitual (opcional)
  vigente_desde   DATE         NOT NULL DEFAULT current_date,
  vigente_hasta   DATE,
  activa          BOOLEAN      NOT NULL DEFAULT true,
  asignada_por    UUID         REFERENCES usuario(id),
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  CHECK (hora_hasta >= hora_desde + interval '30 minutes'),
  CHECK (tipo <> 'FIJO' OR direccion_id IS NOT NULL)      -- un recojo fijo necesita dirección
);
CREATE INDEX ix_ventana_recojo_cliente ON ventana_recojo (tenant_id, cliente_id) WHERE activa;

-- Solicitud de recojo del cliente; se publica en la "bolsa" de recojos
CREATE TABLE solicitud_recojo (
  id                UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID         NOT NULL REFERENCES tenant(id),
  cliente_id        UUID         NOT NULL REFERENCES cliente(id),
  direccion_id      UUID         NOT NULL REFERENCES direccion(id),
  sucursal_id       UUID         NOT NULL REFERENCES sucursal(id),
  ventana_desde     TIMESTAMPTZ  NOT NULL,
  ventana_hasta     TIMESTAMPTZ  NOT NULL,
  piezas_estimadas  SMALLINT,
  observaciones     TEXT,
  origen            VARCHAR(10)  NOT NULL DEFAULT 'CLIENTE' CHECK (origen IN ('CLIENTE','PROGRAMADO','CALLCENTER','WHATSAPP','MENSAJERO')),
  ventana_recojo_id UUID         REFERENCES ventana_recojo(id),
  fuera_ventana_autorizado_por UUID REFERENCES usuario(id),  -- supervisor que autoriza un horario especial
  estado            VARCHAR(10)  NOT NULL DEFAULT 'PUBLICADA'
                    CHECK (estado IN ('PUBLICADA','ACEPTADA','ASIGNADA','EN_CURSO','RECOGIDA','FALLIDA','CANCELADA')),
  publicada_en      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  aceptada_por      UUID         REFERENCES personal(id),
  aceptada_en       TIMESTAMPTZ,
  created_at        TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by        UUID,
  CHECK (ventana_hasta > ventana_desde)
);
CREATE INDEX ix_recojo_bolsa ON solicitud_recojo (tenant_id, sucursal_id, estado);

-- Si el cliente tiene ventanas asignadas, el recojo debe caer dentro de una
CREATE OR REPLACE FUNCTION fn_valida_ventana_recojo() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
  v_desde timestamp := NEW.ventana_desde AT TIME ZONE 'America/La_Paz';
  v_hasta timestamp := NEW.ventana_hasta AT TIME ZONE 'America/La_Paz';
  v_id    uuid;
BEGIN
  IF NOT EXISTS (SELECT 1 FROM direccion d WHERE d.id = NEW.direccion_id AND d.sirve_recojo AND d.deleted_at IS NULL) THEN
    RAISE EXCEPTION 'La dirección elegida no está habilitada para recojos';
  END IF;
  IF NEW.fuera_ventana_autorizado_por IS NOT NULL THEN
    RETURN NEW;                                   -- horario especial autorizado
  END IF;
  IF NOT EXISTS (SELECT 1 FROM ventana_recojo w
                 WHERE w.cliente_id = NEW.cliente_id AND w.activa
                   AND v_desde::date BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)) THEN
    RETURN NEW;                                   -- cliente sin ventanas: usa las franjas generales
  END IF;
  SELECT w.id INTO v_id
  FROM ventana_recojo w
  WHERE w.cliente_id = NEW.cliente_id AND w.activa
    AND (w.direccion_id IS NULL OR w.direccion_id = NEW.direccion_id)
    AND v_desde::date BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)
    AND extract(isodow FROM v_desde)::smallint = ANY (w.dias_semana)
    AND v_desde::date = v_hasta::date
    AND v_desde::time >= w.hora_desde AND v_hasta::time <= w.hora_hasta
  ORDER BY w.direccion_id NULLS LAST
  LIMIT 1;
  IF v_id IS NULL THEN
    RAISE EXCEPTION 'El horario pedido está fuera de las ventanas de recojo asignadas al cliente';
  END IF;
  NEW.ventana_recojo_id := v_id;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_valida_ventana_recojo BEFORE INSERT OR UPDATE OF ventana_desde, ventana_hasta, direccion_id
  ON solicitud_recojo FOR EACH ROW EXECUTE FUNCTION fn_valida_ventana_recojo();

-- Genera las solicitudes de los recojos FIJOS de una fecha (lo llama un job diario)
CREATE OR REPLACE FUNCTION fn_generar_recojos_programados(p_tenant uuid, p_fecha date) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE n integer;
BEGIN
  INSERT INTO solicitud_recojo (tenant_id, cliente_id, direccion_id, sucursal_id, ventana_desde, ventana_hasta,
                                origen, ventana_recojo_id, aceptada_por, estado)
  SELECT w.tenant_id, w.cliente_id, w.direccion_id,
         coalesce((SELECT z.sucursal_id FROM zona_reparto z WHERE z.id = d.zona_reparto_id),
                  (SELECT s.id FROM sucursal s WHERE s.tenant_id = w.tenant_id AND s.ciudad_id = d.ciudad_id
                   ORDER BY s.tipo = 'OFICINA' DESC LIMIT 1)),
         (p_fecha + w.hora_desde) AT TIME ZONE 'America/La_Paz',
         (p_fecha + w.hora_hasta) AT TIME ZONE 'America/La_Paz',
         'PROGRAMADO', w.id, w.personal_id,
         CASE WHEN w.personal_id IS NULL THEN 'PUBLICADA' ELSE 'ASIGNADA' END
  FROM ventana_recojo w
  JOIN direccion d ON d.id = w.direccion_id
  WHERE w.tenant_id = p_tenant AND w.tipo = 'FIJO' AND w.activa AND d.deleted_at IS NULL
    AND p_fecha BETWEEN w.vigente_desde AND coalesce(w.vigente_hasta, 'infinity'::date)
    AND extract(isodow FROM p_fecha)::smallint = ANY (w.dias_semana)
    AND NOT EXISTS (SELECT 1 FROM solicitud_recojo r
                    WHERE r.ventana_recojo_id = w.id
                      AND (r.ventana_desde AT TIME ZONE 'America/La_Paz')::date = p_fecha);
  GET DIAGNOSTICS n = ROW_COUNT;
  RETURN n;
END $$;

CREATE TABLE solicitud_recojo_guia (
  solicitud_id  UUID NOT NULL REFERENCES solicitud_recojo(id) ON DELETE CASCADE,
  guia_id       UUID NOT NULL REFERENCES guia(id),
  PRIMARY KEY (solicitud_id, guia_id)
);

-- Confirmar la pre-guía crea (o reutiliza) la solicitud de recojo: el seguimiento
-- del envío empieza en RAS "Por recoger". Si ya hay un recojo pendiente en la misma
-- dirección y horario (por ejemplo el recojo fijo del día), la guía se suma a él.
-- Si el cliente lleva el paquete a una sucursal, no se crea recojo: el primer
-- estado lo registra el mostrador al recibirlo (REC).
CREATE OR REPLACE FUNCTION fn_confirmar_preguia(p_guia uuid, p_desde timestamptz, p_hasta timestamptz)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE g record; v_sol uuid; v_suc uuid;
BEGIN
  SELECT * INTO g FROM guia WHERE id = p_guia FOR UPDATE;
  IF g.estado <> 'PRE' THEN
    RAISE EXCEPTION 'La guía % ya fue confirmada (estado %)', g.numero, g.estado;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pieza WHERE guia_id = p_guia) THEN
    RAISE EXCEPTION 'La guía % no tiene piezas', g.numero;
  END IF;
  IF g.direccion_recojo_id IS NULL THEN
    RETURN NULL;                                         -- entrega en sucursal: sin recojo
  END IF;

  -- ¿Hay un recojo pendiente que cubra ese horario en la misma dirección?
  SELECT r.id INTO v_sol FROM solicitud_recojo r
  WHERE r.cliente_id = g.cliente_id AND r.direccion_id = g.direccion_recojo_id
    AND r.estado IN ('PUBLICADA','ACEPTADA','ASIGNADA')
    AND r.ventana_desde <= p_desde AND r.ventana_hasta >= p_hasta
  ORDER BY r.ventana_desde LIMIT 1;

  IF v_sol IS NULL THEN
    SELECT coalesce(z.sucursal_id, g.sucursal_origen_id) INTO v_suc
    FROM direccion d LEFT JOIN zona_reparto z ON z.id = d.zona_reparto_id
    WHERE d.id = g.direccion_recojo_id;
    INSERT INTO solicitud_recojo (tenant_id, cliente_id, direccion_id, sucursal_id, ventana_desde, ventana_hasta,
                                  piezas_estimadas, origen, created_by)
    VALUES (g.tenant_id, g.cliente_id, g.direccion_recojo_id, v_suc, p_desde, p_hasta,
            g.total_piezas, 'CLIENTE', g.created_by)
    RETURNING id INTO v_sol;
  ELSE
    UPDATE solicitud_recojo SET piezas_estimadas = coalesce(piezas_estimadas, 0) + g.total_piezas WHERE id = v_sol;
  END IF;

  INSERT INTO solicitud_recojo_guia (solicitud_id, guia_id) VALUES (v_sol, p_guia);
  UPDATE guia SET estado = 'RAS' WHERE id = p_guia;
  INSERT INTO evento_tracking (id, tenant_id, pieza_id, guia_id, estado, ocurrido_en, usuario_id, referencia)
  SELECT gen_random_uuid(), g.tenant_id, p.id, p_guia, 'RAS', now(), g.created_by,
         jsonb_build_object('solicitud_recojo', v_sol)
  FROM pieza p WHERE p.guia_id = p_guia;
  RETURN v_sol;
END $$;

CREATE TABLE ruta (
  id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  jornada_id      UUID          REFERENCES jornada(id),
  personal_id     UUID          NOT NULL REFERENCES personal(id),
  vehiculo_id     UUID          REFERENCES vehiculo(id),
  fecha           DATE          NOT NULL,
  estado          VARCHAR(12)   NOT NULL DEFAULT 'PLANIFICADA'
                  CHECK (estado IN ('PLANIFICADA','CARGADA','EN_CURSO','CERRADA')),
  distancia_km    NUMERIC(8,2),
  duracion_min    INTEGER,
  optimizada_en   TIMESTAMPTZ,
  created_at      TIMESTAMPTZ   NOT NULL DEFAULT now()
);

-- Una tarea = un recojo o una entrega, con su orden dentro de la ruta
CREATE TABLE tarea (
  id               UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        UUID          NOT NULL REFERENCES tenant(id),
  tipo             VARCHAR(10)    NOT NULL CHECK (tipo IN ('RECOJO','ENTREGA','DEVOLUCION')),
  guia_id          UUID          REFERENCES guia(id),
  solicitud_id     UUID          REFERENCES solicitud_recojo(id),
  ruta_id          UUID          REFERENCES ruta(id),
  orden            SMALLINT,
  personal_id      UUID          REFERENCES personal(id),
  punto            geography(Point, 4326) NOT NULL,
  ventana_desde    TIMESTAMPTZ,
  ventana_hasta    TIMESTAMPTZ,
  eta              TIMESTAMPTZ,                      -- hora estimada calculada por el optimizador
  estado           VARCHAR(10)   NOT NULL DEFAULT 'PENDIENTE'
                   CHECK (estado IN ('PENDIENTE','ASIGNADA','EN_CAMINO','COMPLETADA','FALLIDA','CANCELADA')),
  asignada_en      TIMESTAMPTZ,
  atendida_en      TIMESTAMPTZ,
  cerrada_en       TIMESTAMPTZ,
  observaciones    TEXT,
  created_at       TIMESTAMPTZ   NOT NULL DEFAULT now(),
  CHECK ((tipo = 'RECOJO' AND solicitud_id IS NOT NULL) OR (tipo <> 'RECOJO' AND guia_id IS NOT NULL))
);
CREATE INDEX ix_tarea_mensajero ON tarea (tenant_id, personal_id, estado);
CREATE INDEX ix_tarea_ruta      ON tarea (ruta_id, orden);

-- MINIDESPACHO: traspaso de correspondencia entre la oficina y un mensajero.
--  REPARTO:   la oficina arma (un día antes) lo que cada mensajero lleva, por
--             zona y vehículo; el mensajero lo recibe temprano.
--  RECOLECCION: el mensajero entrega a la oficina lo recogido y lo no entregado
--             (playa de descarga).
-- La recepción puede ser TEORICA (se acepta lo declarado), FISICA (lectura una
-- a una) o ALEATORIA (se lee una muestra; si falla algo, pasa a física).
CREATE TABLE minidespacho (
  id                UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID         NOT NULL REFERENCES tenant(id),
  numero            BIGINT       NOT NULL,
  tipo              VARCHAR(12)  NOT NULL CHECK (tipo IN ('REPARTO','RECOLECCION')),
  sucursal_id       UUID         NOT NULL REFERENCES sucursal(id),
  personal_id       UUID         NOT NULL REFERENCES personal(id),        -- mensajero
  vehiculo_id       UUID         REFERENCES vehiculo(id),
  zona_id           UUID         REFERENCES zona_reparto(id),
  ruta_id           UUID         REFERENCES ruta(id),
  jornada_id        UUID         REFERENCES jornada(id),
  fecha             DATE         NOT NULL,                                -- día de reparto o de recolección
  estado            VARCHAR(16)  NOT NULL DEFAULT 'EN_PREPARACION'
                    CHECK (estado IN ('EN_PREPARACION','LISTO','RECIBIDO','CON_DIFERENCIAS','ANULADO')),
  preparado_por     UUID         REFERENCES usuario(id),
  preparado_en      TIMESTAMPTZ,
  modo_recepcion    VARCHAR(10)  CHECK (modo_recepcion IN ('TEORICA','FISICA','ALEATORIA')),
  muestra_pct       SMALLINT     CHECK (muestra_pct BETWEEN 1 AND 100),
  recibido_por      UUID         REFERENCES usuario(id),                  -- mensajero (REPARTO) u operador (RECOLECCION)
  recibido_en       TIMESTAMPTZ,
  observaciones     TEXT,
  created_at        TIMESTAMPTZ  NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, numero)
);

CREATE TABLE minidespacho_item (
  minidespacho_id   UUID         NOT NULL REFERENCES minidespacho(id) ON DELETE CASCADE,
  pieza_id          UUID         NOT NULL REFERENCES pieza(id),
  tenant_id         UUID         NOT NULL REFERENCES tenant(id),
  en_muestra        BOOLEAN      NOT NULL DEFAULT false,                  -- elegida para la recepción aleatoria
  estado            VARCHAR(16)  NOT NULL DEFAULT 'INCLUIDO'
                    CHECK (estado IN ('INCLUIDO','RECIBIDO_TEORICO','RECIBIDO','FALTANTE','SOBRANTE','OBSERVADO')),
  leido_en          TIMESTAMPTZ,
  observacion       TEXT,
  PRIMARY KEY (minidespacho_id, pieza_id)
);

-- Recepción TEÓRICA: se acepta todo lo declarado
CREATE OR REPLACE FUNCTION fn_minidespacho_recibir_teorico(p_id uuid, p_usuario uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE n integer;
BEGIN
  PERFORM fn_exigir_recepcion_permitida((SELECT sucursal_id FROM minidespacho WHERE id = p_id), 'TEORICA');
  UPDATE minidespacho_item SET estado = 'RECIBIDO_TEORICO'
  WHERE minidespacho_id = p_id AND estado = 'INCLUIDO';
  GET DIAGNOSTICS n = ROW_COUNT;
  UPDATE minidespacho SET estado = 'RECIBIDO', modo_recepcion = 'TEORICA', recibido_por = p_usuario, recibido_en = now()
  WHERE id = p_id;
  RETURN n;
END $$;

-- Recepción ALEATORIA: marca al azar el % de piezas que hay que leer
CREATE OR REPLACE FUNCTION fn_minidespacho_muestra(p_id uuid, p_pct int) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE n_total int; n_muestra int;
BEGIN
  PERFORM fn_exigir_recepcion_permitida((SELECT sucursal_id FROM minidespacho WHERE id = p_id), 'ALEATORIA');
  SELECT count(*) INTO n_total FROM minidespacho_item WHERE minidespacho_id = p_id;
  n_muestra := greatest(1, ceil(n_total * p_pct / 100.0)::int);
  UPDATE minidespacho_item SET en_muestra = true
  WHERE minidespacho_id = p_id
    AND pieza_id IN (SELECT pieza_id FROM minidespacho_item WHERE minidespacho_id = p_id ORDER BY random() LIMIT n_muestra);
  UPDATE minidespacho SET modo_recepcion = 'ALEATORIA', muestra_pct = p_pct WHERE id = p_id;
  RETURN n_muestra;
END $$;

-- Cierre de una recepción FÍSICA o ALEATORIA.
--  FISICA: lo no leído queda FALTANTE.
--  ALEATORIA: si toda la muestra se leyó, el resto se da por recibido; si no,
--  el minidespacho queda CON_DIFERENCIAS y debe recibirse en forma física.
CREATE OR REPLACE FUNCTION fn_minidespacho_cerrar(p_id uuid, p_usuario uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE m record; n_falta int;
BEGIN
  SELECT * INTO m FROM minidespacho WHERE id = p_id FOR UPDATE;
  IF m.modo_recepcion = 'ALEATORIA' THEN
    SELECT count(*) INTO n_falta FROM minidespacho_item
    WHERE minidespacho_id = p_id AND en_muestra AND leido_en IS NULL;
    IF n_falta = 0 THEN
      UPDATE minidespacho_item SET estado = 'RECIBIDO_TEORICO'
      WHERE minidespacho_id = p_id AND estado = 'INCLUIDO';
      UPDATE minidespacho SET estado = 'RECIBIDO', recibido_por = p_usuario, recibido_en = now() WHERE id = p_id;
      RETURN 'RECIBIDO';
    END IF;
    UPDATE minidespacho SET estado = 'CON_DIFERENCIAS', modo_recepcion = 'FISICA' WHERE id = p_id;
    RETURN 'PASAR_A_FISICA';
  END IF;
  UPDATE minidespacho_item SET estado = 'FALTANTE'
  WHERE minidespacho_id = p_id AND estado = 'INCLUIDO' AND leido_en IS NULL;
  GET DIAGNOSTICS n_falta = ROW_COUNT;
  UPDATE minidespacho SET modo_recepcion = 'FISICA', recibido_por = p_usuario, recibido_en = now(),
         estado = CASE WHEN n_falta > 0 THEN 'CON_DIFERENCIAS' ELSE 'RECIBIDO' END
  WHERE id = p_id;
  RETURN CASE WHEN n_falta > 0 THEN 'CON_DIFERENCIAS' ELSE 'RECIBIDO' END;
END $$;

CREATE TABLE intento_entrega (
  id               UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        UUID          NOT NULL REFERENCES tenant(id),
  modo             VARCHAR(10)   NOT NULL DEFAULT 'DOMICILIO' CHECK (modo IN ('DOMICILIO','VENTANILLA')),
  tarea_id         UUID          REFERENCES tarea(id),          -- en ventanilla no hay tarea
  sucursal_id      UUID          REFERENCES sucursal(id),       -- sucursal de la ventanilla
  atendido_por     UUID          REFERENCES usuario(id),
  guia_id          UUID          NOT NULL REFERENCES guia(id),
  resultado        VARCHAR(10)   NOT NULL CHECK (resultado IN ('ENTREGADO','PARCIAL','FALLIDO')),
  observaciones    TEXT,
  motivo_id        UUID          REFERENCES motivo_no_entrega(id),
  receptor_nombre  VARCHAR(150),
  receptor_doc     VARCHAR(20),
  receptor_parentesco VARCHAR(40),
  punto            geography(Point, 4326),
  distancia_m      NUMERIC(8,1),                       -- distancia al punto de entrega
  reprogramada_para DATE,
  ocurrido_en      TIMESTAMPTZ   NOT NULL,
  CHECK (resultado <> 'FALLIDO' OR motivo_id IS NOT NULL),
  CHECK (resultado = 'FALLIDO' OR receptor_nombre IS NOT NULL),
  CHECK (modo <> 'DOMICILIO'  OR tarea_id IS NOT NULL),
  CHECK (modo <> 'VENTANILLA' OR (sucursal_id IS NOT NULL AND receptor_doc IS NOT NULL))
);

CREATE TABLE calificacion (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  guia_id       UUID         NOT NULL REFERENCES guia(id),
  tarea_id      UUID         REFERENCES tarea(id),
  personal_id   UUID         REFERENCES personal(id),
  estrellas     SMALLINT     NOT NULL CHECK (estrellas BETWEEN 1 AND 5),
  comentario    TEXT,
  origen        VARCHAR(12)  NOT NULL CHECK (origen IN ('REMITENTE','DESTINATARIO')),
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);

-- =====================================================================
-- 11. ALMACÉN Y CONSOLIDACIÓN
--    Antes: coutbodega, couttipobodega, coutubicaciones,
--    coumtraslados/coudtraslados (CANTIDAD VARCHAR, sin vínculo a piezas)
-- =====================================================================

CREATE TABLE almacen (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  sucursal_id   UUID         NOT NULL REFERENCES sucursal(id),
  nombre        VARCHAR(80)  NOT NULL,
  tipo          VARCHAR(12)  NOT NULL DEFAULT 'GENERAL'
                CHECK (tipo IN ('GENERAL','VALORES','REFRIGERADO','DEVOLUCIONES','RETENIDOS')),
  activo        BOOLEAN      NOT NULL DEFAULT true
);

-- Zonas dentro del almacén (Express, Valores, Despacho a ORU, Devoluciones...)
CREATE TABLE zona_almacen (
  id                  UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID         NOT NULL REFERENCES tenant(id),
  almacen_id          UUID         NOT NULL REFERENCES almacen(id),
  codigo              VARCHAR(10)  NOT NULL,           -- 'A', 'EXP', 'VAL'
  nombre              VARCHAR(80)  NOT NULL,
  tipo                VARCHAR(12)  NOT NULL DEFAULT 'GENERAL'
                      CHECK (tipo IN ('GENERAL','EXPRESS','VALORES','REFRIGERADO','DESPACHO','REPARTO','DEVOLUCIONES','CUSTODIA')),
  sucursal_destino_id UUID         REFERENCES sucursal(id),   -- zona de preparación para un destino
  activa              BOOLEAN      NOT NULL DEFAULT true,
  UNIQUE (almacen_id, codigo)
);

CREATE TABLE ubicacion_almacen (
  id               UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        UUID         NOT NULL REFERENCES tenant(id),
  almacen_id       UUID         NOT NULL REFERENCES almacen(id),
  zona_id          UUID         REFERENCES zona_almacen(id),
  codigo           VARCHAR(20)  NOT NULL,              -- 'A-03-2' zona-estante-nivel; se imprime como código de barras
  tipo             VARCHAR(8)   NOT NULL DEFAULT 'ESTANTE' CHECK (tipo IN ('ESTANTE','RACK','PISO','JAULA','CAJA')),
  descripcion      VARCHAR(80),
  capacidad_piezas INTEGER,
  activa           BOOLEAN      NOT NULL DEFAULT true,
  UNIQUE (almacen_id, codigo)
);

-- Saca, pallet, ULD o carro: tiene su propio código y se lee como una pieza
CREATE TABLE contenedor (
  id                  UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID          NOT NULL REFERENCES tenant(id),
  codigo              VARCHAR(30)   NOT NULL,          -- SCB-S-000123
  tipo                VARCHAR(8)    NOT NULL CHECK (tipo IN ('SACA','BULTO','PALLET','ULD','CARRO')),
  sucursal_origen_id  UUID          NOT NULL REFERENCES sucursal(id),
  sucursal_destino_id UUID          NOT NULL REFERENCES sucursal(id),
  estado              VARCHAR(16)   NOT NULL DEFAULT 'ABIERTO'
                      CHECK (estado IN ('ABIERTO','CERRADO','DESPACHADO','RECIBIDO','DESCONSOLIDADO')),
  precinto            VARCHAR(30),
  peso_kg             NUMERIC(10,2),
  cerrado_en          TIMESTAMPTZ,
  created_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
  created_by          UUID,
  UNIQUE (tenant_id, codigo)
);

ALTER TABLE pieza
  ADD CONSTRAINT fk_pieza_contenedor FOREIGN KEY (contenedor_id) REFERENCES contenedor(id),
  ADD CONSTRAINT fk_pieza_ubicacion  FOREIGN KEY (ubicacion_id)  REFERENCES ubicacion_almacen(id);

-- Historial de qué piezas estuvieron en qué contenedor
CREATE TABLE contenedor_pieza (
  contenedor_id UUID         NOT NULL REFERENCES contenedor(id),
  pieza_id      UUID         NOT NULL REFERENCES pieza(id),
  agregada_en   TIMESTAMPTZ  NOT NULL DEFAULT now(),
  retirada_en   TIMESTAMPTZ,
  PRIMARY KEY (contenedor_id, pieza_id)
);

-- Inventario físico de un almacén, una zona o una ubicación
CREATE TABLE inventario (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  almacen_id    UUID         NOT NULL REFERENCES almacen(id),
  zona_id       UUID         REFERENCES zona_almacen(id),
  ubicacion_id  UUID         REFERENCES ubicacion_almacen(id),
  tipo          VARCHAR(8)   NOT NULL DEFAULT 'TOTAL' CHECK (tipo IN ('TOTAL','PARCIAL','CICLICO')),
  estado        VARCHAR(10)  NOT NULL DEFAULT 'ABIERTO' CHECK (estado IN ('ABIERTO','CERRADO','ANULADO')),
  iniciado_por  UUID         REFERENCES usuario(id),
  iniciado_en   TIMESTAMPTZ  NOT NULL DEFAULT now(),
  cerrado_por   UUID         REFERENCES usuario(id),
  cerrado_en    TIMESTAMPTZ,
  observaciones TEXT
);

CREATE TABLE inventario_item (
  inventario_id           UUID        NOT NULL REFERENCES inventario(id) ON DELETE CASCADE,
  pieza_id                UUID        NOT NULL REFERENCES pieza(id),
  tenant_id               UUID        NOT NULL REFERENCES tenant(id),
  esperado                BOOLEAN     NOT NULL DEFAULT false,   -- el sistema la tenía en ese lugar
  encontrado              BOOLEAN     NOT NULL DEFAULT false,   -- se leyó en el conteo
  ubicacion_esperada_id   UUID        REFERENCES ubicacion_almacen(id),
  ubicacion_encontrada_id UUID        REFERENCES ubicacion_almacen(id),
  leido_en                TIMESTAMPTZ,
  resultado               VARCHAR(12) GENERATED ALWAYS AS (
    CASE WHEN esperado AND encontrado AND ubicacion_encontrada_id IS DISTINCT FROM ubicacion_esperada_id THEN 'MAL_UBICADA'
         WHEN esperado AND encontrado THEN 'OK'
         WHEN esperado THEN 'FALTANTE'
         ELSE 'SOBRANTE' END) STORED,
  PRIMARY KEY (inventario_id, pieza_id)
);

-- Carga las piezas que el sistema espera encontrar al abrir el inventario
CREATE OR REPLACE FUNCTION fn_inventario_abrir(p_inventario uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE i record; n integer;
BEGIN
  SELECT * INTO i FROM inventario WHERE id = p_inventario AND estado = 'ABIERTO';
  IF i IS NULL THEN RAISE EXCEPTION 'Inventario inexistente o cerrado'; END IF;
  INSERT INTO inventario_item (inventario_id, pieza_id, tenant_id, esperado, ubicacion_esperada_id)
  SELECT i.id, p.id, p.tenant_id, true, p.ubicacion_id
  FROM pieza p JOIN ubicacion_almacen u ON u.id = p.ubicacion_id
  WHERE u.almacen_id = i.almacen_id
    AND (i.zona_id IS NULL OR u.zona_id = i.zona_id)
    AND (i.ubicacion_id IS NULL OR u.id = i.ubicacion_id)
    AND p.estado NOT IN ('ENT','ANU','RUT','DES','VUE')
  ON CONFLICT DO NOTHING;
  GET DIAGNOSTICS n = ROW_COUNT;
  RETURN n;
END $$;

-- Registra la lectura de una pieza durante el conteo
CREATE OR REPLACE FUNCTION fn_inventario_leer(p_inventario uuid, p_codigo text, p_ubicacion uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE v_pieza record;
BEGIN
  SELECT p.id, p.tenant_id INTO v_pieza FROM pieza p WHERE p.codigo = p_codigo;
  IF v_pieza.id IS NULL THEN RETURN 'DESCONOCIDA'; END IF;
  INSERT INTO inventario_item (inventario_id, pieza_id, tenant_id, encontrado, ubicacion_encontrada_id, leido_en)
  VALUES (p_inventario, v_pieza.id, v_pieza.tenant_id, true, p_ubicacion, now())
  ON CONFLICT (inventario_id, pieza_id) DO UPDATE
    SET encontrado = true, ubicacion_encontrada_id = EXCLUDED.ubicacion_encontrada_id, leido_en = now();
  RETURN (SELECT resultado FROM inventario_item WHERE inventario_id = p_inventario AND pieza_id = v_pieza.id);
END $$;

-- Cada lectura de código de barras en almacén o vehículo (antes coummovimiento)
CREATE TABLE lectura (
  id              UUID          PRIMARY KEY,           -- generado en el lector
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  tipo            VARCHAR(18)   NOT NULL CHECK (tipo IN
                  ('LLEGADA','SALIDA','UBICACION','CONSOLIDACION','DESCONSOLIDACION',
                   'CARGA_VEHICULO','DESCARGA_VEHICULO','INVENTARIO')),
  pieza_id        UUID          REFERENCES pieza(id),
  contenedor_id   UUID          REFERENCES contenedor(id),
  almacen_id      UUID          REFERENCES almacen(id),
  ubicacion_id    UUID          REFERENCES ubicacion_almacen(id),
  ruta_id         UUID          REFERENCES ruta(id),
  minidespacho_id UUID          REFERENCES minidespacho(id),
  inventario_id   UUID          REFERENCES inventario(id),
  usuario_id      UUID          REFERENCES usuario(id),
  dispositivo_id  UUID          REFERENCES dispositivo(id),
  codigo_leido    VARCHAR(40)   NOT NULL,
  resultado       VARCHAR(12)   NOT NULL DEFAULT 'OK' CHECK (resultado IN ('OK','AJENA','DUPLICADA','DESCONOCIDA')),
  leido_en        TIMESTAMPTZ   NOT NULL,
  CHECK (num_nonnulls(pieza_id, contenedor_id) >= 1 OR resultado = 'DESCONOCIDA')
);
CREATE INDEX ix_lectura_pieza ON lectura (pieza_id, leido_en);

-- =====================================================================
-- 12. TRANSPORTE TRONCAL Y MANIFIESTOS
--    Antes: couttransportadoras, coumdespacho (FECHA VARCHAR(40), VUELO y
--    GUIA como texto), coummanifiesto (ORIGEN INTEGER), coudmanifiesto,
--    y las tablas legadas manifiesto/manifiestodet/estadomanif.
-- =====================================================================

CREATE TABLE transportista (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  nombre          VARCHAR(120) NOT NULL,
  abreviatura     VARCHAR(12)  NOT NULL,
  tipo_transporte VARCHAR(8)   NOT NULL REFERENCES tipo_transporte(codigo),
  nit             VARCHAR(20),
  telefono        VARCHAR(20),
  contacto        VARCHAR(120),
  direccion       TEXT,
  ubicacion       geography(Point, 4326),
  tenant_vinculado_id UUID     REFERENCES tenant(id),  -- aerolínea que también usa STAGE-CARGO (interlínea)
  activo          BOOLEAN      NOT NULL DEFAULT true,
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, abreviatura)
);

-- Salidas programadas por ruta
CREATE TABLE itinerario (
  id                  UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID         NOT NULL REFERENCES tenant(id),
  transportista_id    UUID         NOT NULL REFERENCES transportista(id),
  sucursal_origen_id  UUID         NOT NULL REFERENCES sucursal(id),
  sucursal_destino_id UUID         NOT NULL REFERENCES sucursal(id),
  dias_semana         SMALLINT[]   NOT NULL,           -- {1,3,5} = lun, mié, vie
  hora_salida         TIME         NOT NULL,
  hora_corte          TIME         NOT NULL,           -- última hora para consolidar
  minutos_transito    INTEGER      NOT NULL,
  vigente_desde       DATE         NOT NULL DEFAULT current_date,
  vigente_hasta       DATE,
  activo              BOOLEAN      NOT NULL DEFAULT true
);

-- Vuelos (aerolínea) con capacidad de carga
CREATE TABLE vuelo (
  id                UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID          NOT NULL REFERENCES tenant(id),
  numero_vuelo      VARCHAR(10)   NOT NULL,
  fecha             DATE          NOT NULL,
  origen_id         UUID          NOT NULL REFERENCES sucursal(id),   -- sucursal tipo AEROPUERTO
  destino_id        UUID          NOT NULL REFERENCES sucursal(id),
  salida_prog       TIMESTAMPTZ   NOT NULL,
  llegada_prog      TIMESTAMPTZ   NOT NULL,
  salida_real       TIMESTAMPTZ,
  llegada_real      TIMESTAMPTZ,
  matricula         VARCHAR(10),
  capacidad_kg      NUMERIC(10,2) NOT NULL,
  capacidad_m3      NUMERIC(8,3),
  cierre_carga      TIMESTAMPTZ,
  estado            VARCHAR(10)   NOT NULL DEFAULT 'PROGRAMADO'
                    CHECK (estado IN ('PROGRAMADO','CERRADO','DESPEGADO','ARRIBADO','CANCELADO')),
  UNIQUE (tenant_id, numero_vuelo, fecha)
);

-- Reserva de capacidad de una guía (AWB) en un vuelo
CREATE TABLE vuelo_reserva (
  id          UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   UUID          NOT NULL REFERENCES tenant(id),
  vuelo_id    UUID          NOT NULL REFERENCES vuelo(id),
  guia_id     UUID          NOT NULL REFERENCES guia(id),
  piezas      SMALLINT      NOT NULL,
  peso_kg     NUMERIC(10,2) NOT NULL,
  volumen_m3  NUMERIC(8,3),
  estado      VARCHAR(10)   NOT NULL DEFAULT 'RESERVADA'
              CHECK (estado IN ('RESERVADA','CONFIRMADA','EMBARCADA','DESCARGADA','CANCELADA')),
  UNIQUE (vuelo_id, guia_id)
);

-- Antes: coumdespacho. Una salida concreta de transporte troncal
CREATE TABLE despacho (
  id                  UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID          NOT NULL REFERENCES tenant(id),
  numero              BIGINT        NOT NULL,          -- con este número se hace la recepción teórica
  transportista_id    UUID          NOT NULL REFERENCES transportista(id),
  itinerario_id       UUID          REFERENCES itinerario(id),
  vuelo_id            UUID          REFERENCES vuelo(id),
  vehiculo_id         UUID          REFERENCES vehiculo(id),
  sucursal_origen_id  UUID          NOT NULL REFERENCES sucursal(id),
  sucursal_destino_id UUID          NOT NULL REFERENCES sucursal(id),
  guia_transportista  VARCHAR(40),                     -- guía o AWB del tercero
  salida_en           TIMESTAMPTZ   NOT NULL,
  llegada_estimada    TIMESTAMPTZ,
  costo               NUMERIC(12,2) NOT NULL DEFAULT 0,
  descripcion         VARCHAR(200),
  estado              VARCHAR(16)   NOT NULL DEFAULT 'ABIERTO'
                      CHECK (estado IN ('ABIERTO','EN_TRANSITO','ARRIBADO','RECIBIDO','CON_DIFERENCIAS','CANCELADO')),
  recepcion_teorica_en  TIMESTAMPTZ,                   -- "todo lo que salió, llegó"
  recepcion_teorica_por UUID          REFERENCES usuario(id),
  recepcion_fisica_en   TIMESTAMPTZ,                   -- conteo uno a uno cerrado
  recepcion_fisica_por  UUID          REFERENCES usuario(id),
  created_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
  created_by          UUID,
  UNIQUE (tenant_id, numero)
);

-- Un manifiesto agrupa lo que va a un DESTINO FINAL. Un despacho a LPZ puede
-- llevar manifiestos para LPZ, para ORU (seguirá en flota) y para EAL (furgón):
-- al llegar a LPZ, los manifiestos de ORU y EAL pasan a otros despachos.
CREATE TABLE manifiesto (
  id                  UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID         NOT NULL REFERENCES tenant(id),
  numero              BIGINT       NOT NULL,
  sucursal_origen_id  UUID         NOT NULL REFERENCES sucursal(id),
  sucursal_destino_id UUID         NOT NULL REFERENCES sucursal(id),   -- destino final
  estado              VARCHAR(16)  NOT NULL DEFAULT 'ABIERTO'
                      CHECK (estado IN ('ABIERTO','EMITIDO','EN_TRANSITO','EN_TRANSBORDO','RECIBIDO','CON_DIFERENCIAS','CERRADO')),
  emitido_en          TIMESTAMPTZ,
  emitido_por         UUID         REFERENCES usuario(id),
  entregado_a         VARCHAR(150),                   -- quien recibe del transportista
  firma_url           TEXT,
  recibido_en         TIMESTAMPTZ,
  recibido_por        UUID         REFERENCES usuario(id),
  notas               TEXT,
  created_at          TIMESTAMPTZ  NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, numero)
);

-- Despachos por los que viaja cada manifiesto (tramo a tramo)
CREATE TABLE despacho_manifiesto (
  despacho_id    UUID        NOT NULL REFERENCES despacho(id),
  manifiesto_id  UUID        NOT NULL REFERENCES manifiesto(id),
  tenant_id      UUID        NOT NULL REFERENCES tenant(id),
  orden          SMALLINT    NOT NULL DEFAULT 1,     -- 1 = primer tramo
  PRIMARY KEY (despacho_id, manifiesto_id)
);

CREATE TABLE manifiesto_item (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  manifiesto_id   UUID         NOT NULL REFERENCES manifiesto(id) ON DELETE CASCADE,
  contenedor_id   UUID         REFERENCES contenedor(id),
  pieza_id        UUID         REFERENCES pieza(id),   -- pieza suelta, fuera de contenedor
  estado          VARCHAR(16)  NOT NULL DEFAULT 'CARGADO'
                  CHECK (estado IN ('CARGADO','RECIBIDO_TEORICO','RECIBIDO','FALTANTE','SOBRANTE','DANADO')),
  recibido_teorico_en TIMESTAMPTZ,
  recibido_fisico_en  TIMESTAMPTZ,
  recibido_fisico_por UUID     REFERENCES usuario(id),
  CHECK (num_nonnulls(contenedor_id, pieza_id) = 1)
);
CREATE INDEX ix_manifiesto_item ON manifiesto_item (manifiesto_id);

-- Recepción TEÓRICA con el número de despacho: se da por llegado todo lo que salió.
-- Los manifiestos cuyo destino final es esta sucursal quedan RECIBIDO; los demás,
-- EN_TRANSBORDO, listos para su siguiente despacho.
CREATE OR REPLACE FUNCTION fn_recepcion_teorica(p_tenant uuid, p_numero_despacho bigint, p_usuario uuid)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE d record; n integer;
BEGIN
  SELECT * INTO d FROM despacho WHERE tenant_id = p_tenant AND numero = p_numero_despacho;
  IF d IS NULL THEN RAISE EXCEPTION 'No existe el despacho %', p_numero_despacho; END IF;
  IF d.recepcion_teorica_en IS NOT NULL THEN RAISE EXCEPTION 'El despacho % ya fue recibido', p_numero_despacho; END IF;
  PERFORM fn_exigir_recepcion_permitida(d.sucursal_destino_id, 'TEORICA');

  UPDATE manifiesto_item mi SET estado = 'RECIBIDO_TEORICO', recibido_teorico_en = now()
  FROM despacho_manifiesto dm
  WHERE dm.despacho_id = d.id AND mi.manifiesto_id = dm.manifiesto_id AND mi.estado = 'CARGADO';
  GET DIAGNOSTICS n = ROW_COUNT;

  UPDATE manifiesto m
     SET estado = CASE WHEN m.sucursal_destino_id = d.sucursal_destino_id THEN 'RECIBIDO' ELSE 'EN_TRANSBORDO' END,
         recibido_en = now(), recibido_por = p_usuario
  FROM despacho_manifiesto dm WHERE dm.despacho_id = d.id AND m.id = dm.manifiesto_id;

  UPDATE despacho SET estado = 'RECIBIDO', recepcion_teorica_en = now(), recepcion_teorica_por = p_usuario
  WHERE id = d.id;
  RETURN n;
END $$;

-- Cierre de la recepción FÍSICA (uno a uno): lo que no se leyó queda FALTANTE
CREATE OR REPLACE FUNCTION fn_recepcion_fisica_cerrar(p_tenant uuid, p_numero_despacho bigint, p_usuario uuid)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE d record; n integer;
BEGIN
  SELECT * INTO d FROM despacho WHERE tenant_id = p_tenant AND numero = p_numero_despacho;
  UPDATE manifiesto_item mi SET estado = 'FALTANTE'
  FROM despacho_manifiesto dm
  WHERE dm.despacho_id = d.id AND mi.manifiesto_id = dm.manifiesto_id
    AND mi.recibido_fisico_en IS NULL AND mi.estado IN ('CARGADO','RECIBIDO_TEORICO');
  GET DIAGNOSTICS n = ROW_COUNT;
  UPDATE despacho SET recepcion_fisica_en = now(), recepcion_fisica_por = p_usuario,
         estado = CASE WHEN n > 0 THEN 'CON_DIFERENCIAS' ELSE 'RECIBIDO' END
  WHERE id = d.id;
  IF n > 0 THEN
    UPDATE manifiesto m SET estado = 'CON_DIFERENCIAS'
    FROM despacho_manifiesto dm
    WHERE dm.despacho_id = d.id AND m.id = dm.manifiesto_id
      AND EXISTS (SELECT 1 FROM manifiesto_item x WHERE x.manifiesto_id = m.id AND x.estado = 'FALTANTE');
  END IF;
  RETURN n;   -- cantidad de faltantes
END $$;
-- =====================================================================
-- 13. COBROS, CUENTA CORRIENTE Y FACTURACIÓN (emitida por ERPbo)
--    Antes: coutformapago (descripción mal escrita COUDESDORMAPAG) y la
--    tabla legada tipopago; ahora la modalidad es un CHECK en guia/cliente.
--    STAGE-CARGO no emite facturas ante el SIN: envía la venta a ERPbo y
--    guarda el número y el CUF que ERPbo devuelve.
-- =====================================================================

CREATE TABLE pago (
  id                 UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          UUID          NOT NULL REFERENCES tenant(id),
  cliente_id         UUID          REFERENCES cliente(id),
  guia_id            UUID          REFERENCES guia(id),
  concepto           VARCHAR(10)   NOT NULL CHECK (concepto IN ('FLETE','COD','ABONO_CC')),
  medio              VARCHAR(14)   NOT NULL CHECK (medio IN ('EFECTIVO','QR','TRANSFERENCIA','TARJETA','CUPON')),
  cupon_id           UUID,                              -- FK al final (tabla cupon)
  facturable         BOOLEAN       NOT NULL DEFAULT true,  -- false: ya facturado al vender el cupón, o descuento
  importe            NUMERIC(12,2) NOT NULL CHECK (importe > 0),
  moneda             CHAR(3)       NOT NULL DEFAULT 'BOB',
  estado             VARCHAR(10)   NOT NULL DEFAULT 'PENDIENTE'
                     CHECK (estado IN ('PENDIENTE','CONFIRMADO','RECHAZADO','ANULADO')),
  referencia_externa VARCHAR(80),                      -- id de la transacción QR
  cobrado_por        UUID          REFERENCES personal(id),
  jornada_id         UUID          REFERENCES jornada(id),
  sucursal_id        UUID          REFERENCES sucursal(id),
  pagado_en          TIMESTAMPTZ,
  created_at         TIMESTAMPTZ   NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, medio, referencia_externa)
);
CREATE INDEX ix_pago_guia ON pago (guia_id);

-- Cuadre del efectivo que trae el mensajero o la caja de una sucursal
CREATE TABLE arqueo (
  id               UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        UUID          NOT NULL REFERENCES tenant(id),
  sucursal_id      UUID          NOT NULL REFERENCES sucursal(id),
  jornada_id       UUID          REFERENCES jornada(id),
  responsable_id   UUID          NOT NULL REFERENCES personal(id),
  importe_esperado NUMERIC(12,2) NOT NULL,
  importe_entregado NUMERIC(12,2) NOT NULL,
  diferencia       NUMERIC(12,2) GENERATED ALWAYS AS (importe_entregado - importe_esperado) STORED,
  denominaciones   JSONB,                              -- {"200":2,"100":5,"50":3,"monedas":12.5}
  estado           VARCHAR(14)   NOT NULL DEFAULT 'DECLARADO'
                   CHECK (estado IN ('DECLARADO','CONFIRMADO','CON_DIFERENCIA')),
  declarado_en     TIMESTAMPTZ,                         -- el mensajero entrega desde la app
  confirmado_por   UUID          REFERENCES usuario(id),
  confirmado_en    TIMESTAMPTZ,
  observaciones    TEXT,
  realizado_en     TIMESTAMPTZ   NOT NULL DEFAULT now(),
  realizado_por    UUID          REFERENCES usuario(id)
);

CREATE TABLE factura (
  id               UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        UUID          NOT NULL REFERENCES tenant(id),
  cliente_id       UUID          REFERENCES cliente(id),
  nit_ci           VARCHAR(20)   NOT NULL,
  razon_social     VARCHAR(200)  NOT NULL,
  tipo             VARCHAR(12)   NOT NULL CHECK (tipo IN ('INDIVIDUAL','AGRUPADA','NOTA_DEBITO','NOTA_CREDITO')),
  factura_origen_id UUID         REFERENCES factura(id),  -- para notas de débito o crédito
  periodo          DATE,                               -- primer día del mes, en agrupadas
  importe_total    NUMERIC(12,2) NOT NULL,
  estado           VARCHAR(10)   NOT NULL DEFAULT 'PENDIENTE'
                   CHECK (estado IN ('PENDIENTE','ENVIADA','EMITIDA','RECHAZADA','ANULADA')),
  erp_numero       VARCHAR(30),                        -- número devuelto por ERPbo
  erp_cuf          VARCHAR(80),                        -- código único de factura del SIN
  erp_url_pdf      TEXT,
  erp_url_xml      TEXT,
  url_verificacion_sin TEXT,                            -- enlace del QR de verificación del SIN
  erp_respuesta    JSONB,
  emitida_en       TIMESTAMPTZ,
  created_at       TIMESTAMPTZ   NOT NULL DEFAULT now()
);

CREATE TABLE factura_guia (
  factura_id  UUID          NOT NULL REFERENCES factura(id) ON DELETE CASCADE,
  guia_id     UUID          NOT NULL REFERENCES guia(id),
  importe     NUMERIC(12,2) NOT NULL,
  PRIMARY KEY (factura_id, guia_id)
);

-- Cuenta corriente de clientes con crédito (categoría A)
CREATE TABLE cuenta_corriente_mov (
  id            UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID          NOT NULL REFERENCES tenant(id),
  cliente_id    UUID          NOT NULL REFERENCES cliente(id),
  tipo          VARCHAR(6)    NOT NULL CHECK (tipo IN ('CARGO','ABONO','AJUSTE')),
  guia_id       UUID          REFERENCES guia(id),
  pago_id       UUID          REFERENCES pago(id),
  factura_id    UUID          REFERENCES factura(id),
  importe       NUMERIC(12,2) NOT NULL,                -- positivo = deuda, negativo = abono
  vence_en      DATE,
  descripcion   VARCHAR(200),
  fecha         TIMESTAMPTZ   NOT NULL DEFAULT now(),
  created_by    UUID
);
CREATE INDEX ix_cc_cliente ON cuenta_corriente_mov (tenant_id, cliente_id, fecha);

-- Liquidación al remitente de lo cobrado contra entrega (COD)
CREATE TABLE liquidacion_cod (
  id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  cliente_id      UUID          NOT NULL REFERENCES cliente(id),
  desde           DATE          NOT NULL,
  hasta           DATE          NOT NULL,
  total_cobrado   NUMERIC(12,2) NOT NULL,
  comision        NUMERIC(12,2) NOT NULL DEFAULT 0,
  neto            NUMERIC(12,2) GENERATED ALWAYS AS (total_cobrado - comision) STORED,
  estado          VARCHAR(10)   NOT NULL DEFAULT 'BORRADOR' CHECK (estado IN ('BORRADOR','APROBADA','PAGADA')),
  pagada_en       TIMESTAMPTZ,
  created_at      TIMESTAMPTZ   NOT NULL DEFAULT now()
);

CREATE TABLE liquidacion_cod_guia (
  liquidacion_id UUID NOT NULL REFERENCES liquidacion_cod(id) ON DELETE CASCADE,
  guia_id        UUID NOT NULL REFERENCES guia(id) UNIQUE,   -- una guía se liquida una sola vez
  PRIMARY KEY (liquidacion_id, guia_id)
);

-- =====================================================================
-- 14. COMUNICACIÓN
-- =====================================================================

CREATE TABLE plantilla_notificacion (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         REFERENCES tenant(id),    -- NULL = plantilla global
  evento        VARCHAR(30)  NOT NULL,                 -- 'guia.en_ruta', 'guia.entregada'
  canal         VARCHAR(10)  NOT NULL CHECK (canal IN ('WHATSAPP','EMAIL','PUSH','SMS')),
  plantilla_ext VARCHAR(80),                           -- nombre de la plantilla aprobada por Meta
  cuerpo        TEXT         NOT NULL,
  activa        BOOLEAN      NOT NULL DEFAULT true,
  UNIQUE NULLS NOT DISTINCT (tenant_id, evento, canal)
);

CREATE TABLE notificacion (
  id             UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      UUID         NOT NULL REFERENCES tenant(id),
  guia_id        UUID         REFERENCES guia(id),
  plantilla_id   UUID         REFERENCES plantilla_notificacion(id),
  canal          VARCHAR(10)  NOT NULL CHECK (canal IN ('WHATSAPP','EMAIL','PUSH','SMS')),
  destino        VARCHAR(150) NOT NULL,                -- celular, correo o token
  contenido      TEXT,
  estado         VARCHAR(10)  NOT NULL DEFAULT 'PENDIENTE'
                 CHECK (estado IN ('PENDIENTE','ENVIADA','ENTREGADA','LEIDA','FALLIDA')),
  proveedor_id   VARCHAR(100),
  error          TEXT,
  enviada_en     TIMESTAMPTZ,
  created_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_notificacion_pend ON notificacion (estado, created_at) WHERE estado = 'PENDIENTE';

-- Chat interno entre la central (supervisor, call center) y el mensajero.
-- Con clientes y destinatarios el mensajero se comunica por WhatsApp.
CREATE TABLE chat (
  id          UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   UUID         NOT NULL REFERENCES tenant(id),
  personal_id UUID         NOT NULL REFERENCES personal(id),   -- mensajero
  sucursal_id UUID         NOT NULL REFERENCES sucursal(id),   -- central que atiende
  tarea_id    UUID         REFERENCES tarea(id),               -- opcional: conversación sobre una parada
  abierto     BOOLEAN      NOT NULL DEFAULT true,
  created_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE TABLE chat_mensaje (
  id          UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   UUID         NOT NULL REFERENCES tenant(id),
  chat_id     UUID         NOT NULL REFERENCES chat(id) ON DELETE CASCADE,
  autor_tipo  VARCHAR(12)  NOT NULL CHECK (autor_tipo IN ('MENSAJERO','CENTRAL')),
  autor_id    UUID,
  tipo        VARCHAR(10)  NOT NULL DEFAULT 'TEXTO' CHECK (tipo IN ('TEXTO','FOTO','AUDIO','UBICACION')),
  texto       TEXT,
  adjunto_url TEXT,
  enviado_en  TIMESTAMPTZ  NOT NULL DEFAULT now(),
  leido_en    TIMESTAMPTZ
);

-- =====================================================================
-- 15. INTEGRACIONES (ERPbo, QR, WhatsApp, NEXSOL, ATT)
-- =====================================================================

-- Patrón outbox: cada cambio relevante deja un evento que los workers publican
CREATE TABLE outbox_evento (
  id            BIGINT       GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  tipo          VARCHAR(40)  NOT NULL,                 -- 'tracking.creado', 'factura.solicitada'
  agregado_id   UUID         NOT NULL,
  payload       JSONB        NOT NULL,
  procesado_en  TIMESTAMPTZ,
  intentos      SMALLINT     NOT NULL DEFAULT 0,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_outbox_pend ON outbox_evento (created_at) WHERE procesado_en IS NULL;

CREATE TABLE integracion_log (
  id            BIGINT       GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id     UUID         REFERENCES tenant(id),
  sistema       VARCHAR(12)  NOT NULL CHECK (sistema IN ('ERPBO','QR','WHATSAPP','NEXSOL','ATT','MAPS','API_CLIENTE')),
  operacion     VARCHAR(60)  NOT NULL,
  referencia_id UUID,
  solicitud     JSONB,
  respuesta     JSONB,
  http_status   SMALLINT,
  exito         BOOLEAN      NOT NULL,
  duracion_ms   INTEGER,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);

-- Claves de API para clientes integrados (e-commerce)
CREATE TABLE api_key (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  cliente_id    UUID         NOT NULL REFERENCES cliente(id),
  prefijo       VARCHAR(12)  NOT NULL UNIQUE,
  hash          TEXT         NOT NULL,
  webhook_url   TEXT,
  activa        BOOLEAN      NOT NULL DEFAULT true,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  revocada_en   TIMESTAMPTZ
);

-- =====================================================================
-- 12b. MEJORAS INCORPORADAS TRAS COMPARAR CON DHL Y UPS
-- =====================================================================

-- ---------------------------------------------------------------------
-- Red de hubs: plan de tramos de cada guía (origen -> hub -> destino)
-- Los tramos posibles salen de la tabla itinerario.
-- ---------------------------------------------------------------------
CREATE TABLE guia_tramo (
  id                  UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID         NOT NULL REFERENCES tenant(id),
  guia_id             UUID         NOT NULL REFERENCES guia(id) ON DELETE CASCADE,
  orden               SMALLINT     NOT NULL CHECK (orden > 0),
  sucursal_desde_id   UUID         NOT NULL REFERENCES sucursal(id),
  sucursal_hasta_id   UUID         NOT NULL REFERENCES sucursal(id),
  itinerario_id       UUID         REFERENCES itinerario(id),
  despacho_id         UUID         REFERENCES despacho(id),
  estado              VARCHAR(14)  NOT NULL DEFAULT 'PLANIFICADO'
                      CHECK (estado IN ('PLANIFICADO','EN_CURSO','COMPLETADO','REPLANIFICADO','OMITIDO')),
  eta_salida          TIMESTAMPTZ,
  eta_llegada         TIMESTAMPTZ,
  salida_real         TIMESTAMPTZ,
  llegada_real        TIMESTAMPTZ,
  UNIQUE (guia_id, orden),
  CHECK (sucursal_desde_id <> sucursal_hasta_id)
);

-- Camino más corto (en minutos de tránsito) entre dos sucursales sobre la
-- red de itinerarios activos. Devuelve los tramos en orden.
-- Uso: SELECT * FROM fn_plan_tramos('<tenant>', '<origen>', '<destino>');
CREATE OR REPLACE FUNCTION fn_plan_tramos(p_tenant uuid, p_origen uuid, p_destino uuid, p_max_tramos int DEFAULT 4)
RETURNS TABLE (orden int, sucursal_desde_id uuid, sucursal_hasta_id uuid, itinerario_id uuid, minutos int)
LANGUAGE sql STABLE AS $$
  WITH RECURSIVE caminos AS (
    SELECT i.sucursal_destino_id AS nodo,
           ARRAY[i.sucursal_origen_id, i.sucursal_destino_id] AS nodos,
           ARRAY[i.id] AS itinerarios,
           ARRAY[i.minutos_transito] AS tiempos,
           i.minutos_transito AS total
    FROM itinerario i
    WHERE i.tenant_id = p_tenant AND i.activo AND i.sucursal_origen_id = p_origen
    UNION ALL
    SELECT i.sucursal_destino_id,
           c.nodos || i.sucursal_destino_id,
           c.itinerarios || i.id,
           c.tiempos || i.minutos_transito,
           c.total + i.minutos_transito
    FROM caminos c
    JOIN itinerario i ON i.sucursal_origen_id = c.nodo AND i.tenant_id = p_tenant AND i.activo
    WHERE c.nodo <> p_destino
      AND NOT i.sucursal_destino_id = ANY (c.nodos)
      AND cardinality(c.itinerarios) < p_max_tramos
  ),
  mejor AS (
    SELECT * FROM caminos WHERE nodo = p_destino ORDER BY total, cardinality(itinerarios) LIMIT 1
  )
  SELECT g.n::int, m.nodos[g.n], m.nodos[g.n + 1], m.itinerarios[g.n], m.tiempos[g.n]
  FROM mejor m, generate_series(1, cardinality(m.itinerarios)) AS g(n)
  ORDER BY g.n
$$;

-- ---------------------------------------------------------------------
-- Autogestión del destinatario por WhatsApp
-- ---------------------------------------------------------------------

-- Enlace personal enviado por WhatsApp (se guarda solo el hash del token)
CREATE TABLE enlace_destinatario (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  guia_id       UUID         NOT NULL REFERENCES guia(id),
  token_hash    CHAR(64)     NOT NULL UNIQUE,
  celular       VARCHAR(20)  NOT NULL,
  expira_en     TIMESTAMPTZ  NOT NULL,
  usos          INTEGER      NOT NULL DEFAULT 0,
  ultimo_uso    TIMESTAMPTZ,
  revocado      BOOLEAN      NOT NULL DEFAULT false,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE TABLE solicitud_cambio_entrega (
  id                    UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id             UUID          NOT NULL REFERENCES tenant(id),
  guia_id               UUID          NOT NULL REFERENCES guia(id),
  tipo                  VARCHAR(16)   NOT NULL
                        CHECK (tipo IN ('FECHA','DIRECCION','RETIRO_SUCURSAL','AUTORIZADO','INSTRUCCION')),
  canal                 VARCHAR(10)   NOT NULL DEFAULT 'WHATSAPP'
                        CHECK (canal IN ('WHATSAPP','WEB','CALLCENTER')),
  -- Valores nuevos según el tipo
  nueva_fecha           DATE,
  nueva_franja          VARCHAR(6)    CHECK (nueva_franja IN ('MANANA','TARDE')),
  nueva_direccion_id    UUID          REFERENCES direccion(id),
  sucursal_retiro_id    UUID          REFERENCES sucursal(id),
  autorizado_nombre     VARCHAR(150),
  autorizado_doc        VARCHAR(20),
  autorizado_relacion   VARCHAR(40),
  instrucciones         TEXT,
  audio_url             TEXT,
  valores_anteriores    JSONB,                         -- para mostrar "antes -> ahora"
  -- Control
  verificado_otp        BOOLEAN       NOT NULL DEFAULT false,
  recargo               NUMERIC(12,2) NOT NULL DEFAULT 0,
  pago_id               UUID          REFERENCES pago(id),
  estado                VARCHAR(22)   NOT NULL DEFAULT 'APLICADA'
                        CHECK (estado IN ('PENDIENTE_PAGO','PENDIENTE_APROBACION','APLICADA','RECHAZADA','VENCIDA')),
  resuelto_por          UUID          REFERENCES usuario(id),
  resuelto_en           TIMESTAMPTZ,
  motivo_rechazo        TEXT,
  solicitado_en         TIMESTAMPTZ   NOT NULL DEFAULT now(),
  CHECK (tipo <> 'FECHA'           OR nueva_fecha IS NOT NULL),
  CHECK (tipo <> 'DIRECCION'       OR nueva_direccion_id IS NOT NULL),
  CHECK (tipo <> 'RETIRO_SUCURSAL' OR sucursal_retiro_id IS NOT NULL),
  CHECK (tipo <> 'AUTORIZADO'      OR (autorizado_nombre IS NOT NULL AND autorizado_doc IS NOT NULL)),
  CHECK (tipo <> 'INSTRUCCION'     OR coalesce(instrucciones, audio_url) IS NOT NULL)
);
CREATE INDEX ix_cambio_guia ON solicitud_cambio_entrega (tenant_id, guia_id, solicitado_en);

-- Reglas de autogestión aplicadas en la base
CREATE OR REPLACE FUNCTION fn_valida_cambio_destinatario() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE g record; s record;
BEGIN
  SELECT * INTO g FROM guia WHERE id = NEW.guia_id;
  SELECT * INTO s FROM servicio WHERE id = g.servicio_id;

  IF NEW.canal <> 'CALLCENTER' AND NOT g.permite_cambios_destinatario THEN
    RAISE EXCEPTION 'El remitente no permite cambios en la guía %', g.numero;
  END IF;
  IF g.estado IN ('RUT','ENT','DEV','ANU') THEN
    RAISE EXCEPTION 'La guía % ya no admite cambios (estado %)', g.numero, g.estado;
  END IF;
  IF NEW.tipo = 'FECHA' THEN
    IF NOT s.permite_cambio_fecha THEN
      RAISE EXCEPTION 'El servicio % no permite cambiar la fecha', s.codigo;
    END IF;
    IF NEW.nueva_fecha > current_date + s.max_dias_reprogramar + 2 THEN  -- margen por fin de semana; la API valida días hábiles
      RAISE EXCEPTION 'La nueva fecha supera el máximo de % días hábiles', s.max_dias_reprogramar;
    END IF;
  END IF;
  IF NEW.tipo IN ('DIRECCION','RETIRO_SUCURSAL') THEN
    IF NOT s.permite_cambio_lugar THEN
      RAISE EXCEPTION 'El servicio % no permite cambiar el lugar de entrega', s.codigo;
    END IF;
    IF NEW.canal <> 'CALLCENTER' AND NOT NEW.verificado_otp THEN
      RAISE EXCEPTION 'El cambio de lugar requiere verificación por código';
    END IF;
    IF s.cambio_lugar_requiere_aprobacion OR g.asegurado THEN
      NEW.estado := 'PENDIENTE_APROBACION';
    ELSIF NEW.recargo > 0 AND NEW.pago_id IS NULL THEN
      NEW.estado := 'PENDIENTE_PAGO';
    END IF;
  END IF;
  IF NEW.tipo = 'AUTORIZADO' THEN
    IF g.asegurado OR NOT s.permite_autorizado THEN
      RAISE EXCEPTION 'En la guía % solo puede recibir el destinatario', g.numero;
    END IF;
    IF NEW.canal <> 'CALLCENTER' AND NOT NEW.verificado_otp THEN
      RAISE EXCEPTION 'Autorizar a otra persona requiere verificación por código';
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_valida_cambio_destinatario BEFORE INSERT ON solicitud_cambio_entrega
  FOR EACH ROW EXECUTE FUNCTION fn_valida_cambio_destinatario();

-- Respuestas y botones recibidos por WhatsApp (webhook)
CREATE TABLE mensaje_entrante (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  canal           VARCHAR(10)  NOT NULL DEFAULT 'WHATSAPP',
  celular         VARCHAR(20)  NOT NULL,
  guia_id         UUID         REFERENCES guia(id),
  notificacion_id UUID         REFERENCES notificacion(id),
  tipo            VARCHAR(10)  NOT NULL CHECK (tipo IN ('BOTON','TEXTO','AUDIO','UBICACION','IMAGEN')),
  contenido       TEXT,
  payload         JSONB,
  proveedor_id    VARCHAR(100) UNIQUE,
  recibido_en     TIMESTAMPTZ  NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Recargo por combustible con vigencias
-- ---------------------------------------------------------------------
CREATE TABLE recargo_vigencia (
  id            UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID          NOT NULL REFERENCES tenant(id),
  recargo_id    UUID          NOT NULL REFERENCES recargo(id) ON DELETE CASCADE,
  valor         NUMERIC(12,4) NOT NULL,
  vigente_desde DATE          NOT NULL,
  vigente_hasta DATE,
  created_by    UUID,
  CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde),
  -- dos vigencias del mismo recargo no pueden superponerse
  EXCLUDE USING gist (recargo_id WITH =,
                      daterange(vigente_desde, coalesce(vigente_hasta, 'infinity'::date), '[]') WITH &&)
);

-- ---------------------------------------------------------------------
-- Control de excepciones
-- ---------------------------------------------------------------------
CREATE TABLE regla_excepcion (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  codigo          VARCHAR(20)  NOT NULL,
  tipo            VARCHAR(20)  NOT NULL CHECK (tipo IN
                  ('SIN_LECTURA','FUERA_SECUENCIA','FALTANTE_MANIFIESTO','SOBRANTE','RIESGO_SLA',
                   'DANO','CAMBIO_NO_APLICADO','SIN_SINCRONIZAR','BULTO_SIN_GUIA')),
  descripcion     VARCHAR(200) NOT NULL,
  parametros      JSONB        NOT NULL DEFAULT '{}'::jsonb,   -- {"horas":24,"estados":["ALO","HUB"]}
  severidad       VARCHAR(6)   NOT NULL CHECK (severidad IN ('BAJA','MEDIA','ALTA')),
  rol_notificar   VARCHAR(30),
  activa          BOOLEAN      NOT NULL DEFAULT true,
  UNIQUE (tenant_id, codigo)
);

CREATE TABLE excepcion (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  regla_id        UUID         REFERENCES regla_excepcion(id),
  tipo            VARCHAR(20)  NOT NULL,
  severidad       VARCHAR(6)   NOT NULL,
  guia_id         UUID         REFERENCES guia(id),
  pieza_id        UUID         REFERENCES pieza(id),
  manifiesto_id   UUID         REFERENCES manifiesto(id),
  sucursal_id     UUID         REFERENCES sucursal(id),
  detalle         TEXT,
  estado          VARCHAR(10)  NOT NULL DEFAULT 'ABIERTA' CHECK (estado IN ('ABIERTA','EN_GESTION','CERRADA')),
  responsable_id  UUID         REFERENCES usuario(id),
  resolucion      VARCHAR(20)  CHECK (resolucion IN ('ENCONTRADA','REPROGRAMADA','RECLAMO','PERDIDA','FALSA_ALARMA')),
  detectada_en    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  cerrada_en      TIMESTAMPTZ
);
CREATE INDEX ix_excepcion_abierta ON excepcion (tenant_id, estado, severidad) WHERE estado <> 'CERRADA';
-- Una sola excepción abierta por pieza y tipo
CREATE UNIQUE INDEX ux_excepcion_pieza_tipo ON excepcion (pieza_id, tipo) WHERE estado <> 'CERRADA';

-- ---------------------------------------------------------------------
-- Reclamos formales
-- ---------------------------------------------------------------------
CREATE TABLE reclamo (
  id                UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID          NOT NULL REFERENCES tenant(id),
  numero            BIGINT        NOT NULL,
  guia_id           UUID          NOT NULL REFERENCES guia(id),
  cliente_id        UUID          NOT NULL REFERENCES cliente(id),
  tipo              VARCHAR(12)   NOT NULL CHECK (tipo IN ('PERDIDA','DANO','DEMORA','FALTANTE','COBRO')),
  descripcion       TEXT          NOT NULL,
  monto_reclamado   NUMERIC(12,2) NOT NULL DEFAULT 0,
  monto_aprobado    NUMERIC(12,2),
  tope_asegurado    NUMERIC(12,2),                   -- de guia_seguro si es Valioso
  estado            VARCHAR(12)   NOT NULL DEFAULT 'RECIBIDO'
                    CHECK (estado IN ('RECIBIDO','EN_REVISION','APROBADO','RECHAZADO','PAGADO')),
  plazo_respuesta   DATE          NOT NULL,
  resolucion        TEXT,
  excepcion_id      UUID          REFERENCES excepcion(id),
  datos_pago        JSONB,
  pagado_en         TIMESTAMPTZ,
  created_at        TIMESTAMPTZ   NOT NULL DEFAULT now(),
  created_by        UUID,
  UNIQUE (tenant_id, numero),
  CHECK (monto_aprobado IS NULL OR tope_asegurado IS NULL OR monto_aprobado <= tope_asegurado)
);

CREATE TABLE reclamo_documento (
  id          UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   UUID         NOT NULL REFERENCES tenant(id),
  reclamo_id  UUID         NOT NULL REFERENCES reclamo(id) ON DELETE CASCADE,
  tipo        VARCHAR(10)  NOT NULL CHECK (tipo IN ('FOTO','FACTURA','DOCUMENTO','MENSAJE')),
  url         TEXT,
  texto       TEXT,
  autor_tipo  VARCHAR(10)  NOT NULL CHECK (autor_tipo IN ('CLIENTE','EMPRESA')),
  created_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Re-peso y ajustes de cobro (nota de débito o crédito vía ERPbo)
-- ---------------------------------------------------------------------
CREATE TABLE ajuste_guia (
  id                UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID          NOT NULL REFERENCES tenant(id),
  guia_id           UUID          NOT NULL REFERENCES guia(id),
  pieza_id          UUID          REFERENCES pieza(id),
  tipo              VARCHAR(10)   NOT NULL CHECK (tipo IN ('PESO','MEDIDAS','SERVICIO','RECARGO','OTRO')),
  valor_anterior    JSONB         NOT NULL,          -- {"peso_kg":2.3,"largo_cm":40,...}
  valor_nuevo       JSONB         NOT NULL,
  diferencia_importe NUMERIC(12,2) NOT NULL,         -- positivo = cobrar más
  foto_url          TEXT,
  factura_id        UUID          REFERENCES factura(id),  -- nota emitida por ERPbo
  estado            VARCHAR(10)   NOT NULL DEFAULT 'REGISTRADO'
                    CHECK (estado IN ('REGISTRADO','FACTURADO','ANULADO')),
  registrado_por    UUID          REFERENCES usuario(id),
  registrado_en     TIMESTAMPTZ   NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Custodia de envíos no reclamados o para retiro en sucursal
-- ---------------------------------------------------------------------
CREATE TABLE custodia (
  id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  guia_id         UUID          NOT NULL REFERENCES guia(id),
  sucursal_id     UUID          NOT NULL REFERENCES sucursal(id),
  motivo          VARCHAR(16)   NOT NULL CHECK (motivo IN ('NO_RECLAMADO','RETIRO_SUCURSAL','RETENIDO','RECHAZADO')),
  inicio          TIMESTAMPTZ   NOT NULL DEFAULT now(),
  dias_gratis     SMALLINT      NOT NULL DEFAULT 5,
  tarifa_dia      NUMERIC(12,2) NOT NULL DEFAULT 0,
  vence_en        DATE          NOT NULL,
  accion_al_vencer VARCHAR(10)  NOT NULL DEFAULT 'DEVOLVER' CHECK (accion_al_vencer IN ('DEVOLVER','DESTRUIR','REMATAR')),
  estado          VARCHAR(10)   NOT NULL DEFAULT 'VIGENTE' CHECK (estado IN ('VIGENTE','RETIRADA','DEVUELTA','DESTRUIDA','REMATADA')),
  cerrada_en      TIMESTAMPTZ,
  cargo_cobrado   NUMERIC(12,2)
);
CREATE UNIQUE INDEX ux_custodia_vigente ON custodia (guia_id) WHERE estado = 'VIGENTE';

-- ---------------------------------------------------------------------
-- Seguridad de carga aérea
-- ---------------------------------------------------------------------
CREATE TABLE inspeccion_seguridad (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  guia_id         UUID         REFERENCES guia(id),
  contenedor_id   UUID         REFERENCES contenedor(id),
  metodo          VARCHAR(12)  NOT NULL CHECK (metodo IN ('RAYOS_X','MANUAL','TRAZAS','CANINO')),
  resultado       VARCHAR(18)  NOT NULL CHECK (resultado IN ('APROBADA','RECHAZADA','REQUIERE_APERTURA')),
  inspector_id    UUID         NOT NULL REFERENCES personal(id),
  observaciones   TEXT,
  inspeccionada_en TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (num_nonnulls(guia_id, contenedor_id) = 1)
);

-- Una guía aérea solo se reserva en un vuelo si tiene inspección aprobada
-- o el expedidor es conocido y vigente
CREATE OR REPLACE FUNCTION fn_valida_seguridad_vuelo() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_ok boolean;
BEGIN
  SELECT EXISTS (SELECT 1 FROM inspeccion_seguridad i
                 WHERE i.guia_id = NEW.guia_id AND i.resultado = 'APROBADA')
      OR EXISTS (SELECT 1 FROM guia g JOIN cliente c ON c.id = g.cliente_id
                 WHERE g.id = NEW.guia_id AND c.expedidor_conocido
                   AND (c.expedidor_conocido_vence IS NULL OR c.expedidor_conocido_vence >= current_date))
    INTO v_ok;
  IF NOT v_ok AND NEW.estado IN ('CONFIRMADA','EMBARCADA') THEN
    RAISE EXCEPTION 'La guía no tiene inspección de seguridad aprobada';
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_valida_seguridad_vuelo BEFORE INSERT OR UPDATE OF estado ON vuelo_reserva
  FOR EACH ROW EXECUTE FUNCTION fn_valida_seguridad_vuelo();

-- ---------------------------------------------------------------------
-- Flota: inspección diaria y mantenimiento
-- ---------------------------------------------------------------------
CREATE TABLE inspeccion_vehiculo (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  jornada_id    UUID         NOT NULL REFERENCES jornada(id),
  vehiculo_id   UUID         NOT NULL REFERENCES vehiculo(id),
  checklist     JSONB        NOT NULL,                 -- {"luces":true,"frenos":true,"llantas":false,...}
  apto          BOOLEAN      NOT NULL,
  observaciones TEXT,
  foto_url      TEXT,
  realizada_en  TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE TABLE mantenimiento_vehiculo (
  id            UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID          NOT NULL REFERENCES tenant(id),
  vehiculo_id   UUID          NOT NULL REFERENCES vehiculo(id),
  tipo          VARCHAR(12)   NOT NULL CHECK (tipo IN ('PREVENTIVO','CORRECTIVO','DOCUMENTO')),
  descripcion   TEXT          NOT NULL,
  km            INTEGER,
  costo         NUMERIC(12,2),
  taller        VARCHAR(120),
  fecha         DATE          NOT NULL,
  proximo_km    INTEGER,
  proxima_fecha DATE
);

-- =====================================================================
-- 14b. ENVÍOS OBSERVADOS Y DIVISIÓN DE GUÍAS
--    El mensajero (en el recojo o al entregar a la oficina) o el operador de
--    LOG (en la recepción) observan un envío mal confeccionado: por ejemplo una
--    caja con baterías declarada como aérea. Se divide la guía: las piezas
--    observadas pasan a una guía nueva, con nuevo número, y se avisa al cliente.
-- =====================================================================

CREATE TABLE observacion_envio (
  id               UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        UUID         NOT NULL REFERENCES tenant(id),
  guia_id          UUID         NOT NULL REFERENCES guia(id),
  pieza_id         UUID         REFERENCES pieza(id),
  origen           VARCHAR(10)  NOT NULL CHECK (origen IN ('MENSAJERO','LOG','MOSTRADOR','CLIENTE')),
  minidespacho_id  UUID         REFERENCES minidespacho(id),
  tipo             VARCHAR(26)  NOT NULL CHECK (tipo IN
                   ('CONTENIDO_SOLO_TERRESTRE','TIPO_ENVIO_INCORRECTO','PESO_O_MEDIDAS','EMBALAJE_INADECUADO',
                    'CONTENIDO_PROHIBIDO','DANADO','OTRO')),
  detalle          TEXT         NOT NULL,
  foto_url         TEXT,
  estado           VARCHAR(10)  NOT NULL DEFAULT 'ABIERTA' CHECK (estado IN ('ABIERTA','RESUELTA','ANULADA')),
  resolucion       VARCHAR(14)  CHECK (resolucion IN ('DIVIDIDA','RECLASIFICADA','SIN_CAMBIO','DEVUELTA','RETENIDA')),
  guia_nueva_id    UUID         REFERENCES guia(id),
  cliente_notificado_en TIMESTAMPTZ,
  reportada_por    UUID         REFERENCES usuario(id),
  reportada_en     TIMESTAMPTZ  NOT NULL DEFAULT now(),
  resuelta_por     UUID         REFERENCES usuario(id),
  resuelta_en      TIMESTAMPTZ
);
CREATE INDEX ix_observacion_abierta ON observacion_envio (tenant_id, estado) WHERE estado = 'ABIERTA';

-- Divide una guía: las piezas indicadas pasan a una guía nueva (opcionalmente
-- con otro tipo de envío, por ejemplo CAJA_TERRESTRE). Ambas guías se
-- renumeran y quedan con tarifa por confirmar y etiquetas por reimprimir.
CREATE OR REPLACE FUNCTION fn_dividir_guia(p_guia uuid, p_piezas uuid[], p_tipo_envio text,
                                           p_motivo text, p_usuario uuid, p_observacion uuid DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE g record; v_new uuid := gen_random_uuid(); v_num bigint; v_sigla text; n_mov int; n_quedan int;
BEGIN
  SELECT * INTO g FROM guia WHERE id = p_guia FOR UPDATE;
  IF g.estado NOT IN ('PRE','RAS','REC','ALO','OBS') THEN
    RAISE EXCEPTION 'La guía % ya salió de origen (estado %); no se puede dividir', g.numero, g.estado;
  END IF;
  SELECT count(*) INTO n_mov FROM pieza WHERE guia_id = p_guia AND id = ANY (p_piezas);
  IF n_mov = 0 OR n_mov <> cardinality(p_piezas) THEN
    RAISE EXCEPTION 'Las piezas indicadas no pertenecen a la guía %', g.numero;
  END IF;
  SELECT count(*) - n_mov INTO n_quedan FROM pieza WHERE guia_id = p_guia;
  IF n_quedan = 0 THEN
    RAISE EXCEPTION 'No se pueden mover todas las piezas; reclasifica la guía completa';
  END IF;

  v_num := fn_siguiente_numero_guia(g.tenant_id);
  SELECT sigla INTO v_sigla FROM tenant WHERE id = g.tenant_id;

  INSERT INTO guia (id, tenant_id, numero, digito_verif, tipo, canal, estado, cliente_id, cliente_usuario_id,
                    direccion_recojo_id, contacto_destino_id, direccion_entrega_id, remitente, destinatario,
                    punto_entrega, zona_entrega_id, servicio_id, sucursal_origen_id, sucursal_destino_id,
                    ciudad_origen_id, ciudad_destino_id, descripcion, total_piezas, modalidad_pago,
                    permite_cambios_destinatario, ventana_solicitada_desde, ventana_solicitada_hasta,
                    guia_origen_id, created_by)
  VALUES (v_new, g.tenant_id, v_num, fn_digito_mod7(v_num), g.tipo, g.canal, g.estado, g.cliente_id, g.cliente_usuario_id,
          g.direccion_recojo_id, g.contacto_destino_id, g.direccion_entrega_id, g.remitente, g.destinatario,
          g.punto_entrega, g.zona_entrega_id, g.servicio_id, g.sucursal_origen_id, g.sucursal_destino_id,
          g.ciudad_origen_id, g.ciudad_destino_id, 'División de la guía ' || g.numero || ': ' || p_motivo, n_mov,
          CASE WHEN g.modalidad_pago = 'COD' THEN 'PREPAGO' ELSE g.modalidad_pago END,
          g.permite_cambios_destinatario, g.ventana_solicitada_desde, g.ventana_solicitada_hasta,
          g.id, p_usuario);

  -- fase 1: mover y dejar números temporales (evita choques de unicidad)
  UPDATE pieza SET guia_id = v_new, tipo_envio = coalesce(p_tipo_envio, tipo_envio),
                   nro_pieza = nro_pieza + 1000, codigo = left(codigo, 26) || '~M'
  WHERE guia_id = p_guia AND id = ANY (p_piezas);
  UPDATE pieza SET nro_pieza = nro_pieza + 1000, codigo = left(codigo, 26) || '~Q'
  WHERE guia_id = p_guia;
  -- fase 2: renumerar ambas guías y marcar etiquetas por reimprimir
  UPDATE pieza p SET nro_pieza = x.rn,
         codigo = v_sigla || '-' || lpad(gg.numero::text, 8, '0') || '-' || x.rn || '/' || x.total,
         etiqueta_impresa = false,
         etiqueta_estado = CASE WHEN p.etiqueta_estado = 'IMPRESA' THEN 'PENDIENTE' ELSE p.etiqueta_estado END
  FROM (SELECT id, guia_id, row_number() OVER (PARTITION BY guia_id ORDER BY nro_pieza) AS rn,
               count(*) OVER (PARTITION BY guia_id) AS total
        FROM pieza WHERE guia_id IN (p_guia, v_new)) x
  JOIN guia gg ON gg.id = x.guia_id
  WHERE p.id = x.id;

  UPDATE guia SET total_piezas = n_quedan, tarifa_confirmada = false WHERE id = p_guia;
  INSERT INTO solicitud_recojo_guia (solicitud_id, guia_id)
  SELECT solicitud_id, v_new FROM solicitud_recojo_guia WHERE guia_id = p_guia;

  INSERT INTO evento_tracking (id, tenant_id, pieza_id, guia_id, estado, ocurrido_en, usuario_id, referencia, descripcion)
  SELECT gen_random_uuid(), g.tenant_id, p.id, v_new, p.estado, now(), p_usuario,
         jsonb_build_object('dividida_de', g.numero, 'motivo', p_motivo),
         'Envío dividido de la guía ' || g.numero
  FROM pieza p WHERE p.guia_id = v_new;

  IF p_observacion IS NOT NULL THEN
    UPDATE observacion_envio SET estado = 'RESUELTA', resolucion = 'DIVIDIDA', guia_nueva_id = v_new,
           resuelta_por = p_usuario, resuelta_en = now()
    WHERE id = p_observacion;
  END IF;
  INSERT INTO outbox_evento (tenant_id, tipo, agregado_id, payload)
  VALUES (g.tenant_id, 'guia.dividida', p_guia,
          jsonb_build_object('guia_original', g.numero, 'guia_nueva', v_num, 'motivo', p_motivo));
  RETURN v_new;
END $$;

-- =====================================================================
-- 14c. CUPONES (forma de pago)
--  SALDO:     monto en Bs que se consume en uno o varios envíos
--  ENVIO:     cubre N envíos completos (opcionalmente de un servicio y hasta X kg)
--  DESCUENTO: rebaja un monto fijo o un porcentaje de un envío (promociones)
-- Un cupón puede ser de cualquier cliente o asignado a un cliente o NIT.
-- =====================================================================

CREATE TABLE cupon (
  id                   UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id            UUID          NOT NULL REFERENCES tenant(id),
  codigo               VARCHAR(20)   NOT NULL CHECK (codigo = upper(codigo) AND codigo ~ '^[A-Z0-9-]{4,20}$'),
  lote                 VARCHAR(30),                        -- emisión masiva: varios códigos del mismo lote
  tipo                 VARCHAR(10)   NOT NULL CHECK (tipo IN ('SALDO','ENVIO','DESCUENTO')),
  valor                NUMERIC(12,2) CHECK (valor > 0),    -- Bs (SALDO, DESCUENTO de monto fijo)
  porcentaje           NUMERIC(5,2)  CHECK (porcentaje > 0 AND porcentaje <= 100),
  envios_incluidos     SMALLINT      CHECK (envios_incluidos > 0),
  servicio_id          UUID          REFERENCES servicio(id),
  peso_max_kg          NUMERIC(10,2),
  monto_minimo         NUMERIC(12,2) NOT NULL DEFAULT 0,
  cliente_id           UUID          REFERENCES cliente(id),   -- NULL = cualquier cliente
  usos_max_por_cliente SMALLINT,
  vigente_desde        DATE          NOT NULL DEFAULT current_date,
  vigente_hasta        DATE,
  estado               VARCHAR(10)   NOT NULL DEFAULT 'ACTIVO' CHECK (estado IN ('ACTIVO','AGOTADO','VENCIDO','ANULADO')),
  -- VENTA: se factura al vender el cupón; los envíos que paga no generan otra factura
  -- USO:   no se facturó al emitirlo; se factura cada envío al usarlo
  -- DESCUENTO: promoción o cortesía; rebaja el monto a facturar del envío
  modo_facturacion     VARCHAR(10)   NOT NULL CHECK (modo_facturacion IN ('VENTA','USO','DESCUENTO')),
  precio_venta         NUMERIC(12,2),                      -- si el cupón se vendió (prepago)
  factura_id           UUID          REFERENCES factura(id),   -- factura de la venta del cupón
  descripcion          VARCHAR(200),
  emitido_por          UUID          REFERENCES usuario(id),
  created_at           TIMESTAMPTZ   NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, codigo),
  CHECK (tipo <> 'SALDO'     OR valor IS NOT NULL),
  CHECK (tipo <> 'ENVIO'     OR envios_incluidos IS NOT NULL),
  CHECK (tipo <> 'DESCUENTO' OR num_nonnulls(valor, porcentaje) = 1),
  CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)
);
ALTER TABLE pago ADD CONSTRAINT fk_pago_cupon FOREIGN KEY (cupon_id) REFERENCES cupon(id);

-- Modo de facturación por defecto: los de saldo o envíos se venden (VENTA);
-- los de descuento son promociones (DESCUENTO). Parámetro de la empresa
-- 'cupon_facturacion' = {"SALDO":"VENTA","ENVIO":"VENTA","DESCUENTO":"DESCUENTO"}
CREATE OR REPLACE FUNCTION fn_cupon_modo_facturacion() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.modo_facturacion IS NULL THEN
    SELECT p.valor ->> NEW.tipo INTO NEW.modo_facturacion
    FROM parametro p WHERE p.tenant_id = NEW.tenant_id AND p.clave = 'cupon_facturacion';
    NEW.modo_facturacion := coalesce(NEW.modo_facturacion, CASE NEW.tipo WHEN 'DESCUENTO' THEN 'DESCUENTO' ELSE 'VENTA' END);
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_cupon_modo_facturacion BEFORE INSERT ON cupon FOR EACH ROW EXECUTE FUNCTION fn_cupon_modo_facturacion();

CREATE TABLE cupon_uso (
  id              UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID          NOT NULL REFERENCES tenant(id),
  cupon_id        UUID          NOT NULL REFERENCES cupon(id),
  guia_id         UUID          NOT NULL REFERENCES guia(id),
  cliente_id      UUID          NOT NULL REFERENCES cliente(id),
  monto_aplicado  NUMERIC(12,2) NOT NULL CHECK (monto_aplicado > 0),
  envios_usados   SMALLINT      NOT NULL DEFAULT 0,
  pago_id         UUID          REFERENCES pago(id),
  usado_por       UUID          REFERENCES usuario(id),
  usado_en        TIMESTAMPTZ   NOT NULL DEFAULT now(),
  anulado_en      TIMESTAMPTZ,
  motivo_anulacion TEXT
);
CREATE UNIQUE INDEX ux_cupon_uso_guia ON cupon_uso (guia_id) WHERE anulado_en IS NULL;   -- un cupón por guía

-- Saldo y uso de cada cupón (para ADMIN y para el cliente)
CREATE VIEW v_cupon_saldo WITH (security_invoker = true) AS
SELECT c.tenant_id, c.id AS cupon_id, c.codigo, c.tipo, c.estado, c.cliente_id, c.vigente_hasta,
       count(u.id) FILTER (WHERE u.anulado_en IS NULL)                       AS usos,
       coalesce(sum(u.monto_aplicado) FILTER (WHERE u.anulado_en IS NULL), 0) AS monto_usado,
       CASE c.tipo WHEN 'SALDO' THEN c.valor - coalesce(sum(u.monto_aplicado) FILTER (WHERE u.anulado_en IS NULL), 0) END AS saldo,
       CASE c.tipo WHEN 'ENVIO' THEN c.envios_incluidos - coalesce(sum(u.envios_usados) FILTER (WHERE u.anulado_en IS NULL), 0) END AS envios_restantes
FROM cupon c LEFT JOIN cupon_uso u ON u.cupon_id = c.id
GROUP BY c.id;

-- Aplica un cupón como pago de una guía y devuelve el monto cubierto
CREATE OR REPLACE FUNCTION fn_aplicar_cupon(p_codigo text, p_guia uuid, p_usuario uuid) RETURNS numeric
LANGUAGE plpgsql AS $$
DECLARE g record; c record; v_usado numeric; v_envios int; v_usos_cli int; v_monto numeric; v_pago uuid;
BEGIN
  SELECT * INTO g FROM guia WHERE id = p_guia;
  SELECT * INTO c FROM cupon WHERE tenant_id = g.tenant_id AND codigo = upper(trim(p_codigo)) FOR UPDATE;
  IF c IS NULL THEN RAISE EXCEPTION 'El cupón % no existe', upper(trim(p_codigo)); END IF;
  IF c.estado <> 'ACTIVO' THEN RAISE EXCEPTION 'El cupón % está %', c.codigo, lower(c.estado); END IF;
  IF current_date < c.vigente_desde OR (c.vigente_hasta IS NOT NULL AND current_date > c.vigente_hasta) THEN
    RAISE EXCEPTION 'El cupón % no está vigente', c.codigo;
  END IF;
  IF c.cliente_id IS NOT NULL AND c.cliente_id <> g.cliente_id THEN
    RAISE EXCEPTION 'El cupón % pertenece a otro cliente', c.codigo;
  END IF;
  IF c.servicio_id IS NOT NULL AND c.servicio_id <> g.servicio_id THEN
    RAISE EXCEPTION 'El cupón % no aplica a este servicio', c.codigo;
  END IF;
  IF c.peso_max_kg IS NOT NULL AND coalesce(g.peso_tarifable_kg, 0) > c.peso_max_kg THEN
    RAISE EXCEPTION 'El cupón % cubre envíos de hasta % kg', c.codigo, c.peso_max_kg;
  END IF;
  IF g.importe_total <= 0 OR g.importe_total < c.monto_minimo THEN
    RAISE EXCEPTION 'El envío no alcanza el monto mínimo del cupón (Bs %)', c.monto_minimo;
  END IF;
  SELECT count(*) INTO v_usos_cli FROM cupon_uso
  WHERE cupon_id = c.id AND cliente_id = g.cliente_id AND anulado_en IS NULL;
  IF c.usos_max_por_cliente IS NOT NULL AND v_usos_cli >= c.usos_max_por_cliente THEN
    RAISE EXCEPTION 'Ya usaste el cupón % el máximo de veces permitido', c.codigo;
  END IF;
  SELECT coalesce(sum(monto_aplicado), 0), coalesce(sum(envios_usados), 0) INTO v_usado, v_envios
  FROM cupon_uso WHERE cupon_id = c.id AND anulado_en IS NULL;

  IF c.tipo = 'SALDO' THEN
    v_monto := least(c.valor - v_usado, g.importe_total);
  ELSIF c.tipo = 'ENVIO' THEN
    IF v_envios >= c.envios_incluidos THEN RAISE EXCEPTION 'El cupón % ya no tiene envíos disponibles', c.codigo; END IF;
    v_monto := g.importe_total;
  ELSE
    v_monto := least(coalesce(c.valor, round(g.importe_total * c.porcentaje / 100, 2)), g.importe_total);
  END IF;
  IF v_monto <= 0 THEN RAISE EXCEPTION 'El cupón % no tiene saldo', c.codigo; END IF;

  INSERT INTO pago (tenant_id, cliente_id, guia_id, concepto, medio, importe, estado, cupon_id, referencia_externa, pagado_en, facturable)
  VALUES (g.tenant_id, g.cliente_id, g.id, 'FLETE', 'CUPON', v_monto, 'CONFIRMADO', c.id, c.codigo || ':' || g.numero, now(),
          c.modo_facturacion = 'USO')
  RETURNING id INTO v_pago;
  INSERT INTO cupon_uso (tenant_id, cupon_id, guia_id, cliente_id, monto_aplicado, envios_usados, pago_id, usado_por)
  VALUES (g.tenant_id, c.id, g.id, g.cliente_id, v_monto, CASE WHEN c.tipo = 'ENVIO' THEN 1 ELSE 0 END, v_pago, p_usuario);

  IF (c.tipo = 'SALDO' AND v_usado + v_monto >= c.valor) OR (c.tipo = 'ENVIO' AND v_envios + 1 >= c.envios_incluidos) THEN
    UPDATE cupon SET estado = 'AGOTADO' WHERE id = c.id;
  END IF;
  RETURN v_monto;
END $$;

-- =====================================================================
-- 14d. DOCUMENTOS IMPRESOS
--    Guía en media carta, sticker de pieza 10x15 (o 10x10 en impresora
--    portátil del mensajero), manifiesto y minidespacho en carta, etc.
-- =====================================================================

CREATE TABLE plantilla_impresion (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  documento       VARCHAR(20)  NOT NULL CHECK (documento IN
                  ('GUIA','STICKER','MANIFIESTO','MINIDESPACHO','CONSTANCIA_ENTREGA','COMPROBANTE_COBRO','CUPON')),
  formato         VARCHAR(16)  NOT NULL CHECK (formato IN
                  ('MEDIA_CARTA','CARTA','OFICIO','ETIQUETA_10X15','ETIQUETA_10X10','TERMICA_80MM')),
  copias          SMALLINT     NOT NULL DEFAULT 1 CHECK (copias BETWEEN 1 AND 4),
  configuracion   JSONB        NOT NULL DEFAULT '{}'::jsonb,   -- campos visibles, textos legales, logo
  predeterminada  BOOLEAN      NOT NULL DEFAULT true,
  updated_at      TIMESTAMPTZ
);
CREATE UNIQUE INDEX ux_plantilla_pred ON plantilla_impresion (tenant_id, documento) WHERE predeterminada;

-- Registro de cada impresión y reimpresión (auditoría)
CREATE TABLE impresion (
  id              BIGINT       GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  documento       VARCHAR(20)  NOT NULL,
  referencia_id   UUID         NOT NULL,           -- guía, pieza, manifiesto, minidespacho...
  formato         VARCHAR(16)  NOT NULL,
  copias          SMALLINT     NOT NULL DEFAULT 1,
  es_reimpresion  BOOLEAN      NOT NULL DEFAULT false,
  motivo          VARCHAR(120),
  impreso_por     UUID         REFERENCES usuario(id),
  dispositivo_id  UUID         REFERENCES dispositivo(id),
  sucursal_id     UUID         REFERENCES sucursal(id),
  impreso_en      TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_impresion_ref ON impresion (tenant_id, referencia_id);

-- =====================================================================
-- 14e. DIRECCIONES Y DESTINATARIOS: ELIMINACIÓN Y RESTAURACIÓN
--  * Se eliminan con borrado lógico (deleted_at); las guías conservan su copia.
--  * No se elimina una dirección con recojos pendientes.
--  * Al eliminarla se desactivan sus ventanas de recojo y horarios de recepción;
--    si era la predeterminada, pasa a serlo la más reciente que quede.
--  * Eliminar un destinatario elimina sus direcciones; restaurarlo las restaura.
--  * Una dirección eliminada no se puede usar en guías, recojos ni ventanas nuevas.
-- =====================================================================

CREATE OR REPLACE FUNCTION fn_direccion_antes_eliminar() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE n int;
BEGIN
  IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL THEN
    SELECT count(*) INTO n FROM solicitud_recojo
    WHERE direccion_id = NEW.id AND estado IN ('PUBLICADA','ACEPTADA','ASIGNADA','EN_CURSO');
    IF n > 0 THEN
      RAISE EXCEPTION 'La dirección tiene % recojo(s) pendiente(s); cancélalos o espera a que se completen', n;
    END IF;
    NEW.predeterminada := false;
  ELSIF OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NULL THEN
    NEW.predeterminada := false;            -- se restaura sin desplazar a la predeterminada actual
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_direccion_antes_eliminar BEFORE UPDATE OF deleted_at ON direccion
  FOR EACH ROW EXECUTE FUNCTION fn_direccion_antes_eliminar();

CREATE OR REPLACE FUNCTION fn_direccion_despues_eliminar() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL THEN
    UPDATE ventana_recojo  SET activa = false WHERE direccion_id = NEW.id AND activa;
    UPDATE ventana_entrega SET activa = false WHERE direccion_id = NEW.id AND activa;
    IF OLD.predeterminada THEN
      UPDATE direccion SET predeterminada = true
      WHERE id = (SELECT d.id FROM direccion d
                  WHERE d.deleted_at IS NULL AND d.id <> NEW.id
                    AND ((NEW.contacto_id IS NOT NULL AND d.contacto_id = NEW.contacto_id)
                      OR (NEW.cliente_id IS NOT NULL AND d.cliente_id = NEW.cliente_id
                          AND d.cliente_usuario_id IS NOT DISTINCT FROM NEW.cliente_usuario_id))
                  ORDER BY coalesce(d.updated_at, d.created_at) DESC LIMIT 1);
    END IF;
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER tg_direccion_despues_eliminar AFTER UPDATE OF deleted_at ON direccion
  FOR EACH ROW EXECUTE FUNCTION fn_direccion_despues_eliminar();

-- Eliminar o restaurar un destinatario arrastra sus direcciones
CREATE OR REPLACE FUNCTION fn_contacto_eliminar() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL THEN
    UPDATE direccion SET deleted_at = NEW.deleted_at WHERE contacto_id = NEW.id AND deleted_at IS NULL;
  ELSIF OLD.deleted_at IS NOT NULL AND NEW.deleted_at IS NULL THEN
    UPDATE direccion SET deleted_at = NULL WHERE contacto_id = NEW.id AND deleted_at = OLD.deleted_at;
  END IF;
  RETURN NULL;
END $$;
CREATE TRIGGER tg_contacto_eliminar AFTER UPDATE OF deleted_at ON contacto
  FOR EACH ROW EXECUTE FUNCTION fn_contacto_eliminar();

-- Una dirección eliminada no se usa en registros nuevos
CREATE OR REPLACE FUNCTION fn_exigir_direccion_activa(p_direccion uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
  IF p_direccion IS NOT NULL AND EXISTS (SELECT 1 FROM direccion WHERE id = p_direccion AND deleted_at IS NOT NULL) THEN
    RAISE EXCEPTION 'La dirección fue eliminada; elige otra o restáurala';
  END IF;
END $$;

CREATE OR REPLACE FUNCTION fn_guia_direcciones_activas() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.guia_origen_id IS NOT NULL AND TG_OP = 'INSERT' THEN RETURN NEW; END IF;   -- guía nacida de una división
  IF TG_OP = 'INSERT' OR NEW.direccion_recojo_id IS DISTINCT FROM OLD.direccion_recojo_id THEN
    PERFORM fn_exigir_direccion_activa(NEW.direccion_recojo_id);
  END IF;
  IF TG_OP = 'INSERT' OR NEW.direccion_entrega_id IS DISTINCT FROM OLD.direccion_entrega_id THEN
    PERFORM fn_exigir_direccion_activa(NEW.direccion_entrega_id);
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_guia_direcciones_activas BEFORE INSERT OR UPDATE OF direccion_recojo_id, direccion_entrega_id
  ON guia FOR EACH ROW EXECUTE FUNCTION fn_guia_direcciones_activas();

CREATE OR REPLACE FUNCTION fn_ventana_direccion_activa() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.activa THEN PERFORM fn_exigir_direccion_activa(NEW.direccion_id); END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_ventana_recojo_direccion BEFORE INSERT OR UPDATE OF direccion_id, activa
  ON ventana_recojo FOR EACH ROW EXECUTE FUNCTION fn_ventana_direccion_activa();
CREATE TRIGGER tg_ventana_entrega_direccion BEFORE INSERT OR UPDATE OF direccion_id, activa
  ON ventana_entrega FOR EACH ROW EXECUTE FUNCTION fn_ventana_direccion_activa();

CREATE OR REPLACE FUNCTION fn_cambio_direccion_activa() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  PERFORM fn_exigir_direccion_activa(NEW.nueva_direccion_id);
  RETURN NEW;
END $$;
CREATE TRIGGER tg_cambio_direccion_activa BEFORE INSERT ON solicitud_cambio_entrega
  FOR EACH ROW EXECUTE FUNCTION fn_cambio_direccion_activa();

-- =====================================================================
-- 14f. SUCURSALES PEQUEÑAS: MOSTRADOR MÓVIL, TALONARIOS, IMPORTACIÓN
--    Para sucursales o agencias que hoy hacen el manifiesto a mano o en Excel:
--    * mostrador móvil en un celular (canal MOSTRADOR_MOVIL, funciona sin red);
--    * talonarios de guías prenumeradas (canal TALONARIO);
--    * importación del manifiesto desde Excel o foto como transición;
--    * regla "sin guía no viaja": los bultos sin registro se retienen;
--    * indicador de registro en origen y comisión solo por guías registradas.
-- =====================================================================

CREATE TABLE importacion_manifiesto (
  id              UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  sucursal_id     UUID         NOT NULL REFERENCES sucursal(id),       -- sucursal de origen
  origen          VARCHAR(6)   NOT NULL CHECK (origen IN ('EXCEL','FOTO')),
  archivo_url     TEXT         NOT NULL,
  estado          VARCHAR(12)  NOT NULL DEFAULT 'CARGADO'
                  CHECK (estado IN ('CARGADO','VALIDADO','CON_ERRORES','CONFIRMADO','ANULADO')),
  filas_total     INTEGER      NOT NULL DEFAULT 0,
  filas_validas   INTEGER      NOT NULL DEFAULT 0,
  filas_error     INTEGER      NOT NULL DEFAULT 0,
  guias_creadas   INTEGER      NOT NULL DEFAULT 0,
  creado_por      UUID         REFERENCES usuario(id),
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  confirmado_por  UUID         REFERENCES usuario(id),
  confirmado_en   TIMESTAMPTZ
);

-- Una fila por envío leído del Excel o de la foto. datos sigue la plantilla:
-- {numero_guia?, remitente_doc, remitente_nombre, remitente_celular,
--  destinatario_nombre, destinatario_celular, destinatario_direccion,
--  ciudad_destino (código: LPB, VVI...), servicio (código), piezas, peso_kg,
--  tipo_envio, categoria, modalidad_pago, importe}
CREATE TABLE importacion_fila (
  importacion_id  UUID         NOT NULL REFERENCES importacion_manifiesto(id) ON DELETE CASCADE,
  nro_fila        INTEGER      NOT NULL,
  tenant_id       UUID         NOT NULL REFERENCES tenant(id),
  datos           JSONB        NOT NULL,
  errores         JSONB        NOT NULL DEFAULT '[]'::jsonb,
  estado          VARCHAR(10)  NOT NULL DEFAULT 'PENDIENTE'
                  CHECK (estado IN ('PENDIENTE','VALIDA','ERROR','CREADA','OMITIDA')),
  confianza_ocr   NUMERIC(4,3),                                         -- solo FOTO: 0 a 1
  revisada_por    UUID         REFERENCES usuario(id),                  -- FOTO: confirmación humana obligatoria
  guia_id         UUID         REFERENCES guia(id),
  PRIMARY KEY (importacion_id, nro_fila)
);

-- Valida cada fila y deja los errores legibles para corregir en pantalla
CREATE OR REPLACE FUNCTION fn_importacion_validar(p_importacion uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE f record; v_err jsonb; i record; n_err int := 0; n_ok int := 0;
BEGIN
  SELECT * INTO i FROM importacion_manifiesto WHERE id = p_importacion;
  FOR f IN SELECT * FROM importacion_fila WHERE importacion_id = p_importacion AND estado IN ('PENDIENTE','VALIDA','ERROR') LOOP
    v_err := '[]'::jsonb;
    IF coalesce(f.datos->>'remitente_doc', '') = '' THEN v_err := v_err || '["Falta el carnet o NIT del remitente"]'; END IF;
    IF coalesce(f.datos->>'destinatario_nombre', '') = '' THEN v_err := v_err || '["Falta el nombre del destinatario"]'; END IF;
    IF coalesce(f.datos->>'destinatario_celular', '') !~ '^\+?[0-9]{8,12}$' THEN v_err := v_err || '["Celular del destinatario inválido"]'; END IF;
    IF NOT EXISTS (SELECT 1 FROM ciudad WHERE codigo = upper(f.datos->>'ciudad_destino')) THEN
      v_err := v_err || jsonb_build_array('Ciudad destino desconocida: ' || coalesce(f.datos->>'ciudad_destino', '(vacía)'));
    ELSIF NOT EXISTS (SELECT 1 FROM sucursal s JOIN ciudad c ON c.id = s.ciudad_id
                      WHERE c.codigo = upper(f.datos->>'ciudad_destino') AND s.activa) THEN
      v_err := v_err || '["No hay sucursal activa en la ciudad destino"]';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM servicio WHERE codigo = upper(coalesce(f.datos->>'servicio','STD')) AND activo) THEN
      v_err := v_err || '["Servicio desconocido"]';
    END IF;
    IF coalesce((f.datos->>'piezas')::int, 0) < 1 THEN v_err := v_err || '["Cantidad de piezas inválida"]'; END IF;
    IF coalesce((f.datos->>'peso_kg')::numeric, 0) <= 0 THEN v_err := v_err || '["Peso inválido"]'; END IF;
    IF i.origen = 'FOTO' AND f.revisada_por IS NULL THEN v_err := v_err || '["Fila leída de una foto: falta la revisión de una persona"]'; END IF;
    UPDATE importacion_fila SET errores = v_err,
           estado = CASE WHEN jsonb_array_length(v_err) = 0 THEN 'VALIDA' ELSE 'ERROR' END
    WHERE importacion_id = p_importacion AND nro_fila = f.nro_fila;
    IF jsonb_array_length(v_err) = 0 THEN n_ok := n_ok + 1; ELSE n_err := n_err + 1; END IF;
  END LOOP;
  UPDATE importacion_manifiesto
     SET filas_total = (SELECT count(*) FROM importacion_fila WHERE importacion_id = p_importacion),
         filas_validas = n_ok, filas_error = n_err,
         estado = CASE WHEN n_err = 0 THEN 'VALIDADO' ELSE 'CON_ERRORES' END
  WHERE id = p_importacion;
  RETURN n_err;
END $$;

-- Crea las guías de las filas válidas: el envío queda "Recogido" en la sucursal
-- de origen. Si la fila trae número de talonario, se respeta; si no, se numera.
CREATE OR REPLACE FUNCTION fn_importacion_confirmar(p_importacion uuid, p_usuario uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE i record; f record; v_cli uuid; v_guia uuid; v_num bigint; v_suc_dest uuid; v_ciu_dest uuid;
        v_serv uuid; v_n int; v_peso numeric; v_sigla text; v_ciu_orig uuid; n int := 0; k int;
BEGIN
  SELECT * INTO i FROM importacion_manifiesto WHERE id = p_importacion FOR UPDATE;
  IF i.estado NOT IN ('VALIDADO','CON_ERRORES') THEN
    RAISE EXCEPTION 'La importación debe validarse antes de confirmarla (estado %)', i.estado;
  END IF;
  SELECT sigla INTO v_sigla FROM tenant WHERE id = i.tenant_id;
  SELECT ciudad_id INTO v_ciu_orig FROM sucursal WHERE id = i.sucursal_id;

  FOR f IN SELECT * FROM importacion_fila WHERE importacion_id = p_importacion AND estado = 'VALIDA' ORDER BY nro_fila LOOP
    -- remitente: se busca por carnet o NIT; si no existe, alta inmediata (canal mostrador)
    SELECT id INTO v_cli FROM cliente
    WHERE tenant_id = i.tenant_id AND deleted_at IS NULL
      AND (nro_documento = f.datos->>'remitente_doc' OR nit = f.datos->>'remitente_doc')
    LIMIT 1;
    IF v_cli IS NULL THEN
      INSERT INTO cliente (tenant_id, nombre, tipo_documento, nro_documento, celular, canal_alta, created_by)
      VALUES (i.tenant_id, coalesce(nullif(f.datos->>'remitente_nombre', ''), 'Sin nombre'), 'CI',
              f.datos->>'remitente_doc', f.datos->>'remitente_celular', 'MOSTRADOR', p_usuario)
      RETURNING id INTO v_cli;
    END IF;

    SELECT c.id INTO v_ciu_dest FROM ciudad c WHERE c.codigo = upper(f.datos->>'ciudad_destino');
    SELECT s.id INTO v_suc_dest FROM sucursal s WHERE s.ciudad_id = v_ciu_dest AND s.activa
    ORDER BY (s.tipo = 'OFICINA') DESC, s.abreviatura LIMIT 1;
    SELECT id INTO v_serv FROM servicio WHERE codigo = upper(coalesce(f.datos->>'servicio','STD'));
    v_n := (f.datos->>'piezas')::int;
    v_peso := (f.datos->>'peso_kg')::numeric;
    v_num := coalesce((f.datos->>'numero_guia')::bigint, fn_siguiente_numero_guia(i.tenant_id));
    v_guia := gen_random_uuid();

    INSERT INTO guia (id, tenant_id, numero, digito_verif, canal, estado, cliente_id, remitente, destinatario,
                      servicio_id, sucursal_origen_id, sucursal_destino_id, ciudad_origen_id, ciudad_destino_id,
                      total_piezas, modalidad_pago, importe_total, created_by)
    VALUES (v_guia, i.tenant_id, v_num, fn_digito_mod7(v_num),
            CASE WHEN f.datos ? 'numero_guia' THEN 'TALONARIO' ELSE 'IMPORTACION' END, 'REC', v_cli,
            jsonb_build_object('documento', f.datos->>'remitente_doc', 'nombre', f.datos->>'remitente_nombre',
                               'celular', f.datos->>'remitente_celular'),
            jsonb_build_object('nombre', f.datos->>'destinatario_nombre', 'celular', f.datos->>'destinatario_celular',
                               'direccion', f.datos->>'destinatario_direccion'),
            v_serv, i.sucursal_id, v_suc_dest, v_ciu_orig, v_ciu_dest, v_n,
            upper(coalesce(f.datos->>'modalidad_pago', 'PREPAGO')), coalesce((f.datos->>'importe')::numeric, 0), p_usuario);

    FOR k IN 1..v_n LOOP
      INSERT INTO pieza (tenant_id, guia_id, nro_pieza, codigo, tipo_envio, categoria, peso_kg, estado)
      VALUES (i.tenant_id, v_guia, k, v_sigla || '-' || lpad(v_num::text, 8, '0') || '-' || k || '/' || v_n,
              upper(coalesce(f.datos->>'tipo_envio', 'CAJA_TERRESTRE')), upper(coalesce(f.datos->>'categoria', 'NORMAL')),
              round(v_peso / v_n, 2), 'REC');
    END LOOP;
    INSERT INTO evento_tracking (id, tenant_id, pieza_id, guia_id, estado, ocurrido_en, usuario_id, sucursal_id, referencia)
    SELECT gen_random_uuid(), i.tenant_id, p.id, v_guia, 'REC', now(), p_usuario, i.sucursal_id,
           jsonb_build_object('importacion', p_importacion, 'fila', f.nro_fila)
    FROM pieza p WHERE p.guia_id = v_guia;

    UPDATE importacion_fila SET estado = 'CREADA', guia_id = v_guia
    WHERE importacion_id = p_importacion AND nro_fila = f.nro_fila;
    n := n + 1;
  END LOOP;
  UPDATE importacion_manifiesto SET guias_creadas = guias_creadas + n, confirmado_por = p_usuario, confirmado_en = now(),
         estado = CASE WHEN filas_error = 0 THEN 'CONFIRMADO' ELSE estado END
  WHERE id = p_importacion;
  RETURN n;
END $$;

-- "Sin guía en el sistema, no viaja": bulto recibido sin código del sistema.
-- Queda retenido con una etiqueta provisional hasta que origen lo registre.
CREATE TABLE bulto_sin_guia (
  id                 UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          UUID         NOT NULL REFERENCES tenant(id),
  codigo_provisional VARCHAR(20)  NOT NULL,                           -- SG-000123, se imprime y se pega
  sucursal_origen_id UUID         NOT NULL REFERENCES sucursal(id),  -- quién lo despachó sin registrar
  sucursal_recepcion_id UUID      NOT NULL REFERENCES sucursal(id),
  despacho_id        UUID         REFERENCES despacho(id),
  descripcion        TEXT,
  datos_visibles     JSONB,                                          -- lo escrito en el paquete
  foto_url           TEXT         NOT NULL,
  estado             VARCHAR(12)  NOT NULL DEFAULT 'RETENIDO'
                     CHECK (estado IN ('RETENIDO','REGISTRADO','DEVUELTO')),
  guia_id            UUID         REFERENCES guia(id),               -- guía creada al regularizar
  detectado_por      UUID         REFERENCES usuario(id),
  detectado_en       TIMESTAMPTZ  NOT NULL DEFAULT now(),
  regularizado_en    TIMESTAMPTZ,
  UNIQUE (tenant_id, codigo_provisional),
  CHECK (estado <> 'REGISTRADO' OR guia_id IS NOT NULL)
);

-- Comisión de agencias: solo por guías registradas en origen
CREATE TABLE comision_agencia (
  id                  UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID          NOT NULL REFERENCES tenant(id),
  sucursal_id         UUID          NOT NULL REFERENCES sucursal(id),   -- sucursal tipo AGENCIA
  porcentaje          NUMERIC(5,2)  NOT NULL DEFAULT 0 CHECK (porcentaje BETWEEN 0 AND 100),
  monto_por_guia      NUMERIC(12,2) NOT NULL DEFAULT 0,
  vigente_desde       DATE          NOT NULL DEFAULT current_date,
  vigente_hasta       DATE,
  EXCLUDE USING gist (sucursal_id WITH =, daterange(vigente_desde, coalesce(vigente_hasta, 'infinity'::date), '[]') WITH &&)
);

-- Indicador por sucursal y día: guías registradas en origen frente a bultos que
-- llegaron sin guía (regularizados después en otra sucursal)
CREATE VIEW v_registro_en_origen WITH (security_invoker = true) AS
WITH g AS (
  SELECT g.tenant_id, g.sucursal_origen_id AS sucursal_id, (g.created_at AT TIME ZONE 'America/La_Paz')::date AS fecha,
         count(*) FILTER (WHERE NOT EXISTS (SELECT 1 FROM bulto_sin_guia b WHERE b.guia_id = g.id)) AS en_origen,
         count(*) FILTER (WHERE g.canal = 'MOSTRADOR_MOVIL') AS por_mostrador_movil,
         count(*) FILTER (WHERE g.canal = 'TALONARIO')       AS por_talonario,
         count(*) FILTER (WHERE g.canal = 'IMPORTACION')     AS por_importacion
  FROM guia g GROUP BY 1, 2, 3
), b AS (
  SELECT tenant_id, sucursal_origen_id AS sucursal_id, (detectado_en AT TIME ZONE 'America/La_Paz')::date AS fecha,
         count(*) AS sin_guia
  FROM bulto_sin_guia GROUP BY 1, 2, 3
)
SELECT coalesce(g.tenant_id, b.tenant_id) AS tenant_id, coalesce(g.sucursal_id, b.sucursal_id) AS sucursal_id,
       coalesce(g.fecha, b.fecha) AS fecha,
       coalesce(g.en_origen, 0) AS registradas_en_origen, coalesce(b.sin_guia, 0) AS llegaron_sin_guia,
       coalesce(g.por_mostrador_movil, 0) AS por_mostrador_movil, coalesce(g.por_talonario, 0) AS por_talonario,
       coalesce(g.por_importacion, 0) AS por_importacion,
       round(100.0 * coalesce(g.en_origen, 0) / nullif(coalesce(g.en_origen, 0) + coalesce(b.sin_guia, 0), 0), 1) AS pct_registro_en_origen
FROM g FULL JOIN b ON b.tenant_id = g.tenant_id AND b.sucursal_id = g.sucursal_id AND b.fecha = g.fecha;

-- Comisión por agencia y mes, solo sobre guías registradas en origen
CREATE VIEW v_comision_agencia WITH (security_invoker = true) AS
SELECT g.tenant_id, g.sucursal_origen_id AS sucursal_id, date_trunc('month', g.created_at AT TIME ZONE 'America/La_Paz')::date AS mes,
       count(*) AS guias, sum(g.importe_total) AS ventas,
       round(sum(g.importe_total * c.porcentaje / 100 + c.monto_por_guia), 2) AS comision
FROM guia g
JOIN comision_agencia c ON c.sucursal_id = g.sucursal_origen_id
  AND (g.created_at AT TIME ZONE 'America/La_Paz')::date BETWEEN c.vigente_desde AND coalesce(c.vigente_hasta, 'infinity'::date)
WHERE NOT EXISTS (SELECT 1 FROM bulto_sin_guia b WHERE b.guia_id = g.id)
  AND g.estado <> 'ANU'
GROUP BY 1, 2, 3;

-- =====================================================================
-- 14g. STICKERS PRENUMERADOS, ETIQUETAS MANUALES Y ACTIVOS
--    * Lotes de stickers prenumerados que se mandan a fabricar a una imprenta,
--      divididos en rollos que se asignan a mensajeros o sucursales.
--    * Si falla la impresora: sticker del kit (se escanea y se vincula a la
--      pieza) o, como último recurso, número escrito a mano con foto.
--    * Una pieza con etiqueta manual no se consolida ni se despacha.
--    * Impresoras, lectores y celulares como activos asignados.
-- =====================================================================

-- Código del sticker: SIGLA-E + serie de 9 dígitos + dígito verificador
CREATE OR REPLACE FUNCTION fn_codigo_etiqueta(p_sigla text, p_serie bigint) RETURNS text
LANGUAGE sql IMMUTABLE AS $$
  SELECT upper(p_sigla) || '-E' || lpad(p_serie::text, 9, '0') || '-' || fn_digito_mod7(p_serie)
$$;

-- Devuelve la serie si el código es válido (incluido el dígito verificador); si no, NULL
CREATE OR REPLACE FUNCTION fn_serie_etiqueta(p_codigo text) RETURNS bigint
LANGUAGE plpgsql IMMUTABLE AS $$
DECLARE m text[];
BEGIN
  m := regexp_match(upper(trim(p_codigo)), '^([A-Z]{3})-E([0-9]{9})-([0-9])$');
  IF m IS NULL OR fn_digito_mod7(m[2]::bigint) <> m[3]::int THEN RETURN NULL; END IF;
  RETURN m[2]::bigint;
END $$;

-- Pedido de fabricación a la imprenta
CREATE TABLE lote_etiquetas (
  id                 UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          UUID          NOT NULL REFERENCES tenant(id),
  numero             INTEGER       NOT NULL,
  formato            VARCHAR(8)    NOT NULL CHECK (formato IN ('10X5','10X10','10X15')),
  serie_desde        BIGINT        NOT NULL,
  serie_hasta        BIGINT        NOT NULL,
  cantidad           INTEGER       GENERATED ALWAYS AS ((serie_hasta - serie_desde + 1)::int) STORED,
  por_rollo          INTEGER       NOT NULL DEFAULT 100 CHECK (por_rollo > 0),
  proveedor          VARCHAR(120),                     -- imprenta
  costo_total        NUMERIC(12,2),
  estado             VARCHAR(12)   NOT NULL DEFAULT 'BORRADOR'
                     CHECK (estado IN ('BORRADOR','EN_IMPRENTA','RECIBIDO','ANULADO')),
  archivo_imprenta_url TEXT,                           -- archivo con todos los códigos que se envía a la imprenta
  solicitado_por     UUID          REFERENCES usuario(id),
  enviado_en         TIMESTAMPTZ,
  recibido_en        TIMESTAMPTZ,
  observaciones      TEXT,
  created_at         TIMESTAMPTZ   NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, numero),
  CHECK (serie_hasta >= serie_desde),
  EXCLUDE USING gist (tenant_id WITH =, int8range(serie_desde, serie_hasta, '[]') WITH &&)   -- series sin superposición
);

-- Siguiente serie libre para un lote nuevo
CREATE OR REPLACE FUNCTION fn_siguiente_serie_etiquetas(p_tenant uuid) RETURNS bigint
LANGUAGE sql STABLE AS $$
  SELECT coalesce(max(serie_hasta), 0) + 1 FROM lote_etiquetas WHERE tenant_id = p_tenant
$$;

CREATE TABLE rollo_etiquetas (
  id             UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      UUID         NOT NULL REFERENCES tenant(id),
  lote_id        UUID         NOT NULL REFERENCES lote_etiquetas(id),
  codigo         VARCHAR(20)  NOT NULL,                -- L0001-R003, impreso en el núcleo del rollo
  serie_desde    BIGINT       NOT NULL,
  serie_hasta    BIGINT       NOT NULL,
  estado         VARCHAR(12)  NOT NULL DEFAULT 'EN_ALMACEN'
                 CHECK (estado IN ('EN_ALMACEN','ASIGNADO','AGOTADO','PERDIDO','ANULADO')),
  personal_id    UUID         REFERENCES personal(id),  -- mensajero que lo lleva
  sucursal_id    UUID         REFERENCES sucursal(id),  -- o sucursal que lo usa en mostrador
  asignado_por   UUID         REFERENCES usuario(id),
  asignado_en    TIMESTAMPTZ,
  UNIQUE (tenant_id, codigo),
  CHECK (serie_hasta >= serie_desde),
  CHECK (estado <> 'ASIGNADO' OR num_nonnulls(personal_id, sucursal_id) >= 1)
);

-- Al recibir el lote de la imprenta, se crean sus rollos
CREATE OR REPLACE FUNCTION fn_lote_recibir(p_lote uuid, p_usuario uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE l record; n int := 0; v_desde bigint;
BEGIN
  SELECT * INTO l FROM lote_etiquetas WHERE id = p_lote FOR UPDATE;
  IF l.estado NOT IN ('BORRADOR','EN_IMPRENTA') THEN RAISE EXCEPTION 'El lote % ya fue recibido o anulado', l.numero; END IF;
  v_desde := l.serie_desde;
  WHILE v_desde <= l.serie_hasta LOOP
    n := n + 1;
    INSERT INTO rollo_etiquetas (tenant_id, lote_id, codigo, serie_desde, serie_hasta)
    VALUES (l.tenant_id, l.id, 'L' || lpad(l.numero::text, 4, '0') || '-R' || lpad(n::text, 3, '0'),
            v_desde, least(v_desde + l.por_rollo - 1, l.serie_hasta));
    v_desde := v_desde + l.por_rollo;
  END LOOP;
  UPDATE lote_etiquetas SET estado = 'RECIBIDO', recibido_en = now() WHERE id = p_lote;
  RETURN n;
END $$;

-- Contenido del archivo para la imprenta: un código por fila, en orden de rollo
CREATE VIEW v_lote_etiquetas_archivo WITH (security_invoker = true) AS
SELECT l.tenant_id, l.id AS lote_id, l.numero AS lote,
       'L' || lpad(l.numero::text, 4, '0') || '-R' || lpad((((s.serie - l.serie_desde) / l.por_rollo) + 1)::text, 3, '0') AS rollo,
       s.serie, fn_codigo_etiqueta(t.sigla, s.serie) AS codigo
FROM lote_etiquetas l
JOIN tenant t ON t.id = l.tenant_id
CROSS JOIN LATERAL generate_series(l.serie_desde, l.serie_hasta) AS s(serie);

-- Cada sticker usado, vinculado a su pieza
CREATE TABLE etiqueta_uso (
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  serie         BIGINT       NOT NULL,
  codigo        VARCHAR(20)  NOT NULL,
  rollo_id      UUID         NOT NULL REFERENCES rollo_etiquetas(id),
  pieza_id      UUID         NOT NULL REFERENCES pieza(id),
  usado_por     UUID         REFERENCES personal(id),
  usado_en      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  estado        VARCHAR(8)   NOT NULL DEFAULT 'USADA' CHECK (estado IN ('USADA','ANULADA')),
  PRIMARY KEY (tenant_id, serie)
);
CREATE UNIQUE INDEX ux_etiqueta_uso_pieza ON etiqueta_uso (pieza_id) WHERE estado = 'USADA';
CREATE UNIQUE INDEX ux_etiqueta_uso_codigo ON etiqueta_uso (tenant_id, codigo);

-- Pegar un sticker del kit en una pieza: valida el código, que el rollo esté
-- asignado a ese mensajero (o a su sucursal) y que no se haya usado antes
CREATE OR REPLACE FUNCTION fn_usar_etiqueta(p_codigo text, p_pieza uuid, p_personal uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE v_serie bigint; p record; r record; v_codigo text; v_suc uuid; v_usadas int; v_es_suyo boolean;
BEGIN
  v_serie := fn_serie_etiqueta(p_codigo);
  IF v_serie IS NULL THEN RAISE EXCEPTION 'El código % no es válido (revisa el dígito verificador)', p_codigo; END IF;
  SELECT * INTO p FROM pieza WHERE id = p_pieza FOR UPDATE;
  SELECT sucursal_id INTO v_suc FROM personal WHERE id = p_personal;
  SELECT * INTO r FROM rollo_etiquetas
  WHERE tenant_id = p.tenant_id AND v_serie BETWEEN serie_desde AND serie_hasta;
  IF r.id IS NULL THEN RAISE EXCEPTION 'El sticker % no pertenece a ningún lote recibido', p_codigo; END IF;
  -- comparación explícita: con valores vacíos, "¿es suyo?" debe ser NO, nunca "desconocido"
  v_es_suyo := r.estado = 'ASIGNADO'
               AND ((r.personal_id IS NOT NULL AND r.personal_id = p_personal)
                 OR (r.personal_id IS NULL AND r.sucursal_id IS NOT NULL AND v_suc IS NOT NULL AND r.sucursal_id = v_suc));
  IF NOT coalesce(v_es_suyo, false) THEN
    RAISE EXCEPTION 'El sticker % es del rollo %, que no está asignado a ti', p_codigo, r.codigo;
  END IF;
  IF p.etiqueta_estado = 'PRENUMERADA' THEN
    RAISE EXCEPTION 'La pieza % ya tiene el sticker %', p.codigo, p.etiqueta_codigo;
  END IF;
  v_codigo := upper(trim(p_codigo));
  IF EXISTS (SELECT 1 FROM etiqueta_uso WHERE tenant_id = p.tenant_id AND serie = v_serie) THEN
    RAISE EXCEPTION 'El sticker % ya se usó en la pieza %', v_codigo,
      (SELECT pz.codigo FROM etiqueta_uso u JOIN pieza pz ON pz.id = u.pieza_id WHERE u.tenant_id = p.tenant_id AND u.serie = v_serie);
  END IF;
  INSERT INTO etiqueta_uso (tenant_id, serie, codigo, rollo_id, pieza_id, usado_por)
  VALUES (p.tenant_id, v_serie, v_codigo, r.id, p_pieza, p_personal);
  UPDATE pieza SET etiqueta_estado = 'PRENUMERADA', etiqueta_codigo = v_codigo, etiqueta_impresa = true WHERE id = p_pieza;
  UPDATE etiqueta_manual SET regularizada_en = now(), regularizada_por = NULL, forma = 'STICKER_KIT'
  WHERE pieza_id = p_pieza AND regularizada_en IS NULL;
  SELECT count(*) INTO v_usadas FROM etiqueta_uso WHERE rollo_id = r.id;
  IF v_usadas >= r.serie_hasta - r.serie_desde + 1 THEN UPDATE rollo_etiquetas SET estado = 'AGOTADO' WHERE id = r.id; END IF;
  RETURN v_codigo;
END $$;

-- Último recurso: número escrito a mano con marcador, con foto como evidencia
CREATE TABLE etiqueta_manual (
  id                UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID         NOT NULL REFERENCES tenant(id),
  pieza_id          UUID         NOT NULL REFERENCES pieza(id),
  personal_id       UUID         REFERENCES personal(id),
  texto_escrito     VARCHAR(30)  NOT NULL,             -- lo que el mensajero escribió: 12345-6 · 1/2
  foto_url          TEXT         NOT NULL,
  motivo            VARCHAR(20)  NOT NULL DEFAULT 'SIN_IMPRESORA'
                    CHECK (motivo IN ('SIN_IMPRESORA','SIN_PAPEL','IMPRESORA_DANADA','SIN_KIT')),
  creada_en         TIMESTAMPTZ  NOT NULL DEFAULT now(),
  regularizada_en   TIMESTAMPTZ,                       -- sticker definitivo pegado en la oficina
  regularizada_por  UUID         REFERENCES usuario(id),
  forma             VARCHAR(12)  CHECK (forma IN ('IMPRESA','STICKER_KIT'))
);
CREATE UNIQUE INDEX ux_etiqueta_manual_pendiente ON etiqueta_manual (pieza_id) WHERE regularizada_en IS NULL;

-- Registra la etiqueta manual y devuelve el texto que hay que escribir en el paquete
CREATE OR REPLACE FUNCTION fn_etiqueta_manual(p_pieza uuid, p_personal uuid, p_foto text, p_motivo text DEFAULT 'SIN_IMPRESORA')
RETURNS text LANGUAGE plpgsql AS $$
DECLARE p record; g record; v_texto text;
BEGIN
  SELECT * INTO p FROM pieza WHERE id = p_pieza FOR UPDATE;
  SELECT * INTO g FROM guia WHERE id = p.guia_id;
  v_texto := g.numero || '-' || fn_digito_mod7(g.numero) || ' · ' || p.nro_pieza || '/' || g.total_piezas;
  INSERT INTO etiqueta_manual (tenant_id, pieza_id, personal_id, texto_escrito, foto_url, motivo)
  VALUES (p.tenant_id, p_pieza, p_personal, v_texto, p_foto, p_motivo);
  UPDATE pieza SET etiqueta_estado = 'MANUAL' WHERE id = p_pieza;
  RETURN v_texto;
END $$;

-- En la oficina: se imprime y pega el sticker definitivo
CREATE OR REPLACE FUNCTION fn_regularizar_etiqueta(p_pieza uuid, p_usuario uuid) RETURNS void
LANGUAGE plpgsql AS $$
BEGIN
  UPDATE pieza SET etiqueta_estado = 'IMPRESA', etiqueta_impresa = true WHERE id = p_pieza AND etiqueta_estado = 'MANUAL';
  UPDATE etiqueta_manual SET regularizada_en = now(), regularizada_por = p_usuario, forma = 'IMPRESA'
  WHERE pieza_id = p_pieza AND regularizada_en IS NULL;
END $$;

-- Una pieza con etiqueta manual no entra a una saca ni a un manifiesto
CREATE OR REPLACE FUNCTION fn_bloquear_etiqueta_manual() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE v_codigo text;
BEGIN
  IF NEW.pieza_id IS NOT NULL THEN
    SELECT codigo INTO v_codigo FROM pieza WHERE id = NEW.pieza_id AND etiqueta_estado = 'MANUAL';
    IF v_codigo IS NOT NULL THEN
      RAISE EXCEPTION 'La pieza % tiene el número escrito a mano: pega su sticker antes de consolidarla', v_codigo;
    END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER tg_contenedor_sin_etiqueta_manual BEFORE INSERT ON contenedor_pieza
  FOR EACH ROW EXECUTE FUNCTION fn_bloquear_etiqueta_manual();
CREATE TRIGGER tg_manifiesto_sin_etiqueta_manual BEFORE INSERT ON manifiesto_item
  FOR EACH ROW EXECUTE FUNCTION fn_bloquear_etiqueta_manual();

-- Encuentra la pieza que corresponde a un código leído: el del sistema o el de un sticker del kit
CREATE OR REPLACE FUNCTION fn_resolver_codigo(p_tenant uuid, p_codigo text) RETURNS uuid
LANGUAGE sql STABLE AS $$
  SELECT coalesce(
    (SELECT id FROM pieza WHERE tenant_id = p_tenant AND codigo = upper(trim(p_codigo))),
    (SELECT pieza_id FROM etiqueta_uso WHERE tenant_id = p_tenant AND codigo = upper(trim(p_codigo)) AND estado = 'USADA'))
$$;

-- Descarga sin adivinar: busca por los últimos dígitos solo entre las piezas de
-- ese mensajero en ese día (las que registró, recogió o llevó en su minidespacho)
CREATE OR REPLACE FUNCTION fn_buscar_pieza_por_digitos(p_personal uuid, p_fecha date, p_digitos text)
RETURNS TABLE (pieza_id uuid, codigo text, guia int8, remitente text, destinatario text, etiqueta text, foto text)
LANGUAGE sql STABLE AS $$
  WITH mias AS (
    SELECT p.id FROM pieza p JOIN guia g ON g.id = p.guia_id
    WHERE g.created_by = (SELECT usuario_id FROM personal WHERE id = p_personal)
      AND (g.created_at AT TIME ZONE 'America/La_Paz')::date = p_fecha
    UNION
    SELECT mi.pieza_id FROM minidespacho_item mi JOIN minidespacho m ON m.id = mi.minidespacho_id
    WHERE m.personal_id = p_personal AND m.fecha = p_fecha
    UNION
    SELECT p.id FROM pieza p JOIN solicitud_recojo_guia sg ON sg.guia_id = p.guia_id
    JOIN solicitud_recojo r ON r.id = sg.solicitud_id
    WHERE r.aceptada_por = p_personal AND (r.ventana_desde AT TIME ZONE 'America/La_Paz')::date = p_fecha
  )
  SELECT p.id, p.codigo, g.numero, g.remitente->>'nombre', g.destinatario->>'nombre', p.etiqueta_estado,
         (SELECT foto_url FROM etiqueta_manual em WHERE em.pieza_id = p.id ORDER BY creada_en DESC LIMIT 1)
  FROM pieza p JOIN guia g ON g.id = p.guia_id
  WHERE p.id IN (SELECT id FROM mias)
    AND length(regexp_replace(p_digitos, '[^0-9]', '', 'g')) >= 3
    AND (g.numero::text LIKE '%' || regexp_replace(p_digitos, '[^0-9]', '', 'g')
         OR (g.numero::text || fn_digito_mod7(g.numero)) LIKE '%' || regexp_replace(p_digitos, '[^0-9]', '', 'g')
         OR coalesce(p.etiqueta_codigo, '') LIKE '%' || regexp_replace(p_digitos, '[^0-9]', '', 'g') || '%')
  ORDER BY g.numero, p.nro_pieza
$$;

-- Impresoras, lectores, celulares y balanzas como activos asignados
CREATE TABLE activo (
  id            UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID          NOT NULL REFERENCES tenant(id),
  tipo          VARCHAR(10)   NOT NULL CHECK (tipo IN ('IMPRESORA','LECTOR','CELULAR','BALANZA','TABLETA')),
  marca         VARCHAR(40),
  modelo        VARCHAR(60),
  serie         VARCHAR(60)   NOT NULL,
  estado        VARCHAR(14)   NOT NULL DEFAULT 'DISPONIBLE'
                CHECK (estado IN ('DISPONIBLE','ASIGNADO','EN_REPARACION','PERDIDO','BAJA')),
  personal_id   UUID          REFERENCES personal(id),
  sucursal_id   UUID          REFERENCES sucursal(id),
  es_repuesto   BOOLEAN       NOT NULL DEFAULT false,  -- impresora de reserva de la sucursal
  costo         NUMERIC(12,2),
  comprado_en   DATE,
  notas         TEXT,
  UNIQUE (tenant_id, tipo, serie),
  CHECK (estado <> 'ASIGNADO' OR personal_id IS NOT NULL)
);

CREATE TABLE activo_movimiento (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  activo_id     UUID         NOT NULL REFERENCES activo(id),
  tipo          VARCHAR(12)  NOT NULL CHECK (tipo IN ('ASIGNACION','DEVOLUCION','PERDIDA','REPARACION','BAJA')),
  personal_id   UUID         REFERENCES personal(id),
  observacion   TEXT,
  registrado_por UUID        REFERENCES usuario(id),
  ocurrido_en   TIMESTAMPTZ  NOT NULL DEFAULT now()
);

-- Indicador por mensajero y mes: etiquetas manuales, stickers del kit usados e impresoras perdidas
CREATE VIEW v_indicador_etiquetas WITH (security_invoker = true) AS
WITH m AS (
  SELECT tenant_id, personal_id, date_trunc('month', creada_en)::date AS mes, count(*) AS manuales,
         count(*) FILTER (WHERE regularizada_en IS NULL) AS manuales_pendientes
  FROM etiqueta_manual GROUP BY 1, 2, 3
), k AS (
  SELECT tenant_id, usado_por AS personal_id, date_trunc('month', usado_en)::date AS mes, count(*) AS stickers_kit
  FROM etiqueta_uso WHERE estado = 'USADA' GROUP BY 1, 2, 3
), a AS (
  SELECT tenant_id, personal_id, date_trunc('month', ocurrido_en)::date AS mes, count(*) AS equipos_perdidos
  FROM activo_movimiento WHERE tipo = 'PERDIDA' GROUP BY 1, 2, 3
)
SELECT coalesce(m.tenant_id, k.tenant_id, a.tenant_id) AS tenant_id,
       coalesce(m.personal_id, k.personal_id, a.personal_id) AS personal_id,
       coalesce(m.mes, k.mes, a.mes) AS mes,
       coalesce(m.manuales, 0) AS etiquetas_manuales, coalesce(m.manuales_pendientes, 0) AS manuales_pendientes,
       coalesce(k.stickers_kit, 0) AS stickers_kit_usados, coalesce(a.equipos_perdidos, 0) AS equipos_perdidos
FROM m
FULL JOIN k ON k.tenant_id = m.tenant_id AND k.personal_id = m.personal_id AND k.mes = m.mes
FULL JOIN a ON a.tenant_id = coalesce(m.tenant_id, k.tenant_id) AND a.personal_id = coalesce(m.personal_id, k.personal_id)
           AND a.mes = coalesce(m.mes, k.mes);

-- Consumo de cada lote: rollos en almacén, asignados, stickers usados y disponibles
CREATE VIEW v_consumo_etiquetas WITH (security_invoker = true) AS
SELECT l.tenant_id, l.id AS lote_id, l.numero, l.formato, l.estado, l.cantidad,
       count(DISTINCT r.id) AS rollos,
       count(DISTINCT r.id) FILTER (WHERE r.estado = 'EN_ALMACEN') AS rollos_en_almacen,
       count(DISTINCT r.id) FILTER (WHERE r.estado = 'ASIGNADO')   AS rollos_asignados,
       count(DISTINCT r.id) FILTER (WHERE r.estado = 'PERDIDO')    AS rollos_perdidos,
       count(u.serie) AS usados,
       l.cantidad - count(u.serie) AS disponibles
FROM lote_etiquetas l
LEFT JOIN rollo_etiquetas r ON r.lote_id = l.id
LEFT JOIN etiqueta_uso u ON u.rollo_id = r.id AND u.estado = 'USADA'
GROUP BY l.id;

-- =====================================================================
-- 14h. STAGEBOX: CASILLERO INTERNACIONAL (compras en el exterior)
--    El cliente compra en una tienda del exterior y la envía a su casillero en
--    un warehouse (Miami). La empresa consolida, embarca (carga aérea, marítimo
--    o equipaje), pasa aduana, desconsolida en destino y entrega; si el destino
--    es otra ciudad, transfiere el envío a una courrier de la red y el cliente
--    sigue todo el recorrido en un solo rastreo.
--    Cada paquete recibido es una guía de tipo CASILLERO.
-- =====================================================================

CREATE TABLE tipo_cambio (
  tenant_id      UUID          NOT NULL REFERENCES tenant(id),
  fecha          DATE          NOT NULL,
  moneda         CHAR(3)       NOT NULL DEFAULT 'USD',
  compra         NUMERIC(10,4) NOT NULL CHECK (compra > 0),
  venta          NUMERIC(10,4) NOT NULL CHECK (venta > 0),   -- se usa para cobrar en Bs
  PRIMARY KEY (tenant_id, fecha, moneda)
);

-- Tipo de cambio vigente: el último registrado hasta esa fecha
CREATE OR REPLACE FUNCTION fn_tipo_cambio(p_tenant uuid, p_fecha date DEFAULT current_date, p_moneda text DEFAULT 'USD')
RETURNS numeric LANGUAGE sql STABLE AS $$
  SELECT venta FROM tipo_cambio WHERE tenant_id = p_tenant AND moneda = p_moneda AND fecha <= p_fecha
  ORDER BY fecha DESC LIMIT 1
$$;

CREATE TABLE tarifa_casillero (
  id                 UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          UUID          NOT NULL REFERENCES tenant(id),
  nombre             VARCHAR(80)   NOT NULL,
  modalidad          VARCHAR(12)   NOT NULL DEFAULT 'TODAS' CHECK (modalidad IN ('TODAS','AEREO_CARGA','MARITIMO','EQUIPAJE')),
  moneda             CHAR(3)       NOT NULL DEFAULT 'USD',
  precio_kg          NUMERIC(10,2) NOT NULL CHECK (precio_kg > 0),
  minimo_kg          NUMERIC(6,2)  NOT NULL DEFAULT 1,
  redondeo_kg        NUMERIC(4,2)  NOT NULL DEFAULT 0.5,      -- 0,5: se cobra por medio kilo hacia arriba
  cobro_peso         VARCHAR(6)    NOT NULL DEFAULT 'MAYOR' CHECK (cobro_peso IN ('REAL','MAYOR')),   -- MAYOR: real o volumétrico
  factor_volumetrico NUMERIC(8,2)  NOT NULL DEFAULT 6000,
  predeterminada     BOOLEAN       NOT NULL DEFAULT false,
  activa             BOOLEAN       NOT NULL DEFAULT true,
  vigente_desde      DATE          NOT NULL DEFAULT current_date
);
CREATE UNIQUE INDEX ux_tarifa_casillero_pred ON tarifa_casillero (tenant_id) WHERE predeterminada AND activa;

-- Casillero del cliente: su dirección en el warehouse lleva su código (Suite BOX1234)
CREATE TABLE casillero (
  id                  UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID         NOT NULL REFERENCES tenant(id),
  cliente_id          UUID         NOT NULL REFERENCES cliente(id),
  numero              INTEGER      NOT NULL,
  codigo              VARCHAR(12)  GENERATED ALWAYS AS ('BOX' || numero) STORED,
  warehouse_id        UUID         NOT NULL REFERENCES sucursal(id),     -- sucursal tipo WAREHOUSE
  sucursal_destino_id UUID         NOT NULL REFERENCES sucursal(id),     -- donde llega en Bolivia (SCZ)
  tarifa_id           UUID         REFERENCES tarifa_casillero(id),      -- tarifa especial del cliente
  estado              VARCHAR(10)  NOT NULL DEFAULT 'ACTIVO' CHECK (estado IN ('ACTIVO','SUSPENDIDO','CERRADO')),
  created_at          TIMESTAMPTZ  NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, numero),
  UNIQUE (tenant_id, cliente_id)
);

-- Aviso del cliente antes de que llegue su compra al warehouse
CREATE TABLE prealerta (
  id                  UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID          NOT NULL REFERENCES tenant(id),
  casillero_id        UUID          NOT NULL REFERENCES casillero(id),
  tienda              VARCHAR(60)   NOT NULL,                  -- Amazon, eBay, Best Buy...
  transportista_ext   VARCHAR(20),                             -- UPS, USPS, FedEx, Amazon
  tracking_externo    VARCHAR(40)   NOT NULL,
  descripcion         TEXT          NOT NULL,
  categoria           VARCHAR(12)   NOT NULL DEFAULT 'NORMAL' REFERENCES categoria_contenido(codigo),
  valor_usd           NUMERIC(12,2) NOT NULL CHECK (valor_usd >= 0),
  factura_url         TEXT,                                    -- factura de compra (la pide la aduana)
  estado              VARCHAR(10)   NOT NULL DEFAULT 'PENDIENTE' CHECK (estado IN ('PENDIENTE','RECIBIDA','CANCELADA')),
  created_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, tracking_externo)
);

-- Embarque internacional: lo que viaja junto del warehouse al destino
CREATE TABLE embarque_internacional (
  id                  UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID          NOT NULL REFERENCES tenant(id),
  numero              INTEGER       NOT NULL,
  modalidad           VARCHAR(12)   NOT NULL CHECK (modalidad IN ('AEREO_CARGA','MARITIMO','EQUIPAJE')),
  warehouse_id        UUID          NOT NULL REFERENCES sucursal(id),
  sucursal_destino_id UUID          NOT NULL REFERENCES sucursal(id),
  documento_transporte VARCHAR(60),                            -- guía aérea, BL o vuelo y pasajero
  transportista       VARCHAR(120),
  despachante         VARCHAR(120),                            -- despachante de aduana
  dui_numero          VARCHAR(40),                             -- declaración única de importación
  salida_en           TIMESTAMPTZ,
  llegada_estimada    TIMESTAMPTZ,
  llegada_real        TIMESTAMPTZ,
  costo_flete_usd     NUMERIC(12,2),
  estado              VARCHAR(12)   NOT NULL DEFAULT 'ABIERTO'
                      CHECK (estado IN ('ABIERTO','CERRADO','EN_TRANSITO','EN_ADUANA','LIBERADO','RECIBIDO','ANULADO')),
  created_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, numero)
);

-- Datos propios de una guía de casillero
CREATE TABLE guia_casillero (
  guia_id            UUID          PRIMARY KEY REFERENCES guia(id) ON DELETE CASCADE,
  tenant_id          UUID          NOT NULL REFERENCES tenant(id),
  casillero_id       UUID          NOT NULL REFERENCES casillero(id),
  prealerta_id       UUID          REFERENCES prealerta(id),
  tracking_externo   VARCHAR(40)   NOT NULL,
  tienda             VARCHAR(60),
  valor_usd          NUMERIC(12,2),
  foto_recepcion_url TEXT,
  peso_real_kg       NUMERIC(10,2) NOT NULL,
  peso_vol_kg        NUMERIC(10,2),
  peso_cobrable_kg   NUMERIC(10,2) NOT NULL,
  tarifa_id          UUID          NOT NULL REFERENCES tarifa_casillero(id),
  importe_usd        NUMERIC(12,2) NOT NULL,
  tipo_cambio        NUMERIC(10,4),
  importe_bob        NUMERIC(12,2),
  embarque_id        UUID          REFERENCES embarque_internacional(id),
  recibido_en        TIMESTAMPTZ   NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, tracking_externo)
);
CREATE INDEX ix_guia_casillero_embarque ON guia_casillero (embarque_id);

-- Paquetes que llegan al warehouse sin pre-alerta ni casillero reconocible
CREATE TABLE paquete_sin_identificar (
  id                UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id         UUID          NOT NULL REFERENCES tenant(id),
  warehouse_id      UUID          NOT NULL REFERENCES sucursal(id),
  tracking_externo  VARCHAR(40)   NOT NULL,
  nombre_etiqueta   VARCHAR(150),                              -- lo que dice la etiqueta del paquete
  peso_kg           NUMERIC(10,2),
  foto_url          TEXT          NOT NULL,
  estado            VARCHAR(12)   NOT NULL DEFAULT 'PENDIENTE' CHECK (estado IN ('PENDIENTE','IDENTIFICADO','DEVUELTO')),
  guia_id           UUID          REFERENCES guia(id),
  recibido_en       TIMESTAMPTZ   NOT NULL DEFAULT now()
);

CREATE TABLE documento_aduana (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  embarque_id   UUID         REFERENCES embarque_internacional(id),
  guia_id       UUID         REFERENCES guia(id),
  tipo          VARCHAR(16)  NOT NULL CHECK (tipo IN ('FACTURA_COMPRA','DUI','MANIFIESTO','GUIA_AEREA','BL','PERMISO','OTRO')),
  numero        VARCHAR(60),
  url           TEXT         NOT NULL,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  CHECK (num_nonnulls(embarque_id, guia_id) = 1)
);

-- Recepción en el warehouse: identifica al cliente por la pre-alerta (o por el
-- código BOX de la etiqueta), calcula el peso cobrable y el importe en USD y Bs,
-- crea la guía de casillero y avisa al cliente. Sin identificar: queda en espera.
CREATE OR REPLACE FUNCTION fn_recibir_paquete_casillero(
  p_warehouse uuid, p_tracking text, p_peso numeric, p_largo numeric, p_ancho numeric, p_alto numeric,
  p_foto text, p_usuario uuid, p_codigo_box text DEFAULT NULL, p_nombre_etiqueta text DEFAULT NULL)
RETURNS uuid LANGUAGE plpgsql AS $$
DECLARE w record; pa record; c record; t record; cl record; v_vol numeric; v_cob numeric; v_usd numeric; v_tc numeric;
        v_num bigint; v_guia uuid := gen_random_uuid(); v_sigla text; v_ciu_dest uuid; v_cas uuid;
BEGIN
  SELECT * INTO w FROM sucursal WHERE id = p_warehouse AND tipo = 'WAREHOUSE';
  IF w.id IS NULL THEN RAISE EXCEPTION 'La sucursal indicada no es un warehouse'; END IF;
  -- se resuelve primero el id (puede quedar vacío) y luego se carga el registro,
  -- para no consultar nunca un registro sin asignar
  SELECT * INTO pa FROM prealerta WHERE tenant_id = w.tenant_id AND tracking_externo = upper(trim(p_tracking)) AND estado = 'PENDIENTE';
  v_cas := pa.casillero_id;
  IF v_cas IS NULL AND p_codigo_box IS NOT NULL THEN
    SELECT id INTO v_cas FROM casillero WHERE tenant_id = w.tenant_id AND codigo = upper(trim(p_codigo_box)) AND estado = 'ACTIVO';
  END IF;
  SELECT * INTO c FROM casillero WHERE id = v_cas;
  IF v_cas IS NULL OR c.id IS NULL THEN
    INSERT INTO paquete_sin_identificar (tenant_id, warehouse_id, tracking_externo, nombre_etiqueta, peso_kg, foto_url)
    VALUES (w.tenant_id, p_warehouse, upper(trim(p_tracking)), p_nombre_etiqueta, p_peso, p_foto);
    RETURN NULL;
  END IF;

  SELECT * INTO t FROM tarifa_casillero
  WHERE id = coalesce(c.tarifa_id, (SELECT id FROM tarifa_casillero WHERE tenant_id = w.tenant_id AND predeterminada AND activa));
  IF t.id IS NULL THEN RAISE EXCEPTION 'No hay una tarifa de casillero predeterminada'; END IF;
  v_vol := round(coalesce(p_largo * p_ancho * p_alto / t.factor_volumetrico, 0), 2);
  v_cob := CASE t.cobro_peso WHEN 'REAL' THEN p_peso ELSE greatest(p_peso, v_vol) END;
  v_cob := greatest(t.minimo_kg, ceil(v_cob / t.redondeo_kg) * t.redondeo_kg);
  v_usd := round(v_cob * t.precio_kg, 2);
  v_tc  := fn_tipo_cambio(w.tenant_id);

  SELECT * INTO cl FROM cliente WHERE id = c.cliente_id;
  SELECT sigla INTO v_sigla FROM tenant WHERE id = w.tenant_id;
  SELECT ciudad_id INTO v_ciu_dest FROM sucursal WHERE id = c.sucursal_destino_id;
  PERFORM pg_advisory_xact_lock(hashtext(w.tenant_id::text || ':numero_casillero'));
  SELECT coalesce(max(numero), 0) + 1 INTO v_num FROM guia WHERE tenant_id = w.tenant_id AND tipo = 'CASILLERO';

  INSERT INTO guia (id, tenant_id, numero, digito_verif, tipo, canal, estado, cliente_id, remitente, destinatario,
                    servicio_id, sucursal_origen_id, sucursal_destino_id, ciudad_origen_id, ciudad_destino_id,
                    descripcion, total_piezas, modalidad_pago, importe_total, peso_real_kg, peso_tarifable_kg, created_by)
  VALUES (v_guia, w.tenant_id, v_num, fn_digito_mod7(v_num), 'CASILLERO', 'WAREHOUSE', 'MIA', c.cliente_id,
          jsonb_build_object('nombre', coalesce(pa.tienda, 'Tienda del exterior'), 'tracking', upper(trim(p_tracking))),
          jsonb_build_object('nombre', cl.nombre, 'celular', cl.celular, 'casillero', c.codigo),
          (SELECT id FROM servicio WHERE tenant_id = w.tenant_id AND activo ORDER BY codigo LIMIT 1),
          p_warehouse, c.sucursal_destino_id, w.ciudad_id, v_ciu_dest,
          coalesce(pa.descripcion, 'Paquete para ' || c.codigo), 1, 'COLLECT',
          coalesce(round(v_usd * v_tc, 2), 0), p_peso, v_cob, p_usuario);
  INSERT INTO pieza (tenant_id, guia_id, nro_pieza, codigo, categoria, peso_kg, largo_cm, ancho_cm, alto_cm, estado)
  VALUES (w.tenant_id, v_guia, 1, v_sigla || '-B' || lpad(v_num::text, 8, '0') || '-1/1', coalesce(pa.categoria, 'NORMAL'),
          p_peso, p_largo, p_ancho, p_alto, 'MIA');
  INSERT INTO guia_casillero (guia_id, tenant_id, casillero_id, prealerta_id, tracking_externo, tienda, valor_usd,
                              foto_recepcion_url, peso_real_kg, peso_vol_kg, peso_cobrable_kg, tarifa_id, importe_usd,
                              tipo_cambio, importe_bob)
  VALUES (v_guia, w.tenant_id, c.id, pa.id, upper(trim(p_tracking)), pa.tienda, pa.valor_usd, p_foto, p_peso, v_vol,
          v_cob, t.id, v_usd, v_tc, round(v_usd * v_tc, 2));
  INSERT INTO evento_tracking (id, tenant_id, pieza_id, guia_id, estado, ocurrido_en, usuario_id, sucursal_id)
  SELECT gen_random_uuid(), w.tenant_id, p.id, v_guia, 'MIA', clock_timestamp(), p_usuario, p_warehouse FROM pieza p WHERE p.guia_id = v_guia;
  IF pa.id IS NOT NULL THEN UPDATE prealerta SET estado = 'RECIBIDA' WHERE id = pa.id; END IF;
  INSERT INTO outbox_evento (tenant_id, tipo, agregado_id, payload)
  VALUES (w.tenant_id, 'casillero.recibido', v_guia, jsonb_build_object('casillero', c.codigo, 'peso_cobrable', v_cob, 'importe_usd', v_usd));
  RETURN v_guia;
END $$;

-- Cambia el estado de un embarque y registra el evento en cada paquete
--  EN_TRANSITO -> EMB · EN_ADUANA -> ADU · LIBERADO -> LIB · RECIBIDO -> ARR
CREATE OR REPLACE FUNCTION fn_embarque_cambiar_estado(p_embarque uuid, p_estado text, p_usuario uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE e record; v_evento char(3); v_suc uuid; n int;
BEGIN
  SELECT * INTO e FROM embarque_internacional WHERE id = p_embarque FOR UPDATE;
  v_evento := CASE p_estado WHEN 'EN_TRANSITO' THEN 'EMB' WHEN 'EN_ADUANA' THEN 'ADU'
                            WHEN 'LIBERADO' THEN 'LIB' WHEN 'RECIBIDO' THEN 'ARR' END;
  IF v_evento IS NULL THEN RAISE EXCEPTION 'Estado de embarque no válido: %', p_estado; END IF;
  v_suc := CASE WHEN p_estado = 'EN_TRANSITO' THEN e.warehouse_id ELSE e.sucursal_destino_id END;
  UPDATE embarque_internacional
     SET estado = p_estado,
         salida_en = CASE WHEN p_estado = 'EN_TRANSITO' THEN coalesce(salida_en, now()) ELSE salida_en END,
         llegada_real = CASE WHEN p_estado = 'RECIBIDO' THEN now() ELSE llegada_real END
  WHERE id = p_embarque;
  INSERT INTO evento_tracking (id, tenant_id, pieza_id, guia_id, estado, ocurrido_en, usuario_id, sucursal_id, referencia)
  SELECT gen_random_uuid(), e.tenant_id, p.id, p.guia_id, v_evento, clock_timestamp(), p_usuario, v_suc,
         jsonb_build_object('embarque', e.numero, 'modalidad', e.modalidad)
  FROM guia_casillero gc JOIN pieza p ON p.guia_id = gc.guia_id
  WHERE gc.embarque_id = p_embarque;
  GET DIAGNOSTICS n = ROW_COUNT;
  UPDATE guia SET estado = v_evento WHERE id IN (SELECT guia_id FROM guia_casillero WHERE embarque_id = p_embarque);
  RETURN n;
END $$;

-- ---------------------------------------------------------------------
-- Envío encadenado entre dos empresas de la plataforma (casillero -> courrier)
-- La courrier de destino ofrece un convenio a la empresa de origen, que en
-- la courrier es un cliente corporativo. Cada empresa ve solo lo suyo; el
-- cliente final ve un rastreo unificado con los eventos públicos de ambas.
-- ---------------------------------------------------------------------
CREATE TABLE convenio_interlinea (
  id                   UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_origen_id     UUID         NOT NULL REFERENCES tenant(id),      -- quien envía (casillero)
  tenant_destino_id    UUID         NOT NULL REFERENCES tenant(id),      -- courrier que entrega
  cliente_en_destino_id UUID        NOT NULL REFERENCES cliente(id),     -- la empresa de origen como cliente de la courrier
  servicio_destino_id  UUID         NOT NULL REFERENCES servicio(id),
  ciudades_destino     CHAR(3)[]    NOT NULL,                            -- {CBB,LPB,SRE}
  activo               BOOLEAN      NOT NULL DEFAULT true,
  created_at           TIMESTAMPTZ  NOT NULL DEFAULT now(),
  CHECK (tenant_origen_id <> tenant_destino_id),
  UNIQUE (tenant_origen_id, tenant_destino_id)
);

CREATE TABLE envio_encadenado (
  id                 UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  convenio_id        UUID         NOT NULL REFERENCES convenio_interlinea(id),
  tenant_origen_id   UUID         NOT NULL REFERENCES tenant(id),
  tenant_destino_id  UUID         NOT NULL REFERENCES tenant(id),
  guia_origen_id     UUID         NOT NULL REFERENCES guia(id),
  guia_destino_id    UUID         REFERENCES guia(id),
  destinatario       JSONB        NOT NULL,                              -- nombre, celular, dirección en la ciudad destino
  ciudad_destino     CHAR(3)      NOT NULL,
  piezas             SMALLINT     NOT NULL,
  peso_kg            NUMERIC(10,2) NOT NULL,
  estado             VARCHAR(10)  NOT NULL DEFAULT 'SOLICITADO' CHECK (estado IN ('SOLICITADO','ACEPTADO','RECHAZADO')),
  token_publico      CHAR(32)     NOT NULL UNIQUE DEFAULT encode(gen_random_bytes(16), 'hex'),
  motivo_rechazo     TEXT,
  solicitado_en      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  aceptado_en        TIMESTAMPTZ,
  UNIQUE (guia_origen_id)
);

-- Ambas empresas ven sus convenios y envíos encadenados; nadie más
ALTER TABLE convenio_interlinea ENABLE ROW LEVEL SECURITY;
CREATE POLICY p_partes ON convenio_interlinea
  USING (fn_tenant_actual() IN (tenant_origen_id, tenant_destino_id))
  WITH CHECK (tenant_destino_id = fn_tenant_actual());             -- lo crea la courrier que presta el servicio
ALTER TABLE envio_encadenado ENABLE ROW LEVEL SECURITY;
CREATE POLICY p_partes ON envio_encadenado
  USING (fn_tenant_actual() IN (tenant_origen_id, tenant_destino_id))
  WITH CHECK (fn_tenant_actual() IN (tenant_origen_id, tenant_destino_id));

-- La courrier acepta la solicitud con su propia guía. Escribe en la empresa de
-- origen el evento "En camino a su ciudad" (por eso es SECURITY DEFINER), pero
-- solo si quien llama es la courrier de destino y la guía es suya.
CREATE OR REPLACE FUNCTION fn_aceptar_envio_encadenado(p_envio uuid, p_guia_destino uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE e record; v_tenant uuid := fn_tenant_actual();
BEGIN
  SELECT * INTO e FROM envio_encadenado WHERE id = p_envio FOR UPDATE;
  IF e.id IS NULL OR e.tenant_destino_id IS DISTINCT FROM v_tenant THEN
    RAISE EXCEPTION 'Solo la courrier de destino puede aceptar este envío';
  END IF;
  IF e.estado <> 'SOLICITADO' THEN RAISE EXCEPTION 'El envío ya fue %', lower(e.estado); END IF;
  IF NOT EXISTS (SELECT 1 FROM guia WHERE id = p_guia_destino AND tenant_id = v_tenant) THEN
    RAISE EXCEPTION 'La guía indicada no es de tu empresa';
  END IF;
  UPDATE envio_encadenado SET estado = 'ACEPTADO', guia_destino_id = p_guia_destino, aceptado_en = now() WHERE id = p_envio;
  INSERT INTO evento_tracking (id, tenant_id, pieza_id, guia_id, estado, ocurrido_en, referencia)
  SELECT gen_random_uuid(), e.tenant_origen_id, p.id, e.guia_origen_id, 'TRF', clock_timestamp(),
         jsonb_build_object('envio_encadenado', e.id)
  FROM pieza p WHERE p.guia_id = e.guia_origen_id;
  UPDATE guia SET estado = 'TRF' WHERE id = e.guia_origen_id;
END $$;

-- Rastreo unificado para el cliente final: solo eventos públicos de ambas
-- empresas, sin datos personales. Se consulta con el token del envío.
CREATE OR REPLACE FUNCTION fn_tracking_encadenado(p_token text)
RETURNS TABLE (tramo int, empresa text, estado text, ocurrido_en timestamptz, ciudad text)
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
  WITH e AS (SELECT * FROM envio_encadenado WHERE token_publico = p_token),
  ev AS (
    SELECT 1 AS tramo, eo.tenant_origen_id AS tenant_id, x.estado, x.ocurrido_en, x.sucursal_id, x.id
    FROM e eo JOIN evento_tracking x ON x.guia_id = eo.guia_origen_id
    UNION ALL
    SELECT 2, ed.tenant_destino_id, x.estado, x.ocurrido_en, x.sucursal_id, x.id
    FROM e ed JOIN evento_tracking x ON x.guia_id = ed.guia_destino_id
  ),
  uno AS (   -- un evento por estado y minuto (si la guía tiene varias piezas)
    SELECT DISTINCT ON (ev.tramo, ev.estado, date_trunc('minute', ev.ocurrido_en))
           ev.tramo, ev.tenant_id, ev.estado, ev.ocurrido_en, ev.sucursal_id, ev.id
    FROM ev
    WHERE NOT EXISTS (SELECT 1 FROM evento_tracking z WHERE z.anula_evento_id = ev.id)
    ORDER BY ev.tramo, ev.estado, date_trunc('minute', ev.ocurrido_en), ev.ocurrido_en
  )
  SELECT u.tramo, coalesce(m.nombre_comercial, t.nombre), coalesce(ett.nombre_publico, s.nombre_publico),
         u.ocurrido_en, c.nombre
  FROM uno u
  JOIN tenant t ON t.id = u.tenant_id
  LEFT JOIN marca m ON m.tenant_id = u.tenant_id
  JOIN estado_tracking s ON s.codigo = u.estado
  LEFT JOIN estado_tracking_tenant ett ON ett.tenant_id = u.tenant_id AND ett.estado = u.estado
  LEFT JOIN sucursal su ON su.id = u.sucursal_id
  LEFT JOIN ciudad c ON c.id = su.ciudad_id
  WHERE coalesce(ett.visible_publico, s.visible_publico)
  ORDER BY u.tramo, u.ocurrido_en, s.orden      -- cronológico; ante la misma hora, el orden lógico del estado
$$;

-- =====================================================================
-- 14i. MODO SIMPLIFICADO DE OPERACIÓN
--    Para sucursales que, por presupuesto o tiempo, no escanean ni imprimen:
--    el sobre se rotula a mano con destino y número, los manifiestos se arman
--    solos y la recepción es teórica. Cinco controles mínimos lo mantienen
--    seguro: guía registrada, rótulo con dígito verificador, conteo de bultos
--    en cada traspaso, muestra aleatoria al recibir y prueba de entrega.
--    Si aparecen diferencias, la sucursal pasa a recepción física obligatoria.
-- =====================================================================

-- Parámetros (por empresa, clave 'modo_simplificado'):
--   {"muestra_pct":10, "muestra_min":3, "max_diferencias_30d":2, "dias_fisica_obligatoria":30}
CREATE OR REPLACE FUNCTION fn_param_simplificado(p_tenant uuid, p_clave text, p_defecto int) RETURNS int
LANGUAGE sql STABLE AS $$
  SELECT coalesce((SELECT (valor ->> p_clave)::int FROM parametro WHERE tenant_id = p_tenant AND clave = 'modo_simplificado'), p_defecto)
$$;

-- Rótulo a mano en modo simplificado: devuelve lo que se escribe en el sobre
-- (destino + número + dígito verificador + pieza), por ejemplo "LPZ 12346-5 · 1/1"
CREATE OR REPLACE FUNCTION fn_rotular_pieza(p_pieza uuid, p_usuario uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE p record; g record; v_modo text; v_dest text; v_texto text;
BEGIN
  SELECT * INTO p FROM pieza WHERE id = p_pieza FOR UPDATE;
  SELECT * INTO g FROM guia WHERE id = p.guia_id;
  SELECT modo_operacion INTO v_modo FROM sucursal WHERE id = g.sucursal_origen_id;
  IF v_modo <> 'SIMPLIFICADO' THEN
    RAISE EXCEPTION 'La sucursal opera en modo completo: imprime el sticker o usa uno del kit';
  END IF;
  SELECT abreviatura INTO v_dest FROM sucursal WHERE id = g.sucursal_destino_id;
  v_texto := v_dest || ' ' || g.numero || '-' || fn_digito_mod7(g.numero) || ' · ' || p.nro_pieza || '/' || g.total_piezas;
  UPDATE pieza SET etiqueta_estado = 'ROTULO', etiqueta_codigo = NULL WHERE id = p_pieza;
  RETURN v_texto;
END $$;

-- Manifiestos automáticos: con las guías registradas en la sucursal de origen
-- que aún no viajan, crea un manifiesto por destino final y lo une al despacho
CREATE OR REPLACE FUNCTION fn_manifiestos_automaticos(p_despacho uuid, p_destinos uuid[] DEFAULT NULL, p_usuario uuid DEFAULT NULL)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE d record; v_dest uuid; v_man uuid; v_num bigint; n int := 0;
BEGIN
  SELECT * INTO d FROM despacho WHERE id = p_despacho FOR UPDATE;
  FOR v_dest IN
    SELECT DISTINCT g.sucursal_destino_id FROM guia g JOIN pieza p ON p.guia_id = g.id
    WHERE g.tenant_id = d.tenant_id AND g.sucursal_origen_id = d.sucursal_origen_id
      AND g.estado IN ('REC','ALO') AND p.etiqueta_estado <> 'MANUAL'
      AND (p_destinos IS NULL OR g.sucursal_destino_id = ANY (p_destinos))
      AND NOT EXISTS (SELECT 1 FROM manifiesto_item mi WHERE mi.pieza_id = p.id)
  LOOP
    SELECT coalesce(max(numero), 0) + 1 INTO v_num FROM manifiesto WHERE tenant_id = d.tenant_id;
    INSERT INTO manifiesto (tenant_id, numero, sucursal_origen_id, sucursal_destino_id, estado, emitido_en, emitido_por)
    VALUES (d.tenant_id, v_num, d.sucursal_origen_id, v_dest, 'EMITIDO', now(), p_usuario) RETURNING id INTO v_man;
    INSERT INTO despacho_manifiesto (despacho_id, manifiesto_id, tenant_id) VALUES (p_despacho, v_man, d.tenant_id);
    INSERT INTO manifiesto_item (tenant_id, manifiesto_id, pieza_id)
    SELECT d.tenant_id, v_man, p.id FROM guia g JOIN pieza p ON p.guia_id = g.id
    WHERE g.tenant_id = d.tenant_id AND g.sucursal_origen_id = d.sucursal_origen_id AND g.sucursal_destino_id = v_dest
      AND g.estado IN ('REC','ALO') AND p.etiqueta_estado <> 'MANUAL'
      AND NOT EXISTS (SELECT 1 FROM manifiesto_item mi WHERE mi.pieza_id = p.id);
    n := n + 1;
  END LOOP;
  RETURN n;
END $$;

-- Conteo de bultos en cada traspaso: se escribe cuántos bultos se entregan o
-- reciben; el sistema compara con lo esperado y registra la diferencia
CREATE TABLE conteo_bultos (
  id             UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      UUID         NOT NULL REFERENCES tenant(id),
  traspaso       VARCHAR(12)  NOT NULL CHECK (traspaso IN ('DESPACHO','MINIDESPACHO')),
  referencia_id  UUID         NOT NULL,                              -- despacho o minidespacho
  momento        VARCHAR(8)   NOT NULL CHECK (momento IN ('SALIDA','LLEGADA')),
  sucursal_id    UUID         NOT NULL REFERENCES sucursal(id),      -- donde se contó
  esperado       INTEGER      NOT NULL,
  contado        INTEGER      NOT NULL CHECK (contado >= 0),
  diferencia     INTEGER      GENERATED ALWAYS AS (contado - esperado) STORED,
  contado_por    UUID         REFERENCES usuario(id),
  contado_en     TIMESTAMPTZ  NOT NULL DEFAULT now(),
  UNIQUE (traspaso, referencia_id, momento)
);

CREATE OR REPLACE FUNCTION fn_registrar_conteo(p_traspaso text, p_ref uuid, p_momento text, p_contado int, p_usuario uuid)
RETURNS integer LANGUAGE plpgsql AS $$
DECLARE v_tenant uuid; v_suc uuid; v_esperado int; v_dif int;
BEGIN
  IF p_traspaso = 'DESPACHO' THEN
    SELECT d.tenant_id, CASE p_momento WHEN 'SALIDA' THEN d.sucursal_origen_id ELSE d.sucursal_destino_id END
      INTO v_tenant, v_suc FROM despacho d WHERE d.id = p_ref;
    SELECT count(*) INTO v_esperado FROM despacho_manifiesto dm JOIN manifiesto_item mi ON mi.manifiesto_id = dm.manifiesto_id
    WHERE dm.despacho_id = p_ref;                                        -- cada ítem es un bulto: saca o pieza suelta
  ELSE
    SELECT m.tenant_id, m.sucursal_id INTO v_tenant, v_suc FROM minidespacho m WHERE m.id = p_ref;
    SELECT count(*) INTO v_esperado FROM minidespacho_item WHERE minidespacho_id = p_ref;
  END IF;
  IF v_tenant IS NULL THEN RAISE EXCEPTION 'Traspaso inexistente'; END IF;
  INSERT INTO conteo_bultos (tenant_id, traspaso, referencia_id, momento, sucursal_id, esperado, contado, contado_por)
  VALUES (v_tenant, p_traspaso, p_ref, p_momento, v_suc, v_esperado, p_contado, p_usuario);
  v_dif := p_contado - v_esperado;
  IF v_dif <> 0 THEN
    INSERT INTO excepcion (tenant_id, tipo, severidad, sucursal_id, detalle)
    VALUES (v_tenant, 'CONTEO_DIFERENCIA', 'ALTA', v_suc,
            format('%s %s: se esperaban %s bultos y se contaron %s', lower(p_traspaso), lower(p_momento), v_esperado, p_contado));
    PERFORM fn_evaluar_escalamiento(v_suc);
  END IF;
  RETURN v_dif;
END $$;

-- Muestra aleatoria al recibir un despacho: se verifican algunas piezas al azar
-- escribiendo sus últimos dígitos (no hace falta escanear)
CREATE TABLE muestra_recepcion (
  despacho_id    UUID         NOT NULL REFERENCES despacho(id),
  pieza_id       UUID         NOT NULL REFERENCES pieza(id),
  tenant_id      UUID         NOT NULL REFERENCES tenant(id),
  verificada_en  TIMESTAMPTZ,
  verificada_por UUID         REFERENCES usuario(id),
  PRIMARY KEY (despacho_id, pieza_id)
);

CREATE OR REPLACE FUNCTION fn_despacho_muestra(p_despacho uuid) RETURNS TABLE (pieza text, guia int8, destinatario text)
LANGUAGE plpgsql AS $$
DECLARE d record; v_pct int; v_min int; v_total int; v_n int;
BEGIN
  SELECT * INTO d FROM despacho WHERE id = p_despacho;
  PERFORM fn_exigir_recepcion_permitida(d.sucursal_destino_id, 'ALEATORIA');
  v_pct := fn_param_simplificado(d.tenant_id, 'muestra_pct', 10);
  v_min := fn_param_simplificado(d.tenant_id, 'muestra_min', 3);
  CREATE TEMP TABLE IF NOT EXISTS _candidatas (pieza_id uuid) ON COMMIT DROP;
  TRUNCATE _candidatas;
  INSERT INTO _candidatas
  SELECT coalesce(mi.pieza_id, cp.pieza_id)
  FROM despacho_manifiesto dm JOIN manifiesto_item mi ON mi.manifiesto_id = dm.manifiesto_id
  LEFT JOIN contenedor_pieza cp ON cp.contenedor_id = mi.contenedor_id AND cp.retirada_en IS NULL
  WHERE dm.despacho_id = p_despacho AND coalesce(mi.pieza_id, cp.pieza_id) IS NOT NULL;
  SELECT count(*) INTO v_total FROM _candidatas;
  v_n := least(v_total, greatest(v_min, ceil(v_total * v_pct / 100.0)::int));
  INSERT INTO muestra_recepcion (despacho_id, pieza_id, tenant_id)
  SELECT p_despacho, pieza_id, d.tenant_id FROM _candidatas ORDER BY random() LIMIT v_n
  ON CONFLICT DO NOTHING;
  RETURN QUERY
  SELECT p.codigo::text, g.numero, g.destinatario->>'nombre'
  FROM muestra_recepcion m JOIN pieza p ON p.id = m.pieza_id JOIN guia g ON g.id = p.guia_id
  WHERE m.despacho_id = p_despacho ORDER BY g.numero;
END $$;

-- El operador escribe los últimos dígitos (con o sin el verificador) de una pieza de la muestra
CREATE OR REPLACE FUNCTION fn_verificar_muestra(p_despacho uuid, p_digitos text, p_usuario uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE v_dig text := regexp_replace(p_digitos, '[^0-9]', '', 'g'); v_pieza uuid; v_codigo text; n int;
BEGIN
  IF length(v_dig) < 3 THEN RAISE EXCEPTION 'Escribe al menos 3 dígitos'; END IF;
  SELECT count(*), min(m.pieza_id::text)::uuid INTO n, v_pieza
  FROM muestra_recepcion m JOIN pieza p ON p.id = m.pieza_id JOIN guia g ON g.id = p.guia_id
  WHERE m.despacho_id = p_despacho AND m.verificada_en IS NULL
    AND (g.numero::text LIKE '%' || v_dig OR (g.numero::text || fn_digito_mod7(g.numero)) LIKE '%' || v_dig);
  IF n = 0 THEN RAISE EXCEPTION 'Ninguna pieza pendiente de la muestra termina en %', v_dig; END IF;
  IF n > 1 THEN RAISE EXCEPTION 'Hay % piezas de la muestra que terminan en %: escribe más dígitos', n, v_dig; END IF;
  UPDATE muestra_recepcion SET verificada_en = now(), verificada_por = p_usuario WHERE despacho_id = p_despacho AND pieza_id = v_pieza;
  SELECT codigo INTO v_codigo FROM pieza WHERE id = v_pieza;
  RETURN v_codigo;
END $$;

-- Cierre de la muestra: si falta alguna, el despacho queda con diferencias,
-- debe recibirse en forma física y se evalúa el escalamiento de la sucursal
CREATE OR REPLACE FUNCTION fn_cerrar_muestra(p_despacho uuid, p_usuario uuid) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE d record; n_falta int;
BEGIN
  SELECT * INTO d FROM despacho WHERE id = p_despacho FOR UPDATE;
  SELECT count(*) INTO n_falta FROM muestra_recepcion WHERE despacho_id = p_despacho AND verificada_en IS NULL;
  IF n_falta = 0 THEN RETURN 'MUESTRA_CORRECTA'; END IF;
  UPDATE despacho SET estado = 'CON_DIFERENCIAS' WHERE id = p_despacho;
  INSERT INTO excepcion (tenant_id, tipo, severidad, sucursal_id, detalle)
  VALUES (d.tenant_id, 'MUESTRA_FALLIDA', 'ALTA', d.sucursal_destino_id,
          format('Despacho %s: %s pieza(s) de la muestra no aparecieron; recibir en forma física', d.numero, n_falta));
  PERFORM fn_evaluar_escalamiento(d.sucursal_destino_id);
  RETURN 'PASAR_A_FISICA';
END $$;

-- Escalamiento automático: con más de N diferencias en 30 días, la sucursal
-- queda en recepción física obligatoria durante un período
CREATE OR REPLACE FUNCTION fn_evaluar_escalamiento(p_sucursal uuid) RETURNS boolean
LANGUAGE plpgsql AS $$
DECLARE v_tenant uuid; n int; v_max int; v_dias int;
BEGIN
  SELECT tenant_id INTO v_tenant FROM sucursal WHERE id = p_sucursal;
  v_max  := fn_param_simplificado(v_tenant, 'max_diferencias_30d', 2);
  v_dias := fn_param_simplificado(v_tenant, 'dias_fisica_obligatoria', 30);
  SELECT count(*) INTO n FROM excepcion
  WHERE sucursal_id = p_sucursal AND tipo IN ('CONTEO_DIFERENCIA','MUESTRA_FALLIDA')
    AND detectada_en >= now() - interval '30 days';
  IF n > v_max THEN
    UPDATE sucursal SET recepcion_fisica_hasta = current_date + v_dias,
           motivo_escalamiento = format('%s diferencias en los últimos 30 días (máximo %s)', n, v_max)
    WHERE id = p_sucursal AND (recepcion_fisica_hasta IS NULL OR recepcion_fisica_hasta < current_date + v_dias);
    INSERT INTO outbox_evento (tenant_id, tipo, agregado_id, payload)
    VALUES (v_tenant, 'sucursal.recepcion_fisica_obligatoria', p_sucursal, jsonb_build_object('diferencias', n, 'dias', v_dias));
    RETURN true;
  END IF;
  RETURN false;
END $$;

-- Ubicación por regla: estante = sucursal de origen + último dígito de la guía
-- (por ejemplo SRE-6). Se asigna sin escanear al guardar; el sistema dice dónde buscar.
CREATE OR REPLACE FUNCTION fn_ubicar_por_regla(p_despacho uuid, p_almacen uuid) RETURNS integer
LANGUAGE plpgsql AS $$
DECLARE r record; v_ub uuid; v_cod text; n int := 0; v_tenant uuid;
BEGIN
  SELECT tenant_id INTO v_tenant FROM almacen WHERE id = p_almacen;
  FOR r IN
    SELECT p.id AS pieza_id, so.abreviatura || '-' || right(g.numero::text, 1) AS codigo
    FROM despacho_manifiesto dm JOIN manifiesto_item mi ON mi.manifiesto_id = dm.manifiesto_id
    LEFT JOIN contenedor_pieza cp ON cp.contenedor_id = mi.contenedor_id AND cp.retirada_en IS NULL
    JOIN pieza p ON p.id = coalesce(mi.pieza_id, cp.pieza_id)
    JOIN guia g ON g.id = p.guia_id
    JOIN sucursal so ON so.id = g.sucursal_origen_id
    JOIN manifiesto ma ON ma.id = dm.manifiesto_id
    JOIN almacen al ON al.id = p_almacen AND al.sucursal_id = ma.sucursal_destino_id   -- solo lo que se queda en esta sucursal
    WHERE dm.despacho_id = p_despacho
  LOOP
    SELECT id INTO v_ub FROM ubicacion_almacen WHERE almacen_id = p_almacen AND codigo = r.codigo;
    IF v_ub IS NULL THEN
      INSERT INTO ubicacion_almacen (tenant_id, almacen_id, codigo, tipo, descripcion)
      VALUES (v_tenant, p_almacen, r.codigo, 'ESTANTE', 'Estante por regla: origen y último dígito')
      RETURNING id INTO v_ub;
    END IF;
    UPDATE pieza SET ubicacion_id = v_ub WHERE id = r.pieza_id;
    n := n + 1;
  END LOOP;
  RETURN n;
END $$;

-- Panorama del modo de operación por sucursal
CREATE VIEW v_modo_sucursal WITH (security_invoker = true) AS
SELECT s.tenant_id, s.id AS sucursal_id, s.abreviatura, s.modo_operacion, s.recepcion_fisica_hasta, s.motivo_escalamiento,
       (SELECT count(*) FROM excepcion e WHERE e.sucursal_id = s.id AND e.tipo IN ('CONTEO_DIFERENCIA','MUESTRA_FALLIDA')
          AND e.detectada_en >= now() - interval '30 days') AS diferencias_30d,
       (SELECT count(*) FROM conteo_bultos c WHERE c.sucursal_id = s.id AND c.contado_en >= now() - interval '30 days') AS conteos_30d
FROM sucursal s;

-- =====================================================================
-- 15b. STAGEWEB: SITIO PÚBLICO DE CADA EMPRESA
--    Cada courrier tiene su sitio (inicio, rastreo, cotizador, servicios,
--    sucursales, contáctenos, ingreso al portal del cliente) en un subdominio
--    de la plataforma o en su dominio propio.
-- =====================================================================

CREATE TABLE sitio_web (
  tenant_id        UUID         PRIMARY KEY REFERENCES tenant(id),
  subdominio       VARCHAR(40)  NOT NULL UNIQUE,            -- scb  ->  scb.stagecargo.bo
  dominio_propio   VARCHAR(120) UNIQUE,                     -- www.stagecourier.bo
  titulo           VARCHAR(120) NOT NULL,
  eslogan          VARCHAR(200),
  telefono         VARCHAR(20),
  whatsapp         VARCHAR(20),
  email_contacto   CITEXT,
  direccion        TEXT,
  redes            JSONB        NOT NULL DEFAULT '{}'::jsonb,   -- {"facebook":"...","instagram":"...","tiktok":"..."}
  portada          JSONB        NOT NULL DEFAULT '{}'::jsonb,   -- {"titulo","subtitulo","imagen_url"}
  seo              JSONB        NOT NULL DEFAULT '{}'::jsonb,   -- {"descripcion","palabras","imagen_compartir"}
  publicado        BOOLEAN      NOT NULL DEFAULT false,
  updated_at       TIMESTAMPTZ,
  updated_by       UUID,
  CHECK (subdominio ~ '^[a-z0-9]([a-z0-9-]*[a-z0-9])?$')       -- logo y colores: tabla marca
);

-- Resuelve la empresa a partir del dominio con que se abrió el sitio. Se
-- ejecuta antes de conocer el tenant, por eso es SECURITY DEFINER (no aplica RLS)
-- y solo devuelve el id de un sitio publicado.
CREATE OR REPLACE FUNCTION fn_tenant_por_dominio(p_host text) RETURNS uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
  SELECT s.tenant_id FROM sitio_web s
  WHERE s.publicado
    AND (lower(p_host) = lower(s.dominio_propio)
         OR lower(p_host) = lower('www.' || s.dominio_propio)
         OR lower(p_host) = lower(s.subdominio || '.stagecargo.bo'))
  LIMIT 1
$$;

-- Páginas de contenido: Nosotros, Términos, Privacidad, Artículos prohibidos...
CREATE TABLE pagina_web (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  slug          VARCHAR(60)  NOT NULL CHECK (slug ~ '^[a-z0-9-]+$'),
  tipo          VARCHAR(12)  NOT NULL DEFAULT 'OTRA'
                CHECK (tipo IN ('NOSOTROS','TERMINOS','PRIVACIDAD','PROHIBIDOS','EMBALAJE','OTRA')),
  titulo        VARCHAR(120) NOT NULL,
  contenido     TEXT         NOT NULL,                    -- Markdown
  en_menu       BOOLEAN      NOT NULL DEFAULT false,
  en_pie        BOOLEAN      NOT NULL DEFAULT true,
  orden         SMALLINT     NOT NULL DEFAULT 0,
  publicada     BOOLEAN      NOT NULL DEFAULT false,
  updated_at    TIMESTAMPTZ,
  updated_by    UUID,
  UNIQUE (tenant_id, slug)
);

CREATE TABLE banner_web (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  titulo        VARCHAR(120) NOT NULL,
  texto         VARCHAR(250),
  imagen_url    TEXT         NOT NULL,
  boton_texto   VARCHAR(40),
  boton_enlace  TEXT,
  vigente_desde DATE         NOT NULL DEFAULT current_date,
  vigente_hasta DATE,
  orden         SMALLINT     NOT NULL DEFAULT 0,
  activo        BOOLEAN      NOT NULL DEFAULT true
);

CREATE TABLE pregunta_frecuente (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  categoria     VARCHAR(40)  NOT NULL,                    -- Envíos, Rastreo, Pagos, Seguro, Recojos
  pregunta      VARCHAR(250) NOT NULL,
  respuesta     TEXT         NOT NULL,
  orden         SMALLINT     NOT NULL DEFAULT 0,
  activa        BOOLEAN      NOT NULL DEFAULT true
);

-- Formulario "Contáctenos" y solicitudes de cuenta corporativa del sitio
CREATE TABLE mensaje_contacto (
  id             UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      UUID         NOT NULL REFERENCES tenant(id),
  asunto         VARCHAR(20)  NOT NULL CHECK (asunto IN
                 ('CONSULTA','COTIZACION_EMPRESA','RECLAMO','SUGERENCIA','TRABAJO','OTRO')),
  nombre         VARCHAR(150) NOT NULL,
  empresa        VARCHAR(150),
  nit            VARCHAR(20),
  email          CITEXT,
  celular        VARCHAR(20),
  ciudad_id      UUID         REFERENCES ciudad(id),
  numero_guia    VARCHAR(30),
  mensaje        TEXT         NOT NULL,
  adjunto_url    TEXT,
  acepta_privacidad BOOLEAN   NOT NULL,
  origen         VARCHAR(10)  NOT NULL DEFAULT 'WEB' CHECK (origen IN ('WEB','WHATSAPP','CALLCENTER')),
  estado         VARCHAR(12)  NOT NULL DEFAULT 'NUEVO' CHECK (estado IN ('NUEVO','EN_ATENCION','RESPONDIDO','CERRADO','SPAM')),
  asignado_a     UUID         REFERENCES usuario(id),
  cliente_id     UUID         REFERENCES cliente(id),     -- si se identificó al cliente
  reclamo_id     UUID         REFERENCES reclamo(id),     -- si se convirtió en reclamo formal
  respuesta      TEXT,
  respondido_en  TIMESTAMPTZ,
  ip             INET,
  created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
  CHECK (acepta_privacidad),
  CHECK (coalesce(email::text, celular) IS NOT NULL)      -- al menos un medio para responder
);
CREATE INDEX ix_contacto_bandeja ON mensaje_contacto (tenant_id, estado, created_at DESC);

-- =====================================================================
-- 16. TRIGGERS updated_at Y ROW LEVEL SECURITY (automáticos)
-- =====================================================================

DO $$
DECLARE r record;
BEGIN
  -- updated_at en toda tabla que tenga esa columna
  FOR r IN SELECT table_name FROM information_schema.columns
           WHERE table_schema = 'public' AND column_name = 'updated_at'
  LOOP
    EXECUTE format('CREATE TRIGGER tg_%1$s_updated BEFORE UPDATE ON %1$I
                    FOR EACH ROW EXECUTE FUNCTION fn_set_updated_at()', r.table_name);
  END LOOP;

  -- Aislamiento por empresa en toda tabla con tenant_id (excepto catálogos mixtos)
  FOR r IN SELECT c.table_name, c.is_nullable
           FROM information_schema.columns c
           JOIN information_schema.tables t
             ON t.table_schema = c.table_schema AND t.table_name = c.table_name
           WHERE c.table_schema = 'public' AND c.column_name = 'tenant_id'
             AND t.table_type = 'BASE TABLE'          -- incluye las particiones (posicion_gps_*): también llevan RLS
  LOOP
    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', r.table_name);
    IF r.is_nullable = 'YES' THEN
      -- filas globales (tenant NULL) visibles para todos; las propias solo para su empresa
      EXECUTE format('CREATE POLICY p_tenant ON %I USING (tenant_id IS NULL OR tenant_id = fn_tenant_actual())
                      WITH CHECK (tenant_id = fn_tenant_actual())', r.table_name);
    ELSE
      EXECUTE format('CREATE POLICY p_tenant ON %I USING (tenant_id = fn_tenant_actual())
                      WITH CHECK (tenant_id = fn_tenant_actual())', r.table_name);
    END IF;
  END LOOP;
END $$;

-- La tabla tenant: cada empresa solo se ve a sí misma
ALTER TABLE tenant ENABLE ROW LEVEL SECURITY;
CREATE POLICY p_tenant ON tenant USING (id = fn_tenant_actual());

-- Nota: el propietario de las tablas omite RLS. La API debe conectarse con
-- un rol sin privilegios de propietario (por ejemplo stage_app) y StageBACK
-- con un rol BYPASSRLS separado.

-- =====================================================================
-- 17. VISTAS
-- =====================================================================

-- Tracking público: solo estados visibles y sin datos personales
CREATE VIEW v_tracking_publico WITH (security_barrier = true, security_invoker = true) AS
SELECT g.tenant_id,
       t.sigla || '-' || lpad(g.numero::text, 8, '0') AS numero_guia,
       p.codigo                                     AS pieza,
       e.ocurrido_en,
       coalesce(et.nombre_publico, s.nombre_publico) AS estado,
       c.nombre                                     AS ciudad
FROM evento_tracking e
JOIN pieza p           ON p.id = e.pieza_id
JOIN guia g            ON g.id = e.guia_id
JOIN tenant t          ON t.id = g.tenant_id
JOIN estado_tracking s ON s.codigo = e.estado
LEFT JOIN estado_tracking_tenant et ON et.tenant_id = g.tenant_id AND et.estado = e.estado
LEFT JOIN sucursal su  ON su.id = e.sucursal_id
LEFT JOIN ciudad c     ON c.id = su.ciudad_id
WHERE coalesce(et.visible_publico, s.visible_publico)
  AND e.anula_evento_id IS NULL
  AND NOT EXISTS (SELECT 1 FROM evento_tracking x WHERE x.anula_evento_id = e.id);

-- Indicadores de entrega por día y sucursal destino
CREATE VIEW v_kpi_entregas WITH (security_invoker = true) AS
SELECT g.tenant_id,
       g.sucursal_destino_id,
       (g.entregada_en AT TIME ZONE 'America/La_Paz')::date              AS fecha,
       count(*)                                                          AS entregadas,
       count(*) FILTER (WHERE (g.entregada_en AT TIME ZONE 'America/La_Paz')::date <= g.fecha_estimada) AS a_tiempo,
       count(*) FILTER (WHERE g.intentos_entrega <= 1)                   AS primer_intento,
       round(100.0 * count(*) FILTER (WHERE (g.entregada_en AT TIME ZONE 'America/La_Paz')::date <= g.fecha_estimada) / count(*), 1) AS pct_a_tiempo,
       round(100.0 * count(*) FILTER (WHERE g.intentos_entrega <= 1) / count(*), 1) AS pct_primer_intento
FROM guia g
WHERE g.estado = 'ENT' AND g.entregada_en IS NOT NULL
GROUP BY 1, 2, 3;

-- Revisión de la marca: contraste de cada color sobre blanco y color sugerido
-- para textos y botones cuando no alcanza 4,5 (ADMIN muestra la advertencia)
CREATE VIEW v_marca_accesibilidad WITH (security_invoker = true) AS
SELECT m.tenant_id, c.uso, c.color,
       fn_contraste(c.color)              AS contraste_sobre_blanco,
       fn_contraste(c.color) >= 4.5       AS legible_como_texto,
       fn_color_accesible(c.color)        AS color_para_texto
FROM marca m
CROSS JOIN LATERAL (VALUES ('PRIMARIO', m.color_primario), ('SECUNDARIO', m.color_secundario),
                           ('ACENTO', m.color_acento)) AS c(uso, color)
WHERE c.color IS NOT NULL;

-- Monto a facturar de cada guía: el total menos lo pagado con cupones que no se
-- facturan (ya facturados al venderse, o descuentos)
CREATE VIEW v_guia_por_facturar WITH (security_invoker = true) AS
SELECT g.tenant_id, g.id AS guia_id, g.numero, g.importe_total,
       coalesce(sum(p.importe) FILTER (WHERE NOT p.facturable AND p.estado = 'CONFIRMADO'), 0) AS no_facturable,
       g.importe_total - coalesce(sum(p.importe) FILTER (WHERE NOT p.facturable AND p.estado = 'CONFIRMADO'), 0) AS monto_a_facturar
FROM guia g LEFT JOIN pago p ON p.guia_id = g.id
GROUP BY g.id;

-- Saldo de cuenta corriente por cliente
CREATE VIEW v_saldo_cliente WITH (security_invoker = true) AS
SELECT tenant_id, cliente_id,
       sum(importe)                                             AS saldo,
       sum(importe) FILTER (WHERE vence_en < current_date AND importe > 0) AS vencido
FROM cuenta_corriente_mov
GROUP BY tenant_id, cliente_id;

-- =====================================================================
-- 18. DATOS INICIALES (catálogos globales)
-- =====================================================================

INSERT INTO pais (codigo, nombre, prefijo_tel) VALUES ('BO', 'Bolivia', '+591'), ('US', 'Estados Unidos', '+1');

INSERT INTO ciudad (codigo, nombre, departamento, pais_codigo, centro) VALUES
 ('LPB', 'La Paz',      'La Paz',      'BO', ST_GeogFromText('POINT(-68.1193 -16.4897)')),
 ('VVI', 'Santa Cruz',  'Santa Cruz',  'BO', ST_GeogFromText('POINT(-63.1812 -17.7833)')),
 ('CBB', 'Cochabamba',  'Cochabamba',  'BO', ST_GeogFromText('POINT(-66.1568 -17.3895)')),
 ('SRE', 'Sucre',       'Chuquisaca',  'BO', ST_GeogFromText('POINT(-65.2627 -19.0196)')),
 ('ORU', 'Oruro',       'Oruro',       'BO', ST_GeogFromText('POINT(-67.1150 -17.9647)')),
 ('POI', 'Potosí',      'Potosí',      'BO', ST_GeogFromText('POINT(-65.7539 -19.5836)')),
 ('TJA', 'Tarija',      'Tarija',      'BO', ST_GeogFromText('POINT(-64.7296 -21.5355)')),
 ('TDD', 'Trinidad',    'Beni',        'BO', ST_GeogFromText('POINT(-64.9012 -14.8333)')),
 ('CIJ', 'Cobija',      'Pando',       'BO', ST_GeogFromText('POINT(-68.7692 -11.0267)'));
INSERT INTO ciudad (codigo, nombre, departamento, pais_codigo, zona_horaria, centro) VALUES
 ('MIA', 'Miami', 'Florida', 'US', 'America/New_York', ST_GeogFromText('POINT(-80.1918 25.7617)'));

INSERT INTO tipo_documento (codigo, descripcion) VALUES
 ('CI', 'Cédula de identidad'), ('NIT', 'Número de identificación tributaria'),
 ('PAS', 'Pasaporte'), ('CEX', 'Cédula de extranjero');

INSERT INTO tipo_personal (codigo, descripcion) VALUES
 ('MENSAJERO', 'Mensajero'), ('OPERADOR', 'Operador de almacén'),
 ('SUPERVISOR', 'Supervisor logístico'), ('CENTRALISTA', 'Centralista / call center'),
 ('CAJERO', 'Cajero / cobranzas'), ('MOSTRADOR', 'Atención en mostrador'), ('AGENTE_AIR', 'Agente de carga aérea'),
 ('ADMIN', 'Administrador');

INSERT INTO tipo_transporte (codigo, descripcion, ambito) VALUES
 ('MOTO', 'Motocicleta', 'LOCAL'), ('FURGON', 'Furgoneta', 'LOCAL'),
 ('CAMION', 'Camión', 'TRONCAL'), ('BUS', 'Bus interdepartamental', 'TRONCAL'),
 ('AVION', 'Avión', 'AEREO');

INSERT INTO tipo_carga (codigo, descripcion, restringida, prohibida_aerea) VALUES
 ('DOC', 'Documentos', false, false), ('PAQ', 'Paquete', false, false),
 ('CARGA', 'Carga general', false, false), ('VALOR', 'Valores', true, false),
 ('PEREC', 'Perecible', true, false), ('AVI', 'Animales vivos', true, false),
 ('HUM', 'Restos humanos', true, false), ('PELIG', 'Mercancía peligrosa', true, true),
 ('BATLI', 'Baterías de litio sueltas', true, true), ('AEROS', 'Aerosoles', true, true),
 ('PINTUR', 'Pinturas y solventes', true, true);
INSERT INTO tipo_carga (codigo, descripcion, restringida, prohibida_aerea, prohibida_total) VALUES
 ('INFLAM', 'Líquidos inflamables', true, true, true),
 ('EXPLOS', 'Explosivos y pirotecnia', true, true, true);

INSERT INTO categoria_contenido (codigo, descripcion, admite_aereo, admite_terrestre, aceptada_por_defecto,
   requiere_embalaje_especial, requiere_declaracion, foto_obligatoria_recojo, categoria_seguro,
   peso_minimo_kg, plazo_max_horas, largo_max_aereo_cm, custodia_max_dias, etiqueta, orden) VALUES
 ('NORMAL',      'Normal',            true,  true,  true,  false, false, false, 'GENERAL',     NULL, NULL, NULL, NULL, NULL,          1),
 ('COMESTIBLE',  'Comestibles',       true,  true,  true,  true,  false, false, 'GENERAL',     NULL, NULL, NULL, 3,    'COMESTIBLE',  2),
 ('REFRIGERADO', 'Refrigerados',      true,  true,  true,  true,  false, true,  'GENERAL',     NULL, 24,   NULL, 0,    'REFRIGERADO', 3),
 ('ELECTRONICO', 'Electrónicos',      true,  true,  true,  false, false, true,  'ELECTRONICO', NULL, NULL, NULL, NULL, NULL,          4),
 ('PELIGROSO',   'Peligrosos',        false, true,  true,  true,  true,  true,  'GENERAL',     NULL, NULL, NULL, NULL, 'PELIGROSO',   5),
 ('PESADO',      'Pesado',            false, true,  true,  false, false, false, 'GENERAL',     30,   NULL, NULL, NULL, 'PESADO',      6),
 ('FRAGIL',      'Frágil o vulnerable', true, true, true,  true,  false, true,  'FRAGIL',      NULL, NULL, 120,  NULL, 'FRÁGIL',      7),
 ('ANIMAL_VIVO', 'Animales vivos',    false, false, false, true,  true,  true,  'GENERAL',     NULL, NULL, NULL, 0,    'ANIMAL VIVO', 8);

INSERT INTO tipo_envio (codigo, descripcion, modo_transporte, requiere_dimensiones, peso_maximo_kg) VALUES
 ('SOBRE',          'Sobre',          'AEREO',     false, 1.00),
 ('CAJA_AEREA',     'Caja aérea',     'AEREO',     true,  NULL),
 ('CAJA_TERRESTRE', 'Caja terrestre', 'TERRESTRE', true,  NULL);

INSERT INTO tipo_embalaje (codigo, descripcion, requiere_dimensiones, peso_maximo_kg) VALUES
 ('SOBRE', 'Sobre', false, 1.00), ('CAJA', 'Caja', true, NULL), ('BOLSA', 'Bolsa', true, NULL),
 ('TUBO', 'Tubo', true, NULL), ('PALLET', 'Pallet', true, NULL), ('OTRO', 'Otro', true, NULL);

INSERT INTO estado_tracking (codigo, nombre_interno, nombre_publico, visible_publico, orden, es_final) VALUES
 ('PRE', 'Pre-guía en borrador',                  'Registrado',   false,  10, false),
 ('RAS', 'Recojo solicitado',                     'Por recoger',  true,   20, false),
 ('REC', 'Recogido',                              'Recogido',     true,   30, false),
 ('ALO', 'Recibido en almacén origen',            'En proceso',   true,   40, false),
 ('CON', 'Consolidado en saca o ULD',             'En proceso',   false,  50, false),
 ('DES', 'Despachado',                            'En tránsito',  true,   60, false),
 ('VUE', 'Embarcado en vuelo o vehículo troncal', 'En tránsito',  false,  70, false),
 ('HUB', 'En hub de tránsito',                    'En tránsito',  false,  75, false),
 ('ARR', 'Arribado a ciudad destino',             'En tránsito',  true,   80, false),
 ('ALD', 'Desconsolidado en almacén destino',     'En tránsito',  false,  90, false),
 ('RUT', 'En ruta de entrega',                    'En camino',    true,  100, false),
 ('NEN', 'Intento de entrega fallido',            'Reprogramado', true,  110, false),
 ('ENT', 'Entregado',                             'Entregado',    true,  120, true),
 ('CUS', 'En custodia',                           'En custodia',  true,  125, false),
 ('DEV', 'En devolución al remitente',            'Devolución',   true,  130, false),
 ('ANU', 'Anulado',                               'Anulado',      true,  140, true),
 ('OBS', 'Observado: en revisión en origen',      'En proceso',   true,   35, false),
 ('MIA', 'Recibido en warehouse del exterior',    'En Miami',     true,   12, false),
 ('EMB', 'Embarcado en tránsito internacional',   'En tránsito internacional', true, 61, false),
 ('ADU', 'En aduana',                             'En aduana',    true,   63, false),
 ('LIB', 'Liberado de aduana',                    'Liberado de aduana', true, 65, false),
 ('TRF', 'Transferido a la courrier del interior','En camino a su ciudad', true, 105, false);

INSERT INTO motivo_no_entrega (tenant_id, codigo, descripcion, reprogramable) VALUES
 (NULL, 'AUS',  'Destinatario ausente', true),
 (NULL, 'DIR',  'Dirección incorrecta o incompleta', true),
 (NULL, 'REH',  'Destinatario rechaza el envío', false),
 (NULL, 'COB',  'No paga el monto por cobrar o COD', true),
 (NULL, 'ACC',  'Zona inaccesible o insegura', true),
 (NULL, 'CER',  'Local cerrado', true);

INSERT INTO permiso (codigo, modulo, descripcion) VALUES
 ('guia.crear',        'CLI',       'Registrar pre-guías'),
 ('guia.anular',       'LOG',       'Anular guías antes del despacho'),
 ('tarifa.editar',     'ADMIN',     'Modificar tarifarios y recargos'),
 ('ruta.asignar',      'LOG',       'Asignar tareas y rutas'),
 ('manifiesto.emitir', 'LOG',       'Emitir manifiestos'),
 ('pago.registrar',    'MESSENGER', 'Registrar cobros'),
 ('arqueo.realizar',   'ADMIN',     'Cuadrar caja de mensajeros'),
 ('vuelo.gestionar',   'AIR',       'Gestionar vuelos y reservas'),
 ('empresa.gestionar', 'BACK',      'Alta y configuración de empresas');
