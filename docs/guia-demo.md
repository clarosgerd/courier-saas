# Guía de demo v2 — StageCARGO

Para el equipo técnico y de frontend. La demo recorre los flujos nuevos de la especificación v2
contra la API real (multi-empresa, Postgres, cola), con datos de ejemplo cargados por comando.
Los bloques A–G se ensayaron de punta a punta contra `empresa-demo` el 04/12/2026; el bloque H
(StageADMIN en el navegador), el 09/12/2026; el bloque I (StageCLI en el navegador), el 10/12/2026, y
el bloque J (facturación con ERPbo, contra su entorno de pruebas), el 11/12/2026.

Dos formas de mostrarlo:

- **StageADMIN**, el panel de la empresa en React, en `http://empresa-demo.courier-saas.test:8000/admin`
  (bloque H). Es el único panel web de la empresa: `/login`, `/password` y `/panel` redirigen ahí.
- **StageCLI**, el portal del cliente en React, en `http://empresa-demo.courier-saas.test:8000/cliente`
  (bloque I).
- **Postman** (colecciones en `docs/postman/`) y los **contratos OpenAPI** exportados
  (`storage/openapi/*.json`) para lo que no tiene pantalla web: la app del mensajero, StageLOG y la
  operación del mostrador móvil (bloques A–G). Swagger en vivo (`/docs/<módulo>`) funciona, pero
  Scramble arma el contrato en cada carga y hoy tarda de 15 s (StageMESSENGER) a más de 4 min
  (StageADMIN): no usarlo en vivo, o abrirlo antes y dejarlo cargado.

## 0. Antes de la demo

```bash
cd C:\xampp\htdocs\courier-saas

# 1) Datos de ejemplo (idempotente: se puede correr siempre). Imprime usuarios y guías de partida.
php artisan demo:preparar empresa-demo
#    Después de un ensayo, un juego nuevo de guías de partida:
php artisan demo:preparar empresa-demo --nuevas-guias

# 2) Servidor. Con `php artisan serve` las subidas de archivos fallan en esta máquina (PHP no
#    encuentra su carpeta temporal): levantarlo así, desde public/
cd public
php -d upload_tmp_dir=C:/xampp/htdocs/courier-saas/storage/app/tmp-subidas ^
    -d sys_temp_dir=C:/xampp/htdocs/courier-saas/storage/app/tmp-subidas ^
    -d max_execution_time=300 -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php

# 3) Cola (etiquetas, WhatsApp, facturas), en otra terminal
php artisan queue:work --sleep=1

# 4) StageADMIN y StageCLI compilados (una vez, y después de cada cambio del front)
npm ci --prefix frontend
npm run stageadmin:build
npm run stagecli:build
```

**Calentar**: el primer pedido tarda ~20 s (arranque en frío contra la base de la red); los
siguientes, ~1 s. Antes de empezar, abrir `http://empresa-demo.courier-saas.test:8000/admin` e
ingresar con `admin@empresa-demo.test` (eso también hace el primer `POST /api/login`).

El navegador tiene que resolver `empresa-demo.courier-saas.test` a esta máquina (entrada en el
archivo `hosts`); con Postman alcanza con la base de abajo.

En Postman: importar `docs/postman/StageLOG.postman_collection.json`, `StageMESSENGER`,
`StageADMIN` y el entorno `*-local.postman_environment.json`; la base es
`http://empresa-demo.courier-saas.test:8000/api`. El login guarda el token solo.

## 1. Usuarios (contraseña `password`)

| Usuario | Rol | Sucursal | Header `X-Dispositivo` |
| --- | --- | --- | --- |
| `admin@empresa-demo.test` | admin | todas | — (StageADMIN en `/admin`) |
| `despachador@empresa-demo.test` | despachador | LPZ | — |
| `diego@empresa-demo.test` | cajero | LPZ | — |
| `patricia@empresa-demo.test` | operador | SCZ | — |
| `juan@empresa-demo.test` | mensajero | SCZ (moto 2345-KLM) | `CEL-JUAN` |
| `luis@empresa-demo.test` | mensajero | LPZ (furgón 3456-PQR) | `CEL-LUIS` |
| `maria@empresa-demo.test` | agente_movil | SRE, modo simplificado | `CEL-MARIA` (banda 90000-90099) |
| `box@empresa-demo.test` | operador_box | MIA (warehouse) y LPZ | — (StageBOX: API `/api/box`) |

