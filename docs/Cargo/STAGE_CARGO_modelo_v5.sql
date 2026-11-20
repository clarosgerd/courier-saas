-- =====================================================================
--  STAGE_CARGO_modelo_v5.sql
--  Ejecutar en una base vacía:  psql -d stage -v ON_ERROR_STOP=1 -f STAGE_CARGO_modelo_v5.sql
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
                  CHECK (tipo_operador IN ('COURRIER','AEROLINEA','MIXTO')),
  prefijo_awb     CHAR(3),                            -- solo aerolíneas
  direccion       TEXT,
  telefono        VARCHAR(20),
  email           CITEXT,
  logo_url        TEXT,
  configuracion   JSONB        NOT NULL DEFAULT '{}'::jsonb,
  activo          BOOLEAN      NOT NULL DEFAULT true,
  created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
  updated_at      TIMESTAMPTZ,
  CHECK (sigla ~ '^[A-Z]{3}$')
);

-- Antes: coumempresasuc
CREATE TABLE sucursal (
  id            UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     UUID         NOT NULL REFERENCES tenant(id),
  abreviatura   VARCHAR(6)   NOT NULL,
  nombre        VARCHAR(80)  NOT NULL,
  tipo          VARCHAR(12)  NOT NULL DEFAULT 'OFICINA'
                CHECK (tipo IN ('OFICINA','HUB','ALMACEN','AEROPUERTO','AGENCIA')),
  ciudad_id     UUID         NOT NULL REFERENCES ciudad(id),
  direccion     TEXT,
  ubicacion     geography(Point, 4326),
  telefono      VARCHAR(20),
  email         CITEXT,
  activa        BOOLEAN      NOT NULL DEFAULT true,
  created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
  created_by    UUID,
  updated_at    TIMESTAMPTZ,
  deleted_at    TIMESTAMPTZ,
  UNIQUE (tenant_id, abreviatura)
);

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
  prohibida_aerea     BOOLEAN      NOT NULL DEFAULT false
);

-- Antes: couttipoembalaje (solo PK)
CREATE TABLE tipo_embalaje (
  codigo               VARCHAR(10)   PRIMARY KEY,     -- SOBRE, CAJA, BOLSA, PALLET, TUBO
  descripcion          VARCHAR(80)   NOT NULL,
  requiere_dimensiones BOOLEAN       NOT NULL DEFAULT true,  -- false en SOBRE: no se piden medidas
  peso_maximo_kg       NUMERIC(10,2)                        -- tope del embalaje (sobre: 1 kg)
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
  activo         BOOLEAN      NOT NULL DEFAULT true,
  created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
  CHECK (hasta >= desde AND siguiente BETWEEN desde AND hasta + 1)
);

CREATE TABLE guia (
  id                   UUID          PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id            UUID          NOT NULL REFERENCES tenant(id),
  numero               BIGINT        NOT NULL,
  digito_verif         SMALLINT      NOT NULL,
  tipo                 VARCHAR(8)    NOT NULL DEFAULT 'COURRIER' CHECK (tipo IN ('COURRIER','AWB')),
  canal                VARCHAR(10)   NOT NULL DEFAULT 'WEB'
                       CHECK (canal IN ('WEB','APP','CALLCENTER','MOSTRADOR','API')),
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
  descripcion     VARCHAR(200),
  peso_kg         NUMERIC(10,2) CHECK (peso_kg >= 0),
  largo_cm        NUMERIC(8,1)  CHECK (largo_cm >= 0),
  ancho_cm        NUMERIC(8,1)  CHECK (ancho_cm >= 0),
  alto_cm         NUMERIC(8,1)  CHECK (alto_cm >= 0),
  estado          CHAR(3)       NOT NULL DEFAULT 'PRE' REFERENCES estado_tracking(codigo),
  contenedor_id   UUID,                              -- FK al final (tabla contenedor)
  ubicacion_id    UUID,                              -- FK al final (ubicacion_almacen)
  etiqueta_impresa BOOLEAN      NOT NULL DEFAULT false,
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
  categoria     VARCHAR(12)  CHECK (categoria IN ('RECEPTOR','PUERTA','PAQUETE','DOCUMENTO_ID','FACHADA','CONTENIDO','BALANZA')),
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
  origen            VARCHAR(10)  NOT NULL DEFAULT 'CLIENTE' CHECK (origen IN ('CLIENTE','PROGRAMADO','CALLCENTER','MENSAJERO')),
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

-- Acta de carga (el mensajero recibe la correspondencia de almacén) y de
-- descarga (devuelve lo no entregado y lo recogido). Se hace leyendo cada
-- pieza con el celular; la confirman el mensajero y el operador.
CREATE TABLE acta_vehiculo (
  id                  UUID         PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id           UUID         NOT NULL REFERENCES tenant(id),
  tipo                VARCHAR(8)   NOT NULL CHECK (tipo IN ('CARGA','DESCARGA')),
  jornada_id          UUID         NOT NULL REFERENCES jornada(id),
  ruta_id             UUID         REFERENCES ruta(id),
  personal_id         UUID         NOT NULL REFERENCES personal(id),     -- mensajero
  operador_id         UUID         REFERENCES usuario(id),               -- quien entrega o recibe en almacén
  piezas_esperadas    INTEGER      NOT NULL DEFAULT 0,
  piezas_leidas       INTEGER      NOT NULL DEFAULT 0,
  faltantes           JSONB,                                             -- [{pieza, motivo}]
  observaciones       TEXT,
  estado              VARCHAR(16)  NOT NULL DEFAULT 'ABIERTA' CHECK (estado IN ('ABIERTA','CERRADA','CON_DIFERENCIA')),
  confirmado_mensajero_en TIMESTAMPTZ,
  confirmado_operador_en  TIMESTAMPTZ,
  created_at          TIMESTAMPTZ  NOT NULL DEFAULT now()
);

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
  acta_id         UUID          REFERENCES acta_vehiculo(id),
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
  medio              VARCHAR(14)   NOT NULL CHECK (medio IN ('EFECTIVO','QR','TRANSFERENCIA','TARJETA')),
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
                   'DANO','CAMBIO_NO_APLICADO','SIN_SINCRONIZAR')),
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
             AND t.table_type = 'BASE TABLE'
             AND c.table_name NOT LIKE 'posicion_gps_%'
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
CREATE VIEW v_tracking_publico WITH (security_barrier = true) AS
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
CREATE VIEW v_kpi_entregas AS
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

-- Saldo de cuenta corriente por cliente
CREATE VIEW v_saldo_cliente AS
SELECT tenant_id, cliente_id,
       sum(importe)                                             AS saldo,
       sum(importe) FILTER (WHERE vence_en < current_date AND importe > 0) AS vencido
FROM cuenta_corriente_mov
GROUP BY tenant_id, cliente_id;

-- =====================================================================
-- 18. DATOS INICIALES (catálogos globales)
-- =====================================================================

INSERT INTO pais (codigo, nombre, prefijo_tel) VALUES ('BO', 'Bolivia', '+591');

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
 ('HUM', 'Restos humanos', true, false), ('PELIG', 'Mercancía peligrosa', true, true);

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
 ('ANU', 'Anulado',                               'Anulado',      true,  140, true);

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
