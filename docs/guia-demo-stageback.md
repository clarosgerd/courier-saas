# Guía de demo — StageBACK (backoffice del SaaS)

StageBACK es el panel del **super admin de la plataforma**: da de alta empresas (cada una con su
base de datos y su subdominio), aprueba las que se registran solas, administra los planes, mira la
salud de cada empresa y mantiene los catálogos comunes a todas.

A diferencia del resto (StageADMIN, StageLOG, StageCLI…, que son API para apps React/Android),
StageBACK ya tiene pantallas propias dentro del mismo Laravel (Livewire). Además expone la API
`admin-saas` para un frontend propio, si se decide hacerlo (ver sección 4).

Duración: unos 20 minutos. Audiencia: equipo técnico y de frontend.

---

## 0. Antes de empezar

Lo mismo que la demo de la operación (`docs/guia-demo.md`, paso 0), más:

1. **Docker Desktop abierto** (Redis corre ahí). Si la PC se reinició, abrirlo antes que nada.
2. **Servidor y cola** levantados (comandos del paso 0 de `docs/guia-demo.md`).
3. **En el archivo hosts**, además de `courier-saas.test` y `empresa-demo.courier-saas.test`:

   ```text
   127.0.0.1 admin.courier-saas.test
   ```

   Cada empresa nueva que se cree en la demo necesita su línea (`127.0.0.1 {slug}.courier-saas.test`)
   para poder abrir su API desde el navegador o Postman. Para el guion alcanza con la de la empresa
   que se cree en el paso B (ver la sugerencia de nombre ahí).
4. **Usuario super admin.** Los de StageBACK son distintos de los usuarios de las empresas. Para
   crear uno, o para darle una contraseña nueva si no se recuerda (la imprime una sola vez):

   ```bash
   php artisan stageback:crear-admin super@courier-saas.test --restablecer
   ```

5. **Calentar**: abrir una vez http://admin.courier-saas.test:8000/login y
   http://courier-saas.test:8000/registro (el primer pedido tarda unos 20 s).
6. **Correo (opcional).** Los avisos por correo (cambio de plan, contraseña regenerada, solicitud
   aprobada) salen por `localhost:1025`. Sin un capturador de correo como Mailpit, la pantalla
   avisa que "no se pudo enviar el aviso" y el cambio se hace igual. Para mostrarlos, levantar
   Mailpit y abrir http://localhost:8025:

   ```bash
   docker run -d --name mailpit -p 1025:1025 -p 8025:8025 axllent/mailpit
   ```

### Datos con los que arranca

| Empresa (subdominio)  | Estado     | Para qué sirve en la demo                        |
| --------------------- | ---------- | ------------------------------------------------ |
| `empresa-demo`        | Activa     | La de la demo de operación; tiene datos y uso.   |
| `segunda-empresa`     | Activa     | Otra empresa, para comparar.                     |
| `courier-numero`      | En prueba  | Empresa en período de prueba (trial).            |
| `firts-empresa`       | Suspendida | Para mostrar qué ve una empresa suspendida.      |

Planes: **Inicial**, **Profesional** y **Empresa**.

---

## 1. Guion

### A. Ingreso y listado de empresas (BCK-01) — 2 min

1. Abrir http://admin.courier-saas.test:8000 → redirige al login. Entrar con el super admin.
2. **Empresas**: nombre, sigla, plan, estado y fecha de alta, con filtro en vivo.
3. Punto para el equipo: cada fila es una **base de datos separada** (multi-tenant por base). El
   listado no abre esas bases; sale todo de la base central.

### B. La empresa se registra sola y se aprueba (registro público + Solicitudes) — 5 min

1. En otra pestaña, abrir la landing http://courier-saas.test:8000 y ir a **Registro**.
2. Completar como si fuera un courier nuevo, por ejemplo: empresa **Rápido Express**, subdominio
   `rapido-express`, plan **Profesional**, nombre y correo de contacto, teléfono y ciudad.
   Muestra "solicitud enviada". Todavía no se creó nada.
3. Volver a StageBACK → **Solicitudes**: aparece pendiente.
4. **Aprobar**. Acá pasa el alta real y tarda unos segundos: se crea la base de la empresa con
   todo el esquema y los catálogos, su subdominio y su administrador.
5. La pantalla muestra **una sola vez** el correo del admin y su **contraseña temporal** (no se
   guarda en ningún lado). Copiarla.
6. (Opcional, técnico) Con la línea `127.0.0.1 rapido-express.courier-saas.test` en hosts, probar
   el login de la empresa nueva:

   ```bash
   curl -X POST http://rapido-express.courier-saas.test:8000/api/login \
     -H "Accept: application/json" -H "Content-Type: application/json" \
     -d '{"email":"<correo del admin>","password":"<contraseña temporal>"}'
   ```

   Responde con el token y el perfil del usuario con `debe_cambiar_password: true`: la app de la
   empresa lo obliga a cambiarla en el primer ingreso.

Variante: **Rechazar** una solicitud pide el motivo.

### C. Alta manual con el asistente (BCK-02) — 3 min

Para clientes que se venden por fuera del registro público.

1. **Empresas → Nueva empresa**. Cuatro pasos:
   - **Datos**: nombre, subdominio (slug) y dominio propio opcional.
   - **Plan**: plan y estado inicial (prueba, activa o suspendida).
   - **Administrador**: nombre y correo.
   - **Confirmación**: resumen y **Crear**.