El cliente **Marco Quispe** entra a StageCLI (`/cliente`) sin contraseña: CI `6543210`, celular
`71234567` y el código de 6 dígitos que llega por WhatsApp. En esta máquina WhatsApp está en modo
log: el código aparece en `storage/logs/laravel.log` (buscar `codigo_acceso`).

Datos cargados: sucursales LPZ, EAL, CBB (hub), SCZ, SCN (hub), SRE (simplificada) y PTI (agencia
con 10 % de comisión); servicio STD con tarifas entre LPB, VVI, CBB, SRE y POI; bus Trans Copacabana
(SRE→LPZ, LPZ→CBB, CBB→SCZ, SCZ→LPZ); clientes Tienda Kantuta SRL (crédito) y Marco Quispe (CI
6543210); talonario 500-549 de Sucre; cupones `PREPAGO-100`, `BIENVENIDA10` y `NAV26-0001..0050`;
impresora Zebra asignada a Juan; almacén central LPZ con estantes A-01-1 a A-10-4.

StageBOX: warehouse MIA en Doral (Miami), tarifa *Miami aéreo* (USD 12/kg, mínimo 1 kg, factor
6000), dólar a Bs 6,96 los últimos días y el casillero **BOX1000** de Marco Quispe (retira en La
Paz Central) con una prealerta de Amazon sin llegar, las zapatillas Nike en Miami, la funda de Apple
Store en camino (embarque EN_TRANSITO) y la ropa de bebé de Walmart lista para retirar en La Paz
(USD 48). En el warehouse queda además un paquete de eBay sin identificar (etiqueta "J. PEREZ").
Cada paso tiene su fecha en los últimos 6 días, así que el rastreo se ve real.

**Ya usados en el ensayo** (para la demo usar otros): talonario 500 → usar **501**; cupón
`PREPAGO-100` vendido → vender **`NAV26-0001`**; despacho 1 y guías 90100-90105. Los ensayos de
StageCLI dejaron las guías 90116 y 90119 de Marco pagadas y por recoger (no molestan).

## 2. Guion (≈30 min)

Cada bloque dice qué llamar y qué mostrar. Para enviar un POST con `Idempotency-Key`, cualquier
valor único sirve (la app del celular lo usa para reintentar sin duplicar).

### A. Sucursal pequeña en modo simplificado (Sucre) — MSG-20/21 · 5 min

Login `maria@…`, header `X-Dispositivo: CEL-MARIA`.

1. `GET /mensajero/mostrador` → sucursal en `SIMPLIFICADO`, ciudades frecuentes, chips de tipo de
   envío y la **numeración del celular** (para numerar sin conexión).
2. `GET /mensajero/mostrador/talonario/501` → número de talonario válido (de Sucre, sin usar).
3. `POST /mensajero/mostrador/guias` con `numero: 501`, `cliente_id` de Marco, `ciudad_destino_id`
   de La Paz, una pieza y `cobro: {medio: EFECTIVO, recibido: 50}` → canal `TALONARIO`, cambio y
   **`rotulos`**: lo que se escribe en el sobre (`LPZ 501-4 · 1/1`), porque Sucre no imprime.
   Mostrar también: el mismo pedido con `numero: 90000` y el header del celular → canal
   `MOSTRADOR_MOVIL` (numeración sin conexión).
4. `GET /mensajero/mostrador/despacho` → guías del día agrupadas por destino final.
5. `POST /mensajero/mostrador/despacho` con `transportista_id`, `salida_en` y **`contado`**
   ("Entrego N bultos"). Sin `contado` → 422: en modo simplificado el conteo no se omite.
   Respuesta: despacho en tránsito y `pdf_url` de los manifiestos.

### B. La Paz recibe: conteo, muestra y estantes — 6.20 · 4 min

Login `despachador@…`. Con el número de despacho de A:

