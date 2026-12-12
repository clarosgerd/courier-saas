# Guía de WhatsApp — configuración y plantillas

Para quien configura WhatsApp en la plataforma: la cuenta de Meta, el servidor y las plantillas.
También para el administrador de cada empresa, que configura sus avisos en StageADMIN (sección 7).

El dominio de producción es `nexsolcargo.com`.

## 1. Cómo funciona

- **Un solo número de WhatsApp para toda la plataforma.** Todas las empresas envían desde el mismo
  número, que se configura una vez en el servidor (`.env`). Las respuestas que escriben los clientes
  llegan a la empresa que les mandó el mensaje.
- **Solo se envían plantillas aprobadas por Meta.** WhatsApp no deja que una empresa le escriba
  primero a alguien con un texto libre: cada aviso sale de una plantilla que Meta revisó y aprobó.
- **Hay dos tipos de plantillas:**
  - **Plantillas fijas de la plataforma** (sección 6): códigos de acceso, invitaciones, reclamos,
    constancias. Tienen un nombre fijo, se crean una vez en Meta y valen para todas las empresas.
  - **Avisos de seguimiento por empresa** (sección 7): registrado, en camino, entregado, etc. Cada
    empresa decide en StageADMIN cuáles usa y con qué texto.
- **Todo sale por la cola.** Si Meta falla o tarda, la operación (crear la guía, entregar) no se
  frena. El resultado de cada envío (enviado, entregado, leído, fallido) llega después por el webhook.
- **Mientras no esté configurado**, con `WHATSAPP_DRIVER=log`, no se envía nada: cada mensaje queda
  escrito en `storage/logs/laravel.log`. Sirve para probar sin gastar.

## 2. Lo que hace falta en Meta

1. **Una cuenta de Meta Business** (business.facebook.com) a nombre de la empresa que opera la
   plataforma, **verificada** (Configuración del negocio → Centro de seguridad → Verificación). Sin
   verificación, Meta limita los envíos a 250 destinatarios distintos por día.
2. **Un número de teléfono** que no esté usado en la app de WhatsApp común ni en WhatsApp Business del
   celular. Si lo está, hay que borrar esa cuenta antes. Recibe un código por SMS o llamada para
   registrarlo.
3. **Una app en Meta for Developers** (developers.facebook.com → Mis apps → Crear app → tipo
   *Empresa*), vinculada a la cuenta de Meta Business, con el producto **WhatsApp** agregado.
4. En la app, **WhatsApp → Configuración de la API**: agregá el número del paso 2. Anotá el
   **Identificador del número de teléfono** (*Phone number ID*), no el número en sí.
5. **Un método de pago** en la cuenta de WhatsApp (Configuración del negocio → Cuentas de WhatsApp →
   Pago). Meta cobra por cada plantilla entregada (sección 10).

## 3. Las credenciales

### 3.1 Token permanente

El token que muestra la pantalla de la API dura 24 horas: sirve para probar, no para producción.
Para un token que no vence:

1. Configuración del negocio → **Usuarios → Usuarios del sistema → Agregar**. Nombre `nexsolcargo-api`,
   rol **Administrador**.
2. **Asignar activos**: la app (control total) y la cuenta de WhatsApp (control total).
3. **Generar token**: elegí la app, vencimiento **Nunca** y los permisos
   `whatsapp_business_messaging` y `whatsapp_business_management`.
4. Copialo y guardalo en el gestor de contraseñas. Meta no lo vuelve a mostrar.

### 3.2 App secret y token de verificación

- **App secret**: en la app, Configuración de la app → Básica → **Clave secreta de la app** →
  Mostrar. La plataforma lo usa para comprobar que los avisos del webhook vienen de Meta.
- **Token de verificación**: lo inventás vos, cualquier texto largo y aleatorio (por ejemplo, la
  salida de `openssl rand -hex 24`). Va en el `.env` y en Meta (paso 5).

## 4. El servidor (`.env`)

```dotenv
WHATSAPP_DRIVER=meta
WHATSAPP_META_TOKEN=EAAG...                 # el token permanente (3.1)
WHATSAPP_META_PHONE_NUMBER_ID=1234567890    # el identificador del número, no el número
WHATSAPP_META_APP_SECRET=...                # 3.2
WHATSAPP_META_VERIFY_TOKEN=...              # 3.2, el que inventaste
```