2. Igual que al aprobar: muestra una vez la contraseña temporal del admin.
3. Validaciones a mostrar: subdominio repetido o reservado (`admin` es el de StageBACK), correo
   inválido.

### D. Ficha de una empresa — 4 min

Abrir **empresa-demo** desde el listado.

1. **Uso del mes contra el plan**: guías emitidas, las incluidas en el plan y el excedente a precio
   de referencia. Es solo medición: el cobro del SaaS no está en esta versión.
2. **Administradores** de la empresa (viven en la base de la empresa; la ficha la abre solo para
   esto). **Regenerar contraseña** de un admin: muestra la nueva una sola vez.
3. **Editar**: nombre, plan y dominio propio. Al cambiar el plan se avisa por correo a los admins
   activos (ver paso 0.6).
4. **Suspender** → abrir cualquier endpoint de esa empresa, por ejemplo
   http://firts-empresa.courier-saas.test:8000/api/web/inicio (ya suspendida): responde
   **403 "Esta empresa está suspendida. Contactate con soporte."**, incluido el login. **Reactivar**
   la devuelve a activa.

   > No suspender `empresa-demo` en medio de la demo: es la que usa la demo de operación. Para
   > mostrarlo en vivo, usar la empresa recién creada en B o `segunda-empresa`.

Punto para el equipo: si la base de una empresa no responde, la ficha se abre igual (es justo
donde se diagnostica) y muestra el uso y los admins como no disponibles.

### E. Planes — 2 min

1. **Planes**: nombre, descripción, precio mensual, guías incluidas, precio por guía extra,
   características (una por línea), orden, y si es **activo** y **público**.
2. Lo público aparece en la landing y en el registro. Desactivar un plan lo saca de la oferta sin
   tocar a las empresas que ya lo tienen; un plan con empresas no se puede borrar.

### F. Monitoreo (BCK-03) — 2 min

1. **Monitoreo**: por empresa, uso del mes y excedente, si su base responde y los trabajos de la
   cola que fallaron (últimas 24 h y total). **Refrescar** vuelve a medir.
2. Punto técnico: los fallos de la cola son centrales pero cada uno sabe de qué empresa es, así que
   un fallo se atribuye a su empresa sin entrar a su base.

### G. Catálogos centrales (BCK-04) — 2 min

1. **Catálogos**: países, ciudades, tipos de documento, estados de tracking, motivos de no
   entrega, tipos de carga y de embalaje. Es el maestro común a todas las empresas.
2. Agregar o editar una fila (por ejemplo, un motivo de no entrega nuevo) y **Sincronizar**: se
   copia a todas las empresas.
3. No hay borrado a propósito: la sincronización nunca borra del lado de las empresas, así que una
   baja centralizada sería engañosa.

---

## 2. Qué decir si preguntan

- **¿Se puede entrar a una empresa "como soporte"?** No en esta versión (decisión tomada; queda
  para una fase aparte).
- **¿El SaaS les cobra a las empresas?** Todavía no: los planes miden el uso y el excedente con
  precios de referencia, pero no hay cobro ni facturación del SaaS.
- **¿El alta crea la primera sucursal?** No. La crea la empresa desde su panel (StageADMIN, puesta
  en marcha).
- **¿Dónde quedan las contraseñas temporales?** En ningún lado: se muestran una vez. Si se pierde,
  se regenera desde la ficha.

---

## 3. Notas para el frontend

- Hoy StageBACK son pantallas Livewire dentro del backend. Para hacerlo en React existe la API
  **admin-saas** en el dominio central (`http://courier-saas.test:8000/api`): login del super admin,
  empresas (listar, crear, ver, editar, suspender, reactivar, uso, salud) y catálogos (listar,
  crear, editar, sincronizar).
- Contrato: `storage/openapi/admin-saas-api.json`; mock con `npm run mock:admin-saas`
  (puerto 4011).
- **Faltan en la API** (solo existen como pantalla): **planes** y **solicitudes del registro**. Si
  se hace el frontend en React, hay que pedirlos antes (flujo de la sección 5 de
  `docs/guia-desarrolladores.md`).

---

## 4. Problemas conocidos

| Síntoma                                              | Causa y solución                                                                                                                             |
| ---------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| Error 500 en todo, con `RedisException` en el log    | Docker Desktop cerrado: abrirlo (Redis corre ahí).                                                                                           |
| `no pg_hba.conf entry for host …` al arrancar        | La PC cambió de IP y el Postgres no la acepta: agregar la red en `pg_hba.conf` del servidor de base y recargar, o fijar la IP de la PC.        |
| "No se pudo enviar el aviso por correo"              | No hay capturador de correo en `localhost:1025` (paso 0.6). El cambio se hizo igual.                                                          |
| La empresa nueva no abre en el navegador             | Falta su línea `127.0.0.1 {slug}.courier-saas.test` en el archivo hosts.                                                                      |
| Aprobar o crear tarda                                | Es normal: crea una base de datos completa y corre todas sus migraciones.                                                                     |
| Super admin no recuerda la contraseña                | `php artisan stageback:crear-admin <correo> --restablecer`.                                                                                   |