1. `GET /log/recepciones/{numero}` → `bultos.esperado`, origen simplificado.
2. `POST /log/recepciones/{numero}/conteo {contado}` ("Recibo N bultos"). Si no coincide queda una
   excepción `CONTEO_DIFERENCIA` en la sucursal.
3. `POST /log/recepciones/{numero}/recibir-todo {modo: ALEATORIA}` → muestra al azar (10 %, mínimo 3).
4. `POST …/muestra/verificar {digitos}` con los últimos dígitos de cada guía de la muestra; luego
   `POST …/muestra/cerrar` → `MUESTRA_CORRECTA` (si falta una: `PASAR_A_FISICA` y excepción).
5. `POST …/estantes` → cada pieza a su estante por regla (`SRE-<último dígito>`), sin escanear.
6. Contar: con más de 2 diferencias en 30 días la sucursal queda en **recepción física
   obligatoria** (`GET /admin/sucursales/{id}` → `control.banner`) y la teórica responde 422
   `RECEPCION_FISICA_OBLIGATORIA` — la base lo bloquea con un trigger, no solo la API.

### C. Envío observado y división de guía — MSG-19 / LOG-17 · 4 min

Con la guía "DEMO observación y división" que imprimió el comando (3 piezas, la 3 es una caja
aérea con baterías):

1. `POST /log/observaciones {codigo: <pieza 3>, tipo: CONTENIDO_SOLO_TERRESTRE, detalle}`.
2. `POST /log/observaciones/{id}/division/vista {piezas: [<id pieza 3>], tipo_envio: CAJA_TERRESTRE}`
   → "Antes → Después" con las tarifas nuevas y la diferencia.
3. `POST …/dividir` (+ `motivo`) → guía nueva, piezas renumeradas en las dos guías, stickers
   regenerados y `cobros`: qué pasó con la plata (traspaso del pago, a cobrar al entregar o saldo
   a favor; Kantuta es a crédito → ajuste de cuenta corriente).
4. Mostrar la regla de la base: la caja aérea con baterías no puede mezclarse con piezas aéreas
   (`fn_pieza_valida_modo`).

### D. Retener una guía — LOG-17 · 2 min

1. Otra observación sobre la guía original → `POST …/resolver {resolucion: RETENIDA, motivo}`.
2. `GET /log/observaciones/retenidas` → la guía con motivo y desde cuándo.
3. Intentar consolidarla: `POST /log/contenedores` (saca) y `POST /log/contenedores/{id}/piezas`
   → **422 `GUIA_RETENIDA`**. La base además bloquea contenedor, manifiesto, minidespacho y los
   estados de viaje.
4. `POST /log/observaciones/{id}/liberar {motivo}` → vuelve a poder viajar.

### E. Cupón vendido en la caja — ADM-24 · 2 min

Login `diego@…` (cajero LPZ).

1. `POST /mostrador/cupones/venta {codigo: NAV26-0001, cobro: {medio: EFECTIVO, recibido: 50}}`
   → cambio y factura de la venta. Vender el mismo otra vez → 422 (una sola venta por cupón).
2. `GET /mostrador/caja` → la venta entra al efectivo del cierre de caja.
3. Saldo a favor (si quedó de una división): `GET /mostrador/clientes/{id}/saldo-a-favor`, usarlo
   como pago (`cobro.saldo_favor: true`) o devolverlo
   (`POST …/saldo-a-favor/devolucion`) → sale de la caja y emite la **nota de crédito**.

### F. Guía asistida en la calle — MSG-13 · 4 min

Login `juan@…`, header `X-Dispositivo: CEL-JUAN`.

1. `POST /jornada/iniciar {km_inicio, checklist}` (si ya la inició, 422 y seguir).
2. `GET /mensajero/guia-asistida/remitente?documento=6543210` → Marco Quispe (o alta en el momento
   con `POST …/remitente`).
3. `POST /mensajero/guia-asistida/cotizacion` → "Muéstrale esto al cliente": destino, servicio,
   fecha estimada y total, con el texto de conformidad.
4. `POST /mensajero/guia-asistida` (multipart) con la **`firma`** (imagen, obligatoria),
   `aviso_remitente: SMS` y `cobro` → guía en `REC`, cambio y `etiqueta_zpl_url`. El SMS al
   remitente queda en el log (`SMS_DRIVER=log`) y en la tabla `notificacion`.