Después:

```bash
php artisan config:cache && php artisan queue:restart
```

`WHATSAPP_META_API_VERSION` (por defecto `v21.0`) solo se cambia si Meta retira esa versión: avisa
con meses de anticipación.

## 5. El webhook

El webhook es la dirección a la que Meta avisa qué pasó con cada mensaje y por la que llegan las
respuestas. Se configura una sola vez para toda la plataforma.

1. En la app de Meta: **WhatsApp → Configuración → Webhook → Editar**.
2. **URL de devolución de llamada:** `https://nexsolcargo.com/api/webhooks/meta/whatsapp`
3. **Token de verificación:** el mismo de `WHATSAPP_META_VERIFY_TOKEN`.
4. **Verificar y guardar.** Si falla, revisá que el `.env` tenga el token, que corriste
   `config:cache` y que la URL abre con HTTPS válido.
5. En **Campos del webhook**, suscribí:
   - `messages`: estados de lo enviado (entregado, leído, fallido) y respuestas de los clientes.
   - `message_template_status_update`: aprobación o rechazo de las plantillas. La plataforma
     actualiza sola el estado en StageADMIN.

Qué hace la plataforma con cada aviso:

| Aviso de Meta | Qué pasa |
| --- | --- |
| Mensaje entregado, leído o fallido | Se actualiza el estado del envío y la estadística de la plantilla |
| El cliente responde o toca un botón | Queda en la empresa que le escribió. Los toques de botón cuentan como clic |
| Plantilla aprobada o rechazada | Cambia su estado en StageADMIN en todas las empresas que la usan |

Un mensaje de alguien a quien ninguna empresa le escribió en los últimos 30 días no se asigna a
nadie: queda solo en el log.

## 6. Plantillas fijas de la plataforma

Se crean **una vez**, en el **WhatsApp Manager** (Configuración del negocio → Cuentas de WhatsApp →
WhatsApp Manager → **Plantillas de mensajes → Crear plantilla**). Valen para todas las empresas.

### 6.1 Reglas para que Meta las apruebe y la plataforma las pueda enviar

- **Nombre:** exactamente el de la tabla. Minúsculas, números y guion bajo.
- **Idioma: "Spanish" (`es`).** No "Spanish (ARG)", "Spanish (MEX)" ni "Spanish (SPA)": la plataforma
  envía siempre con el código `es`, y con otro idioma Meta responde que la plantilla no existe.
- **Categoría:** *Utilidad*, salvo `codigo_acceso`, que es *Autenticación*. No uses *Marketing*:
  cuesta más y el cliente puede bloquearlas.
- **Variables:** solo en el **cuerpo**, como `{{1}}`, `{{2}}`…, en el orden de la tabla y la misma
  cantidad. Si sobra o falta una, Meta rechaza cada envío.
- **El cuerpo no puede empezar ni terminar con una variable.** Ponele un punto o una frase después.
- **Sin variables en el encabezado** y sin imagen ni documento: la plataforma manda solo el cuerpo.
- **Botones:** solo fijos (respuesta rápida o URL fija). Los botones con una parte de la URL variable
  no funcionan, porque la plataforma no manda ese dato.
- **Ejemplos:** Meta pide un valor de ejemplo por variable. Usá datos creíbles (un nombre, un número
  de guía). Con ejemplos vacíos o raros suele rechazar.

### 6.2 La lista

Si una plantilla necesita otro nombre en Meta, se cambia con la variable de entorno de la última
columna. Los textos son sugerencias: se pueden reescribir, respetando las variables.

