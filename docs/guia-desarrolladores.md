# Guía para desarrolladores de frontend — StageCARGO

Para quienes construyen el frontend (web y apps) contra la API de StageCARGO. Explica cómo tener
la API en tu máquina, cómo consumirla y cómo se proponen cambios a la API sin romper nada.

**Regla de base:** la API es del equipo de backend. Podés leer todo el código, correrlo y proponer
cambios, pero un cambio en la API entra solo por pull request, con sus tests y su contrato
regenerado, y lo aprueba backend (sección 6).

## 1. Tres formas de trabajar

| Forma | Para qué | Qué necesitás |
| --- | --- | --- |
| **Mocks** (Prism) | Maquetar pantallas sin backend: respuestas de ejemplo sacadas del contrato | Node 22 |
| **API local** (Docker) | Probar con datos y reglas reales: validaciones, permisos, estados | Docker Desktop |
| **Contrato** (OpenAPI/Postman) | Saber qué existe, qué recibe y qué devuelve cada endpoint | Nada: está en el repositorio |

Lo normal es arrancar una pantalla contra el mock y terminarla contra la API local.

## 2. API local con Docker

### Requisitos

- Docker Desktop. En Windows, con WSL2, y el repositorio clonado **dentro de WSL**
  (`/home/...`), no en `C:\`: así la API responde rápido.
- Git.

### Primera vez

```bash
git clone https://github.com/clarosgerd/courier-saas.git
cd courier-saas

docker compose -f docker-compose.dev.yml up -d --build            # API, cola, Postgres+PostGIS y Redis
docker compose -f docker-compose.dev.yml exec api composer instalar-local
```

`instalar-local` instala las dependencias, crea el `.env`, migra la base central, da de alta la
empresa de ejemplo `empresa-demo` (con su propia base) y carga los datos de la demo: sucursales
(Sucre en modo simplificado), personal, flota, tarifas, clientes, cupones, talonario y guías de
partida. Tarda unos 2 minutos la primera vez. No necesitás PHP ni Composer en tu máquina: todo
corre en el contenedor (las dependencias de PHP quedan en un volumen de Docker, no en `vendor/`).

Comprobá que responde:

```bash
curl -X POST http://empresa-demo.localtest.me:8000/api/login \
  -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"email":"despachador@empresa-demo.test","password":"password"}'