5. La central también puede pedirle el recojo: `POST /log/recojos` con `remitente`, `direccion` y
   franja → el recojo aparece con el chip **`GUIA_ASISTIDA`** en `GET /mensajero/hoy` y en la bolsa.

### G. Importación de manifiestos — LOG-20 / LOG-21 · 3 min

Login `despachador@…`.

1. Excel: `GET /log/importaciones/plantilla`, completar, `POST /log/importaciones` (multipart
   `sucursal_id`, `archivo`) → filas con errores en lenguaje claro; corregir una celda con
   `PATCH …/filas/{n} {datos}`; `POST …/confirmar` → guías en `REC` (canal `IMPORTACION` o
   `TALONARIO`) y lo cobrado en origen registrado.
2. Foto: `POST /log/importaciones/foto` → sin `ANTHROPIC_API_KEY` responde que no está
   configurada (es lo esperado en esta máquina). Con la clave, cada fila trae su `confianza` y
   exige `PATCH …/filas/{n} {revisada: true}` antes de crear la guía.
3. Bulto sin guía: `POST /log/bultos-sin-guia` (multipart, foto) → `SG-000001` retenido;
   `POST …/{id}/regularizar {guia}` lo libera.

### H. StageADMIN en el navegador — ADM-01..28 · 6 min

`http://empresa-demo.courier-saas.test:8000/admin`, ingresar con `admin@empresa-demo.test`. El
menú se arma con los permisos del usuario: con `diego@…` (cajero) se ve solo lo suyo.

1. **Tablero gerencial**: envíos, ventas, entregas a tiempo y gráficos de los últimos 30 días. Si
   la empresa estuviera en período de prueba o sin tarifario vigente, lo avisa arriba.
2. **Bandeja de excepciones**: la `CONTEO_DIFERENCIA` del bloque B (si se contó distinto) y las de
   observaciones, con la ficha de la pieza y su historial.
3. **Talonarios y agencias**: el talonario 500-549 de Sucre con la barra de usados (sube con la
   guía 501 del bloque A); pestaña *Agencias y comisiones* con el 10 % de Potosí y el reporte del mes.
4. **Cupones**: filtrar el lote `NAV26` y abrir `NAV26-0001`: la ficha muestra la venta del
   bloque E (importe, medio y quién la hizo).
5. **Atención en oficina → Admitir envío** (en vivo): arriba a la derecha elegir **LPZ · La Paz
   Central** (la lista arranca en otra sucursal). Buscar a Marco Quispe por CI `6543210`,
   destinatario nuevo a Santa Cruz, una pieza de 2 kg → *Calcular precio* da Bs 40 con el
   tarifario; recibido Bs 100 → cambio Bs 60; *Cobrar e imprimir* crea la guía y suma el cobro en
   la pestaña *Mi caja*.
6. **Identidad de marca**: cambiar el color primario (avisa si el color no se lee sobre blanco) y
   mirar la vista previa. **No publicar**: el cambio quedaría en todas las apps de la empresa
   (si se guardó un borrador, no pasa nada hasta publicarlo).
7. **Mensajes de contacto**: los que llegan del formulario del sitio; en una solicitud de cuenta
   corporativa, *Dar de alta* abre el alta del cliente con los datos ya cargados (cerrar sin crear).

### I. StageCLI en el navegador — CLI-01..21 · 6 min

`http://empresa-demo.courier-saas.test:8000/cliente`. Mostrarlo primero en escritorio (menú
lateral) y al final achicar la ventana o abrirlo en el celular: el menú pasa a una barra inferior.

1. **Ingreso** (CLI-01): CI `6543210` y celular `71234567` → *Enviar código* → el código del log
   (sección 1). No hay contraseña; *Crear cuenta* lleva al registro en dos pasos (CLI-02). El
   código se reenvía recién a los 45 s y tres códigos errados bloquean el celular 15 minutos:
   pedirlo una sola vez y copiarlo bien.
2. **Inicio** (CLI-03): envíos en curso, entregados del mes, incidencias, saldo por pagar y la
   lista de envíos activos. El buscador de arriba abre cualquier guía por número.