| Plantilla | Cuándo se envía | Variables | Texto sugerido | Variable de entorno |
| --- | --- | --- | --- | --- |
| `codigo_acceso` | Ingreso al portal del cliente (StageCLI) | `{{1}}` código | *Plantilla de autenticación de Meta (ver 6.3)* | `WHATSAPP_PLANTILLA_CODIGO_ACCESO` |
| `invitacion_cliente` | Un cliente invita a otro usuario de su NIT | `{{1}}` nombre · `{{2}}` cuenta · `{{3}}` empresa | Hola {{1}}, te sumaron a la cuenta de {{2}} en {{3}}. Ya podés entrar al portal con tu celular. | `WHATSAPP_PLANTILLA_INVITACION_CLIENTE` |
| `cliente_aprobado` | StageADMIN aprueba un alta de cliente | `{{1}}` nombre · `{{2}}` empresa | Hola {{1}}, tu cuenta en {{2}} quedó aprobada. Ya podés hacer tus envíos. | `WHATSAPP_PLANTILLA_CLIENTE_APROBADO` |
| `cliente_rechazado` | StageADMIN rechaza un alta | `{{1}}` nombre · `{{2}}` empresa · `{{3}}` motivo | Hola {{1}}, no pudimos aprobar tu cuenta en {{2}}. Motivo: {{3}}. Escribinos si necesitás ayuda. | `WHATSAPP_PLANTILLA_CLIENTE_RECHAZADO` |
| `servicio_habilitado` | Se aprueba un servicio pedido por el cliente | `{{1}}` servicio · `{{2}}` empresa | Tu servicio {{1}} en {{2}} ya está habilitado. | `WHATSAPP_PLANTILLA_SERVICIO_HABILITADO` |
| `servicio_rechazado` | Se rechaza ese pedido | `{{1}}` servicio · `{{2}}` empresa · `{{3}}` motivo | No pudimos habilitar el servicio {{1}} en {{2}}. Motivo: {{3}}. | `WHATSAPP_PLANTILLA_SERVICIO_RECHAZADO` |
| `aviso_remitente` | Novedad de un envío, al remitente | `{{1}}` empresa · `{{2}}` guía · `{{3}}` destinatario · `{{4}}` estado | {{1}}: tu envío {{2}} para {{3}} está {{4}}. | `WHATSAPP_PLANTILLA_AVISO_REMITENTE` |
| `reclamo_actualizado` | Novedad de un reclamo | `{{1}}` Nº de reclamo · `{{2}}` guía · `{{3}}` novedad | Tu reclamo {{1}} de la guía {{2}} tiene novedades: {{3}}. | `WHATSAPP_PLANTILLA_RECLAMO_ACTUALIZADO` |
| `devolucion_enlace` | Se genera una devolución, al que devuelve | `{{1}}` nombre · `{{2}}` empresa · `{{3}}` guía de retorno · `{{4}}` enlace | Hola {{1}}, {{2}} generó la guía de retorno {{3}}. Seguila en {{4}} . | `WHATSAPP_PLANTILLA_DEVOLUCION_ENLACE` |
| `constancia_entrega` | Entrega en ventanilla, si se pide constancia | `{{1}}` guía · `{{2}}` quién retiró · `{{3}}` fecha y hora | La guía {{1}} fue retirada por {{2}} el {{3}}. Gracias por elegirnos. | `WHATSAPP_PLANTILLA_CONSTANCIA_ENTREGA` |
| `enlace_destinatario` | Se envía al destinatario el enlace de autogestión | `{{1}}` guía · `{{2}}` enlace | Tenés un envío con la guía {{1}}. Elegí cómo y cuándo recibirlo en {{2}} . | `WHATSAPP_PLANTILLA_ENLACE_DESTINATARIO` |
| `guia_dividida` | StageLOG divide una guía en dos | `{{1}}` guía original · `{{2}}` guía nueva · `{{3}}` motivo | Tu envío {{1}} se dividió: parte sigue con la guía {{2}}. Motivo: {{3}}. | `WHATSAPP_PLANTILLA_GUIA_DIVIDIDA` |
| `respuesta_contacto` | StageADMIN responde un mensaje de Contáctenos por WhatsApp | `{{1}}` nombre · `{{2}}` Nº de mensaje · `{{3}}` respuesta | Hola {{1}}, sobre tu consulta {{2}}: {{3}}. | `WHATSAPP_PLANTILLA_RESPUESTA_CONTACTO` |
| `box_paquete_sin_identificar` | StageBOX: llega a Miami un paquete que podría ser del cliente | `{{1}}` nombre · `{{2}}` tracking · `{{3}}` código | Hola {{1}}, llegó a nuestro depósito de Miami un paquete con tracking {{2}} (código {{3}}). ¿Es tuyo? Respondé este mensaje. | `WHATSAPP_PLANTILLA_BOX_SIN_IDENTIFICAR` |

En los textos que terminan con un enlace se dejó un espacio antes del punto (`{{2}} .`) para que el
punto no quede pegado a la dirección y la rompa.