```

`*.localtest.me` apunta a `127.0.0.1` sin tocar el archivo hosts (necesita internet para resolver
el nombre). Sin internet, agregá `127.0.0.1 localtest.me empresa-demo.localtest.me
admin.localtest.me` a tu archivo hosts.

### Usuarios de la empresa de ejemplo (contraseña `password`)

| Usuario | Rol | Para probar |
| --- | --- | --- |
| `admin@empresa-demo.test` | admin | StageADMIN: todo el panel de la empresa |
| `despachador@empresa-demo.test` | despachador | StageLOG: almacén, despachos, recepciones, observados |
| `diego@empresa-demo.test` | cajero | Mostrador y caja (ADM-20/21) |
| `patricia@empresa-demo.test` | operador | Mostrador, observaciones, recojos |
| `juan@empresa-demo.test` | mensajero | StageMESSENGER, header `X-Dispositivo: CEL-JUAN` |
| `maria@empresa-demo.test` | agente_movil | Mostrador móvil de Sucre, `X-Dispositivo: CEL-MARIA` |

Clientes de StageCLI: entran con su celular y un código por WhatsApp (`POST /api/cli/acceso/codigo`,
después `POST /api/cli/acceso`). En local, WhatsApp está en modo `log`: el código aparece en
`storage/logs/laravel.log` (buscá `WhatsApp (driver log`).

### Día a día

```bash
docker compose -f docker-compose.dev.yml up -d                     # levantar
docker compose -f docker-compose.dev.yml down                      # bajar (los datos quedan)
docker compose -f docker-compose.dev.yml logs -f api cola          # ver qué pasa

# Después de un git pull que trae cambios de backend:
docker compose -f docker-compose.dev.yml exec api composer install
docker compose -f docker-compose.dev.yml exec api php artisan migrate --force
docker compose -f docker-compose.dev.yml exec api php artisan tenants:migrate --force

# Datos de partida nuevos (después de probar flujos que los consumen):
docker compose -f docker-compose.dev.yml exec api php artisan demo:preparar empresa-demo --nuevas-guias

# Empezar de cero (borra la base):
docker compose -f docker-compose.dev.yml down -v
docker compose -f docker-compose.dev.yml up -d
docker compose -f docker-compose.dev.yml exec api composer instalar-local
```

Otro puerto (si el 8000 está ocupado): `APP_PORT=8010 APP_URL=http://localtest.me:8010 docker
compose -f docker-compose.dev.yml up -d`. Postgres queda en `localhost:5434` (usuario y clave
`postgres`) por si querés mirar los datos.

## 3. Mocks con Prism (sin backend)

```bash
npm install
npm run mock:stagelog        # http://127.0.0.1:4013
```

| Script | Contrato | Puerto |
| --- | --- | --- |
| `mock:tenant` | toda la API de la empresa | 4010 |
| `mock:admin-saas` | StageBACK (plataforma) | 4011 |
| `mock:stageadmin` | panel de la empresa | 4012 |
| `mock:stagelog` | operación logística | 4013 |
| `mock:stagemessenger` | app del mensajero | 4014 |
| `mock:stagecli` | portal del cliente | 4015 |
| `mock:stageweb` | sitio público | 4016 |
| `mock:stagebox` | casillero internacional | 4017 |
| `mock:stageair` | carga aérea | 4018 |

El mock valida lo que mandás contra el contrato y responde con los ejemplos. Para ver cómo se ve
un error: header `Prefer: code=422`. No guarda nada ni aplica reglas de negocio: para eso, la API
local.

## 4. Cómo se consume la API

### Dónde está la documentación

- **Contratos OpenAPI**: `storage/openapi/<módulo>-api.json` (`stagelog-api.json`,
  `stagemessenger-api.json`, …). Son la fuente de verdad: se generan del código. Para tipos de
  TypeScript: `npx openapi-typescript storage/openapi/stagelog-api.json -o src/api/stagelog.d.ts`.
- **Postman**: `docs/postman/<Módulo>.postman_collection.json`, una carpeta por pantalla (LOG-17,
  MSG-20/21…) y un request por operación, con un body de ejemplo válido. El entorno
  `<Módulo>-local.postman_environment.json` trae la `baseUrl`: cambiala a
  `http://empresa-demo.localtest.me:8000/api`. El request de login guarda el token solo.
- **Swagger** en la API local: `http://empresa-demo.localtest.me:8000/docs/stagelog` (y
  `/docs/stagemessenger`, `/docs/stageadmin`, …). Se arma en cada carga: tarda de 15 s a varios
  minutos según el módulo. Para el día a día, mejor el JSON o Postman.

### Reglas generales

- **Una empresa, un subdominio**: `http://{empresa}.localtest.me:8000/api/...`. El token de una
  empresa no sirve en otra.
- **Autenticación**: `POST /api/login` → `token`; después `Authorization: Bearer {token}`. Clientes de
  StageCLI: código por WhatsApp (sección 2).
- **Módulos** (prefijo después de `/api`): `admin` (StageADMIN), `mostrador`, `log` (StageLOG),
  `mensajero` (StageMESSENGER), `cli` (StageCLI), `web` (sitio público, sin login), `box`, `air`.
- **App del mensajero**: header `X-Dispositivo` con el celular aprobado en cada request (sin él,
  403 `DISPOSITIVO_*`) e `Idempotency-Key` (un valor único por acción) en las acciones que el
  celular reintenta sin conexión: un reintento con la misma clave no duplica.
- **Errores**: `422` con `message` y `errors` por campo, en español, listos para mostrar. Cuando la
  pantalla tiene que reaccionar a una regla, viene además un `codigo` estable (`FALTA_CONTEO`,
  `GUIA_RETENIDA`, `RECEPCION_FISICA_OBLIGATORIA`, `NO_ES_TUYA`, `FALTAN_BULTOS`,
  `REQUIERE_ACEPTACION`…): usá el `codigo`, no el texto. `403` sin permiso, `404` no existe.
- **Fechas y horas**: lo que mandás va en hora de La Paz (`Y-m-d H:i`). En lo que vuelve, un texto
  **sin zona** (`2026-12-10 14:30`) ya está en hora de La Paz y se muestra tal cual; uno **con zona**
  (`2026-12-10T18:30:00+00:00`, `…Z`) es un instante en UTC y hay que pasarlo a `America/La_Paz`. En
  las apps React lo hacen `momento`, `fechaHora`, `fechaNum`, `hora` y `diaCorto` de
  `comun/ui/formato.ts`: no recortes el texto con `slice` ni uses `toLocaleString` sin `timeZone`.
- **Montos**: números en bolivianos (`45.5`); el formato `Bs 45,50` es de la pantalla.
- **Archivos** (fotos, firmas, Excel): `multipart/form-data`. Los PDFs y ZPL (etiquetas,
  manifiestos) se piden con su URL, que viene en la respuesta.
- **CORS**: la API acepta cualquier origen en `/api/*`, así que tu servidor de desarrollo
  (`localhost:5173`, etc.) puede llamarla directo.

### Apps React (`frontend/`): StageADMIN y StageCLI

Las dos apps web de la empresa viven en este repo, con React 19 + TypeScript + Tailwind 4, React
Router y TanStack Query. `frontend/` es un workspace de npm (un solo `npm ci` y un solo
`package-lock.json`) con tres carpetas:

| Carpeta | Qué es | Dirección | Contrato |
|---|---|---|---|
| `frontend/stageadmin` | Panel de la empresa (personal) | `{empresa}/admin` | `stageadmin-api.json` |
| `frontend/stagecli` | Portal del cliente | `{empresa}/cliente` | `stagecli-api.json` |
| `frontend/comun` | Código común: UI (`ui/`), conexión a la API (`api/http.ts`, `useGuardar`), marca (`marca/`) y tokens del diseño (`tema.css`) | — | — |

Laravel sirve cada app desde `public/stageadmin/` y `public/stagecli/` (no se versionan;
`AppReactController`). StageADMIN es el único panel web de la empresa: el panel Blade anterior se
retiró y sus direcciones (`/login`, `/password`, `/panel`) redirigen a `/admin`. El sitio público
enlaza "Acceso del equipo" a `/admin` e "Ingresar" / "Crear cuenta" a `/cliente/ingreso` y
`/cliente/registro`.

```bash
npm ci --prefix frontend
npm run stageadmin:dev     # http://localhost:5173/admin, con /api → empresa-demo (STAGEADMIN_API para otra)
npm run stagecli:dev       # http://localhost:5174/cliente (STAGECLI_API para otra empresa)
npm run stageadmin:tipos   # regenera src/api/schema.d.ts desde el contrato (igual stagecli:tipos)
npm run stageadmin:test    # Vitest + Testing Library (igual stagecli:test)
npm run frontend:lint      # ESLint de las dos apps y de comun/ (lo corre el hook de commit)
npm run stageadmin:build   # compila a public/stageadmin (stagecli:build → public/stagecli)
```

- Cada app importa lo común con el alias `@comun/...` y lo suyo con `@/...`. Lo que sirve a las
  dos va a `comun/`. Lo propio de cada app (layout, menú, sesión) queda en su carpeta. Al tocar
  `comun/`, correr las pruebas de las dos apps.
- Las llamadas van por `api` (`src/api/cliente.ts` de cada app, creado con `crearConexion` de
  `comun/api/http.ts`, openapi-fetch tipado con el contrato): si el contrato cambia, `*:tipos` y
  `tsc` marcan lo que hay que tocar. El CI verifica que los dos `schema.d.ts` estén al día. Cada
  app guarda su token aparte (`stageadmin.token`, `stagecli.token`).
- StageADMIN: login con correo y contraseña (`/api/login`); el menú se arma con `permisos` de
  `/api/me`.
- StageCLI: ingreso con un código por WhatsApp (`/api/cli/acceso/codigo` → `/api/cli/acceso`);
  `/api/cli/me` dice si la cuenta está activa. Mientras está pendiente, rechazada o bloqueada, solo
  ve su estado y el cotizador. En desarrollo el código se ve en `storage/logs/laravel.log`
  (`WHATSAPP_DRIVER=log`).
- StageCLI es responsive: menú lateral en escritorio y barra inferior en el celular (las entradas
  con `movil: true` de `src/menu.ts`; `limitado: true` = se puede usar con la cuenta sin activar).
  Piezas propias reutilizables en `src/ui/`: `PagoQr` (QR que espera el pago, con "simular pago" en
  desarrollo), `FormDireccion` (mapa + zona), `Piezas`, `Tarifa` y `Archivos` (adjuntos).
- Patrones que conviene repetir: cargar un formulario a partir de datos de la API ajustando el
  estado durante el render (no con `setState` en un `useEffect`, que el lint rechaza); `type="button"`
  en todo botón dentro de un `<form>` que no envía; tablas anchas con `minmax(0,1fr)` y un
  contenedor con scroll horizontal para que la página no se ensanche en el celular; los booleanos
  de los filtros se mandan como `1`/`0` (Laravel `boolean` no acepta `true` en la query).
- Pantalla nueva: carpeta en `src/pantallas/<módulo>/`, entrada en `src/menu.ts` y componente en
  `src/rutas.ts`. Una prueba verifica que el menú y las pantallas coincidan. Las pruebas de
  pantallas usan `montarLogueado` (`src/test/utiles.tsx`), que simula la API con respuestas fijas
  y guarda las llamadas para revisar lo que se mandó.
- Colores, tipografía y bordes salen de la marca publicada de la empresa (ADM-25) como variables
  CSS (`comun/marca/`); los tokens fijos del sistema de diseño están en `comun/tema.css`.

### Facturación electrónica (ERPbo)

- Por defecto las facturas son simuladas (`FACTURACION_DRIVER=simulado`, números `SIM-…`). Con
  `erpbo`, cada empresa factura con sus propias credenciales, que carga en StageADMIN →
  Integraciones → Facturación electrónica. Sin credenciales, las facturas quedan PENDIENTES con
  el aviso.
- La API de ERPbo: `docs/Cargov2/DOC-API-EERPBO.pdf` y su OpenAPI real en
  `docs/Cargov2/erpbo-openapi.json`. El OpenAPI no documenta las respuestas: las reales del entorno
  de pruebas están en `tests/Fixtures/erpbo/` y son las que usan los tests con `Http::fake`.
  La colección de Postman que pasó ERPbo, sin credenciales ni tokens, está en
  `docs/Cargov2/erpbo-referencia.postman_collection.json`. Las credenciales van en las variables de
  la colección y el request *Token* guarda el token solo. Es la única fuente del body de
  `api_facturar_cafc` y de la nota de crédito-débito.
- Para regenerarlas: cargá `ERPBO_PRUEBA_*` en tu `.env` (credenciales de prueba que da ERPbo;
  nunca las de una empresa) y corré `php artisan erpbo:sondear`. Con `--escritura` además emite,
  anula y revierte facturas de prueba.
- Cada llamada a ERPbo queda en la tabla `integracion_log` de la empresa, sin la contraseña ni el
  token.
- Antes de emitir, cada empresa configura sus códigos SIN en StageADMIN → Códigos SIN (actividad,
  producto, sucursal y punto de venta). Si falta algo, la factura no viaja: queda PENDIENTE con lo
  que falta.
- Emisión (`FacturadorErpbo`): `ArmadorFacturaErpbo` arma el body de `api_facturar`. El uuid de la
  factura viaja como `idTransaccion`: ERPbo devuelve la misma factura si se repite, así que
  reintentar no duplica. Queda el XML firmado en `factura.erp_xml`.
- ERPbo no devuelve PDF: lo arma `RepresentacionGrafica` (dompdf + QR del SIN) y se abre por un
  enlace firmado que vence a los 7 días (`Factura::urlDocumento()`, también para el XML).
- Reglas de ERPbo que no están en su documentación (probadas en el entorno de pruebas):
  - el correo es obligatorio (sin el del comprador va el de la empresa);
  - no acepta "S/N" ni "SIN NOMBRE": el comprador sin datos va como `99002` "CONTROL TRIBUTARIO",
    tipo NIT y excepción 1.
- `factura.error_tipo` dice por qué no se emitió:
  - `CONEXION`: ERPbo no responde; se reintenta solo.
  - `CONFIGURACION`: se reencola al guardar la configuración.
  - `RECHAZO`: se corrige a mano.
  - `INTERNO`.
- Nota de crédito (devolución): sale por `api_facturar_credito_debito` (sector 24) contra el CUF
  de la factura de origen, con lo devuelto repartido sobre sus líneas (`nroItem`). Espera a que la
  factura de origen esté emitida y sale sola cuando se emite. ERPbo todavía no la tiene habilitada
  en su entorno de pruebas (responde 500); hasta verla en vivo, la respuesta se supone con la
  forma de `api_facturar`.
- Nota de débito (re-peso): el SIN no tiene una nota para cobrar de más, así que sale como factura
  común (sector 1) con la línea de ajuste.
- Anulación con el motivo del SIN (`codigo_motivo`, catálogo `motivos`); "ya anulada" (721) cuenta
  como anulada. Una anulación se puede revertir (`revertir-anulacion`).
- NIT: `POST /facturas/verificar-nit` (StageADMIN) y `/cli/facturas/verificar-nit` (StageCLI)
  consultan el padrón. Una factura rechazada por NIT inválido (994) se reenvía con
  `con_excepcion` (código de excepción 1) cuando el comprador lo confirma.
- `facturas:barrer` (cada 5 minutos, por empresa) reenvía:
  - las trabadas en ENVIADA;
  - las que nunca salieron;
  - las que ERPbo no respondió.

  Antes de mandar consulta `api_consulta_estado_servicios` (`EstadoSin`; 730 = en línea). Si el
  SIN está fuera de línea, o ERPbo no responde, no manda nada. El job tampoco intenta: la factura
  queda `CONEXION` sin gastar intentos. Cuando vuelve, se mandan todas las que esperaban. El
  estado queda en `parametro` (`erpbo.estado_sin`) y StageADMIN lo muestra como aviso
  (`meta.sin_fuera_de_linea`).
- Contingencia CAFC: los talonarios de facturas manuales que autorizó el SIN se cargan en Códigos
  SIN (`/admin/empresa/facturacion-sin/cafc`). Si se entregó una factura manual, se registra en
  la factura pendiente (`POST /facturas/{id}/contingencia`: talonario, número y fecha) y se
  regulariza por `api_facturar_cafc`, que es el body de `api_facturar` más `cafc`, `fechaCafc` y
  `numeroFacturaCafc`, según la colección de Postman de ERPbo. Ese servicio no está publicado en
  su entorno de pruebas (404): con 404 la factura queda `CONFIGURACION`, no rechazada.

## 5. Ramas y cambios

### Flujo de ramas

```
main   ← lo que se despliega. Solo recibe PRs desde dev, cuando backend lo aprueba.
 └─ dev   ← donde se integra el trabajo de todos. Recibe los PRs de cada rama.
     └─ feat/…, fix/…   ← tu rama: sale de dev y vuelve a dev por pull request.
```

```bash
git switch dev && git pull                          # partir siempre de dev actualizado
git switch -c feat/log-17-filtro-por-fecha          # tu rama
# … commits …
git push -u origin feat/log-17-filtro-por-fecha     # y abrir el PR contra dev (no contra main)
```

- Nunca commits directo a `dev` ni a `main`: siempre por pull request.
- Mientras trabajás, traé lo nuevo de `dev` seguido (`git pull origin dev` en tu rama) para que el
  PR no llegue con conflictos.
- Nombres de rama: `feat/` (algo nuevo), `fix/` (un error), `docs/`, `chore/`; en minúsculas y con
  guiones, idealmente con el código de la pantalla (`feat/msg-20-chips-de-ciudad`).
- El paso de `dev` a `main` lo hace backend con un PR `dev → main` cuando lo integrado está
  probado: eso es lo que se despliega.

### Si necesitás que la API cambie

Lo primero es pedirlo, no programarlo: abrí un issue con la pantalla, qué falta y un ejemplo del
request y la respuesta que esperás. Backend decide si lo hace o si lo hacés vos.

Si lo hacés vos (con el visto bueno de backend):

1. Tu rama desde `dev` (ver arriba).
2. El cambio, **con un test** en `tests/Feature/...` que lo cubra. La suite necesita la base de
   pruebas: `composer test:db` (Docker) y `php artisan test --filter=TuTest`.
3. `php artisan api:contratos` regenera `storage/openapi/` y `docs/postman/`: commitealos junto al
   cambio.
4. Commits con el formato del proyecto (los revisa un hook): `feat(stagelog): filtro por fecha en la
   bandeja de observados` — tipo en minúsculas y líneas de 100 caracteres como máximo.
5. Pull request **contra `dev`** completando la plantilla (¿cambia la API? ¿es compatible?).

### Qué se acepta

- **Compatible** (lo normal): campos nuevos en las respuestas, parámetros nuevos opcionales,
  endpoints nuevos. Lo que ya existe responde igual.
- **No compatible** (quitar o renombrar un campo, cambiar un tipo o un `codigo` de error, volver
  obligatorio un parámetro): solo con acuerdo previo de backend y del resto del frontend, y avisado
  en el PR. Lo habitual es agregar lo nuevo, migrar las pantallas y recién después quitar lo viejo.
- No se tocan migraciones ya subidas: un cambio de base es siempre una migración nueva.

## 6. Cómo está controlado

Un cambio a la API no puede entrar a `dev` (y de ahí a `main`) sin pasar por estos controles:

| Control | Dónde | Qué frena |
| --- | --- | --- |
| Hooks de git (pre-commit, commit-msg) | Tu máquina | Código sin formato (Pint, ESLint) y mensajes de commit fuera de formato |
| CI en GitHub Actions | Cada PR | Lint, build, la suite completa contra Postgres+PostGIS y **contratos al día** (`api:contratos --verificar`: si cambiaste la API sin regenerar `storage/openapi`, el PR falla) |
| Tests de contrato (`tests/Feature/OpenApi/`) | La suite | Rutas sin documentar o que desaparecen del contrato |
| CODEOWNERS (`.github/CODEOWNERS`) | Cada PR | Todo lo de `app/`, `routes/`, `database/`, `config/` y `storage/openapi/` necesita aprobación de backend |
| Plantilla de PR | Cada PR | Obliga a declarar si cambia la API y si es compatible |
| Reglas en la base (triggers) | Postgres | Aunque un cambio se saltee la API, la base no deja romper reglas críticas (guías retenidas, numeración, etiquetas a mano…) |

**Para el administrador del repositorio** (una vez, en GitHub → Settings → Branches), una regla
para `main` y otra para `dev`, cada una con: exigir pull request antes de mergear, **1 aprobación de
Code Owners**, que el check `CI` pase, la rama al día con su base, y bloquear los push directos y los
force-push. En `main`, además, limitar quién puede mergear al equipo de backend. Sin esas reglas,
CODEOWNERS y el CI avisan pero no frenan.

## 7. Problemas comunes

| Síntoma | Solución |
| --- | --- |
| `empresa-demo.localtest.me` no resuelve | Sin internet: entradas en el archivo hosts (sección 2) |
| La API tarda varios segundos en cada request (Windows) | Cloná el repositorio dentro de WSL, no en `C:\` |
| `404` en todo el subdominio | La empresa no existe: `composer instalar-local` |
| `401` | Falta el `Authorization: Bearer` o el token es de otra empresa |
| `403 DISPOSITIVO_*` en la app del mensajero | Falta `X-Dispositivo` (`CEL-JUAN`, `CEL-LUIS`, `CEL-MARIA`) |
| `422` "Tu usuario está bloqueado" | `php artisan demo:preparar empresa-demo` lo reactiva |
| No llega el código de StageCLI | Está en `storage/logs/laravel.log` (WhatsApp en modo log) |
| Las etiquetas PDF responden `202` | Se generan en la cola: reintentá en 1-2 s (`logs -f cola`) |
| El PR falla en "Contratos OpenAPI al día" | `php artisan api:contratos` y commiteá los archivos |