3. **Cotizador** (CLI-04): La Paz → **Cochabamba**, bolsa de 2 kg y 30×20×10 cm → una tarjeta por
   servicio con precio y fecha de llegada. *Enviar con este servicio* abre el asistente.
4. **Enviar un paquete** (CLI-05..09), en vivo:
   - Paso 1: la dirección de recojo guardada (Av. 6 de Agosto) y un horario.
   - Paso 2: destinatario nuevo (Lucía Vargas, 76543210), Cochabamba, Av. Ballivián 550 y un punto
     en el centro del mapa. Si el punto cae fuera de las zonas de reparto, el paso 3 dice "No
     llegamos a esa zona todavía": volver y marcar más al centro.
   - Paso 3: contenido "Ropa" y el servicio (Express Nacional Bs 34).
   - Paso 4: el panel *Tu tarifa* con el desglose; *Confirmar envío* → QR. En desarrollo,
     *Simular pago (pruebas)* lo da por pagado: aparece la factura, las etiquetas en PDF y la guía
     electrónica.
5. **Mis envíos** (CLI-11/12): la guía nueva arriba; abrirla: seguimiento, piezas, recojo,
   importes con el pago y la factura, *Compartir seguimiento*, *Duplicar* y *Hacer un reclamo*.
   Una guía pagada no se anula desde el portal (el botón solo aparece si no tiene pagos).
6. **Pagos y facturas** (CLI-15): el pago recién hecho, la factura en PDF y el estado de cuenta.
7. Mencionar sin entrar en detalle: **Mis recojos** (cambiar horario o cancelar), **Libreta**,
   **Reclamos** con conversación y adjuntos, **Carga masiva** desde Excel (plantilla, revisión por
   fila y etiquetas de toda la carga en un PDF), **Mi perfil** (usuarios, sesiones, API keys y
   webhook) y **Alta de servicio**.
8. **Mi casillero** (StageBOX, CLI-19/21): la dirección en Miami con el código BOX1000 y *Copiar*,
   la tarifa con el dólar del día y la calculadora (2 kg de 30×20×10 → USD 24). Pestañas:
   - *Prealertas*: la de Amazon esperando el paquete, con *Corregir* y *Anular*; *Nueva prealerta*
     admite la factura de compra.
   - *Listos para retirar* → la ropa de bebé de Walmart: rastreo de Miami a La Paz, foto de
     recepción, peso real contra volumétrico (2,3 kg → se cobran 4 kg) y USD 48 = Bs 334,08 con el
     dólar de hoy. *Pagar con QR* muestra el QR del cobro. **No simular el pago**: el paquete queda
     pagado y `demo:preparar` no lo vuelve atrás, así que la próxima demo ya no tendría QR.
   - *En camino* (la funda de Apple Store, salió de Miami ayer) y *En Miami* (las zapatillas Nike).

### J. Facturación electrónica con ERPbo — ADM-13 · 5 min

Se emite de verdad contra el entorno de pruebas de ERPbo (`des-compra-venta.eerpbo.com`, sin
valor fiscal). `empresa-demo` ya tiene cargadas las credenciales de prueba, los códigos SIN y la
sucursal LPZ con su código del SIN. **Antes**: agregar `FACTURACION_DRIVER=erpbo` al `.env` y
**reiniciar la cola** (`queue:work` lee la configuración al arrancar). Sin eso, las facturas salen
simuladas (`SIM-…`). Al terminar, quitar la línea y reiniciar la cola otra vez.

1. **Empresa y parámetros → Integraciones → Facturación electrónica → Probar**: "ERPbo aceptó
   las credenciales del NIT 403519029", las sucursales del SIN y "SERVICIOS DE FACTURACION EN
   LINEA". Si dijera que el SIN está fuera de línea, las facturas quedan en cola y la pantalla de
   facturas lo avisa.
2. **Atención en oficina → Admitir envío** como en H.5 (Marco Quispe, 2 kg a Santa Cruz, Bs 40,
   *Cobrar e imprimir*).
3. **Facturación ERPbo**: a los pocos segundos la factura aparece arriba con número real (33526 en
   el ensayo) y CUF. En la ficha: *Ver PDF* (representación gráfica con el QR del SIN), *XML*
   (el firmado por ERPbo), *Llamadas a ERPbo* y la respuesta.