### 6.3 La plantilla del código de acceso

`codigo_acceso` va en la categoría **Autenticación**. Meta arma el texto ("*123456* es tu código de
verificación") y agrega el botón **Copiar código**: vos solo elegís el idioma (Spanish) y la opción
de copiar código.

La plataforma manda el código en el cuerpo y en el botón, como exige Meta para las plantillas de
autenticación. Elegí el botón **Copiar código**: las opciones *Autocompletar* y *Sin toque* piden
además los datos de una app de Android y no aplican al portal web.

Para probarla, entrá al portal del cliente (`https://{empresa}.nexsolcargo.com/cliente`) con tu
celular: el código tiene que llegar por WhatsApp con el botón para copiarlo.

### 6.4 Cuándo se puede usar

Meta tarda de minutos a 48 horas en aprobar. Mientras una plantilla fija no esté aprobada, ese aviso
falla y el error queda en el log. La operación sigue funcionando igual.

## 7. Avisos de seguimiento (cada empresa, en StageADMIN)

Cada empresa decide qué avisos le llegan a sus destinatarios y con qué texto, en **StageADMIN →
WhatsApp y avisos** (solo el administrador).

### 7.1 Los eventos

| Evento | Cuándo se envía |
| --- | --- |
| Registrado | Se creó la guía |
| Día de entrega con ventana | A las 07:00 del día de entrega, con la ventana horaria |
| En camino | El envío salió a reparto |
| A 2 paradas | Al mensajero le quedan 2 entregas antes de la del destinatario |
| Entregado | Se entregó el envío |
| Intento fallido | No se pudo entregar |
| Cambio confirmado | Se aplicó el cambio que pidió el destinatario |
| Cambio pendiente de aprobación | El cambio pedido espera aprobación de la empresa |
| Paquete en Miami | StageBOX: la compra llegó al warehouse de Miami |
| Embarque del casillero | StageBOX: el paquete salió, está en aduana, liberado o recibido en Bolivia |
| Paquete listo para retirar | StageBOX: listo en la sucursal |
| Guía asistida (al remitente) | El mensajero armó la guía con el remitente: le llega el número, el seguimiento y el total |
| Llegada a aeropuerto | StageAIR: la carga llegó completa al aeropuerto de destino |

Un evento sin plantilla configurada simplemente no envía nada.

### 7.2 Variables

En StageADMIN el texto se escribe con nombres:

| Variable | Qué pone |
| --- | --- |
| `{nombre}` | Nombre del destinatario (en la guía asistida, el del remitente) |
| `{guia}` | Número de guía |
| `{ventana}` | Ventana horaria de entrega, por ejemplo `09:00–12:00` |
| `{enlace}` | Enlace de seguimiento en el sitio de la empresa |
| `{detalle}` | Detalle del aviso. StageBOX: tienda, peso e importe. Guía asistida: el total |

Meta no usa nombres sino números. **Cada variable distinta pasa a ser `{{1}}`, `{{2}}`… en el orden
en que aparece por primera vez en el texto.** La pantalla lo muestra en *Variables en Meta*.

Ejemplo para **En camino**:

- En StageADMIN: `Hola {nombre}, tu envío {guia} ya está en camino. Seguilo en {enlace} .`
- En Meta: `Hola {{1}}, tu envío {{2}} ya está en camino. Seguilo en {{3}} .`

Los dos textos tienen que decir lo mismo con las variables en el mismo orden. Lo que sale por
WhatsApp es el texto de Meta; el de StageADMIN se usa para la vista previa y el historial de la guía.

### 7.3 Paso a paso para un evento

1. **Escribí el texto** en StageADMIN → WhatsApp y avisos → el evento. Usá **Vista previa** para
   verlo con datos de ejemplo y anotá el orden de *Variables en Meta*.
2. **Creá la plantilla en Meta** (WhatsApp Manager), con las reglas de 6.1, el mismo texto con
   `{{1}}`, `{{2}}`… y un nombre, por ejemplo `en_camino`. Enviala a revisión.
3. **Volvé a StageADMIN**: cargá el **nombre en Meta** (`en_camino`), estado **Pendiente** y
   **Activa**. Guardá.
4. **Cuando Meta la aprueba**, el estado pasa solo a **Aprobada** (por el webhook). Si no cambia,
   ponelo a mano.
5. **Enviar prueba** a tu celular. Llega con datos de ejemplo.

Desde ese momento, el aviso sale solo con cada guía en ese estado.

### 7.4 Varias empresas con el mismo número

El número es uno, pero las plantillas se pueden compartir o no:

- **Texto genérico, sin el nombre de la empresa** (por ejemplo, el de 7.2): una sola plantilla
  `en_camino` en Meta sirve para todas las empresas. Cada una carga el mismo nombre en StageADMIN.
- **Texto con el nombre de la empresa** ("Hola {nombre}, *Transportes Andes* te avisa…"): las
  variables no incluyen la empresa, así que el nombre va escrito en el texto. Cada empresa necesita
  su propia plantilla en Meta, con un prefijo: `andes_en_camino`, `sur_en_camino`.

Recomendación: empezá con plantillas genéricas compartidas. Son menos plantillas que mantener y
Meta las aprueba una sola vez.

### 7.5 Estadística

Cada plantilla muestra cuántos mensajes se enviaron, se entregaron, se leyeron y fallaron, y cuántos
clics tuvieron los botones. Viene de los avisos del webhook (sección 5).

## 8. Comprobar que todo funciona

1. `WHATSAPP_DRIVER=meta`, `config:cache` y `queue:restart` (sección 4).
2. El webhook verificado en Meta y suscripto a los dos campos (sección 5).
3. En una empresa de prueba: configurá **Registrado** (sección 7.3) y **Enviar prueba** a tu celular.
4. Creá una guía con tu celular como destinatario: tiene que llegarte el aviso de Registrado.
5. En StageADMIN → WhatsApp y avisos, la estadística de Registrado muestra el envío como entregado
   y, cuando lo abrís, como leído.
6. Respondé el mensaje desde el celular: la respuesta queda registrada en la empresa.

## 9. Errores frecuentes

Los errores de envío quedan en `storage/logs/laravel.log` como `WhatsApp (Meta Cloud API): fallo el
envio`, con el mensaje de Meta.

| Mensaje o síntoma | Causa | Solución |
| --- | --- | --- |
| `Template name does not exist in the translation` | El nombre no coincide o la plantilla no está en idioma `es` | Revisá el nombre y que el idioma sea "Spanish" a secas (6.1) |
| `Number of parameters does not match` | La plantilla de Meta tiene otra cantidad de `{{n}}` | Igualá las variables con la tabla de 6.2 o con *Variables en Meta* (7.2) |
| `Invalid OAuth access token` / `Session has expired` | Token vencido o de 24 h | Token permanente (3.1) |
| `Recipient phone number not in allowed list` | La app está en modo desarrollo con el número de prueba de Meta | Usar el número propio (paso 2.4) |
| El webhook no se verifica | Token distinto, caché vieja o certificado inválido | `WHATSAPP_META_VERIFY_TOKEN`, `config:cache` y HTTPS (sección 5) |
| El estado queda en "Enviado" y nunca pasa a "Entregado" | Falta el webhook o el campo `messages` | Sección 5 |
| La plantilla quedó "Pendiente" en StageADMIN aunque Meta la aprobó | Falta el campo `message_template_status_update` | Suscribilo, o marcala aprobada a mano |
| No sale nada y no hay error | La cola está caída o `WHATSAPP_DRIVER=log` | `sudo supervisorctl status` y el `.env` |
| Un aviso de seguimiento no sale | La plantilla del evento no está **Activa** y **Aprobada**, o la guía no tiene celular del destinatario | StageADMIN → WhatsApp y avisos |

Los celulares se guardan como los tipea el usuario (8 dígitos). La plataforma les antepone el `591`
de Bolivia al enviar, así que no hace falta cargarlo.

## 10. Costos

Meta cobra **por cada plantilla entregada**, con una tarifa según la categoría y el país del
destinatario. *Utilidad* y *Autenticación* son las más baratas; *Marketing*, la más cara. Una
plantilla de *Utilidad* enviada mientras el cliente tiene abierta una conversación (escribió en las
últimas 24 horas) no se cobra.

Las tarifas para Bolivia están en la documentación de precios de WhatsApp Business. Revisalas antes
de activar los avisos más frecuentes, como *A 2 paradas* o *Día de entrega*: cada evento activo es un
mensaje cobrado por guía.
