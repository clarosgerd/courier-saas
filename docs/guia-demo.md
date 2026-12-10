# Guía de demo v2 — StageCARGO

Para el equipo técnico y de frontend. La demo recorre los flujos nuevos de la especificación v2
contra la API real (multi-empresa, Postgres, cola), con datos de ejemplo cargados por comando.
Los bloques A–G se ensayaron de punta a punta contra `empresa-demo` el 04/12/2026; el bloque H
(StageADMIN en el navegador), el 09/12/2026.

Dos formas de mostrarlo:

- **StageADMIN**, el panel de la empresa en React, en `http://empresa-demo.courier-saas.test:8000/admin`
  (bloque H). Es el único panel web de la empresa: `/login`, `/password` y `/panel` redirigen ahí.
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

# 4) StageADMIN compilado (una vez, y después de cada cambio del front)
npm ci --prefix frontend/stageadmin
npm run stageadmin:build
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

Datos cargados: sucursales LPZ, EAL, CBB (hub), SCZ, SCN (hub), SRE (simplificada) y PTI (agencia
con 10 % de comisión); servicio STD con tarifas entre LPB, VVI, CBB, SRE y POI; bus Trans Copacabana
(SRE→LPZ, LPZ→CBB, CBB→SCZ, SCZ→LPZ); clientes Tienda Kantuta SRL (crédito) y Marco Quispe (CI
6543210); talonario 500-549 de Sucre; cupones `PREPAGO-100`, `BIENVENIDA10` y `NAV26-0001..0050`;
impresora Zebra asignada a Juan; almacén central LPZ con estantes A-01-1 a A-10-4.

**Ya usados en el ensayo** (para la demo usar otros): talonario 500 → usar **501**; cupón
`PREPAGO-100` vendido → vender **`NAV26-0001`**; despacho 1 y guías 90100-90105.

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
- **StageADMIN** (`frontend/stageadmin`) es la referencia de cómo consumir la API desde React:
  cliente tipado con el contrato (`npm run stageadmin:tipos`), permisos de `/api/me` para el menú y
  errores 422 por campo en los formularios. Detalle en `docs/guia-desarrolladores.md`.

## 4. Problemas conocidos de esta máquina

| Síntoma | Causa | Qué hacer |
| --- | --- | --- |
| Subida de archivo: "failed to upload" | `php artisan serve` sin carpeta temporal | Levantar el servidor como en el paso 0 |
| `/docs/<módulo>` tarda o da 500 | Scramble arma el contrato en vivo (>30 s) | Usar los contratos exportados o `max_execution_time=300` |
| Primer pedido de ~20 s | Arranque en frío contra la base en la red | Calentar con un login antes |
| Login de un usuario: "Tu usuario está bloqueado" | Se bloqueó desde ADM-04 | `php artisan demo:preparar` lo vuelve a activar |
| `/admin` responde "StageADMIN no está compilado" | Falta el build del front | Paso 4 de la sección 0 |
| `/admin` no carga en el navegador | El navegador no resuelve `empresa-demo.courier-saas.test` | Agregar la entrada al archivo `hosts` |
| Descargar un Excel desde StageADMIN da error 500 a veces | Windows bloquea la carpeta temporal del Excel al borrarla (solo en esta máquina) | Reintentar la descarga |