4. **Anular** con un motivo del SIN ("Factura mal emitida") y el detalle → queda anulada en
   ERPbo; **Revertir anulación** → vuelve a emitida. Las dos cosas pasan de verdad en el SIN de
   pruebas.
5. La **#10** (EMPRESA INEXISTENTE SRL) está rechazada por NIT inválido: *Verificar NIT en el
   SIN* lo confirma y *Reenviar con excepción* (con la confirmación del comprador) la emite con
   código de excepción 1. **No reenviarla** si se quiere conservar el ejemplo para la próxima demo.
6. Mencionar sin hacer: **Códigos SIN** (actividad, producto y sucursales del SIN, de los catálogos
   de ERPbo) y **Contingencia (CAFC)**. Si no se pudo facturar en línea, la factura manual de un
   talonario se registra en la factura pendiente y se regulariza sola. En el entorno de pruebas
   ERPbo todavía no publica la regularización: la factura queda en cola con ese aviso.
   Tampoco tiene habilitadas las notas de crédito.

## 3. Para mostrar al equipo de frontend

- **Contratos**: `storage/openapi/<módulo>-api.json` (se regeneran en cada cambio; los tests de
  contrato fallan si una ruta no está documentada). Postman: una carpeta por pantalla (LOG-17,
  MSG-20/21, …) y un request por operación.
- **Errores**: 422 con `errors` por campo y, en las reglas de negocio, un `codigo` estable
  (`FALTA_CONTEO`, `GUIA_RETENIDA`, `RECEPCION_FISICA_OBLIGATORIA`, `NO_ES_TUYA`, `FALTAN_BULTOS`…)
  para que la app muestre su pantalla. Una regla que vive en la base (trigger) sin capturar también
  responde 422 (`REGLA_DE_NEGOCIO`), nunca 500.
- **App del mensajero**: header `X-Dispositivo` obligatorio (celular aprobado) e
  `Idempotency-Key` en las acciones que se reintentan sin conexión.
- **Horas**: las fechas de entrada van en hora de La Paz (`Y-m-d H:i`).
- **StageADMIN** (`frontend/stageadmin`) y **StageCLI** (`frontend/stagecli`) son la referencia de
  cómo consumir la API desde React: cliente tipado con el contrato (`npm run stageadmin:tipos`,
  `stagecli:tipos`), permisos de `/api/me` para el menú, errores 422 por campo en los formularios y
  la UI común en `frontend/comun`. Detalle en `docs/guia-desarrolladores.md`.

## 4. Problemas conocidos de esta máquina

| Síntoma | Causa | Qué hacer |
| --- | --- | --- |
| Subida de archivo: "failed to upload" | `php artisan serve` sin carpeta temporal | Levantar el servidor como en el paso 0 |
| `/docs/<módulo>` tarda o da 500 | Scramble arma el contrato en vivo (>30 s) | Usar los contratos exportados o `max_execution_time=300` |
| Primer pedido de ~20 s | Arranque en frío contra la base en la red | Calentar con un login antes |
| Login de un usuario: "Tu usuario está bloqueado" | Se bloqueó desde ADM-04 | `php artisan demo:preparar` lo vuelve a activar |
| `/admin` o `/cliente` responden que la app no está compilada | Falta el build del front | Paso 4 de la sección 0 |
| StageCLI: "Espera N segundos para pedir otro código" | El código se reenvía recién a los 45 s | Usar el último código del log |
| StageCLI: "Demasiados intentos" | Tres códigos errados bloquean el celular 15 minutos | Esperar, o borrar las filas de ese celular en la tabla `otp_codigo` de la empresa |
| `/admin` no carga en el navegador | El navegador no resuelve `empresa-demo.courier-saas.test` | Agregar la entrada al archivo `hosts` |
| Las facturas salen `SIM-…` con `FACTURACION_DRIVER=erpbo` | La cola arrancó antes del cambio | Reiniciar `queue:work` |
| Descargar un Excel desde StageADMIN da error 500 a veces | Windows bloquea la carpeta temporal del Excel al borrarla (solo en esta máquina) | Reintentar la descarga |
