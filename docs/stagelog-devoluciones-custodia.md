# StageLOG · LOG-14 Devoluciones y custodia

Guía para quien arma la pantalla LOG-14 (app React de StageLOG) y para quien configura la operación.
El contrato completo está en `storage/openapi/stagelog-api.json` (grupo **LOG-14 Devoluciones y
custodia**) y en la colección Postman `docs/postman/StageLOG.postman_collection.json`.

## Qué resuelve

Un envío que no se pudo entregar termina de una de dos formas:

- **Devolución**: vuelve al remitente con una guía nueva (guía de retorno).
- **Custodia**: queda guardado en una sucursal hasta que lo retiren, con un plazo y un cargo por
  almacenaje. Si nadie lo retira, al vencer se devuelve, se destruye o se remata.

## Pantalla: `GET /log/devoluciones?sucursal_id=`

Dos pestañas, las dos de la sucursal elegida en la barra superior.

### En devolución

| Bloque | Qué trae | Acción |
|---|---|---|
| `por_devolver` | Envíos con intento fallido (NEN) que agotaron los intentos (parámetro `operacion.intentos_max_entrega`, 3 por defecto) o que el destinatario rechazó. Trae intentos y el último motivo. | **Iniciar devolución** |
| `en_curso` | Envíos ya en devolución (DEV), con el número y el estado de su guía de retorno. | — |

**Iniciar devolución** (`POST /log/devoluciones/guias/{guia}/iniciar`, con `motivo`):

- Crea la guía de retorno desde la sucursal donde está el paquete hasta el remitente (su dirección
  de recojo, si la tenía). Queda enlazada a la original y es de retorno.
- La paga el cliente: **por cobrar** al recibirla, o **a su crédito** si es un cliente con crédito.
- La original pasa a "En devolución" (DEV) y se cancelan sus entregas pendientes. Si estaba en
  custodia, la custodia se cierra como DEVUELTA (con el almacenaje acumulado como cargo de la guía).
- La guía de retorno sigue el circuito normal: lectura en almacén, consolidación, despacho, etc.

También se puede devolver un envío que está en custodia (antes de que venza).

### En custodia

Cada fila: guía, destinatario, piezas, motivo, desde, **días en custodia**, **vence**, **días
restantes**, **vencida**, prórrogas, **cargo acumulado** y **acción al vencer**.

| Acción | Endpoint | Notas |
|---|---|---|
| Pasar a custodia | `POST /log/devoluciones/custodia` | Por número de guía. El envío tiene que estar en la sucursal (ALD, ARR o NEN). Motivo: `NO_RECLAMADO`, `RETIRO_SUCURSAL`, `RETENIDO` o `RECHAZADO`. Acción al vencer: `DEVOLVER` (por defecto), `DESTRUIR` o `REMATAR`. |
| Extender plazo | `POST /log/devoluciones/custodia/{id}/extender` | `dias` (1 a 180) y `motivo`; queda en las observaciones y suma una prórroga. |
| Registrar retiro en sucursal | `POST /log/devoluciones/custodia/{id}/retiro` | Es la entrega en ventanilla: leer todas las piezas, quién retira (nombre y CI) y el cobro (ver abajo). |
| Destruir o rematar | `POST /log/devoluciones/custodia/{id}/cerrar` | Solo cuando ya venció. La guía se anula con el motivo ("Destruida al vencer la custodia"). |

Al pasar a custodia, el envío queda **para retirar en esa sucursal**: aparece también en la
ventanilla del mostrador (StageADMIN · ADM-21, `GET /mostrador/retiros`), y entregarlo desde ahí
cierra la custodia igual que desde StageLOG.

## Cargo por almacenaje

```
cargo = máx(0, días en custodia − días gratis) × tarifa por día
```

- **Días gratis** (`operacion.custodia_dias_gratis`, 3 por defecto) y **tarifa por día**
  (`operacion.custodia_cargo_diario`, Bs 5 por defecto) se configuran en StageADMIN → Empresa →
  Parámetros. Cada custodia guarda los valores vigentes cuando empezó: cambiar el parámetro no
  afecta a las que ya están en curso.
- Plazo: `operacion.dias_custodia` (30 por defecto) desde el día en que entra.
- Los días se cuentan en hora de La Paz.

### Cómo se cobra

Al retirar en ventanilla (desde LOG-14 o desde el mostrador), el almacenaje se suma a lo que hay que
cobrar, junto con el envío por cobrar (COLLECT) y el contra entrega (COD) si los hay:

- Sin indicar el medio de cobro, la entrega responde 422 en `cobro.medio` con el total a cobrar.
- **Efectivo** (`recibido`, devuelve el `cambio`) o **QR** (`referencia`).
- Se registra un pago de concepto **ALMACENAJE**, que entra al cierre de caja del mostrador y al
  reporte de cobros por medio (filtro `concepto=ALMACENAJE`).
- Se **factura** a quien retira, en la misma factura que el envío por cobrar (el contra entrega no se
  factura: es el valor de la mercadería).
- La custodia se cierra como RETIRADA con el cargo cobrado, y la guía suma un cargo ALMACENAJE.

Si la custodia termina en devolución, el almacenaje queda como cargo de la guía original (no se
cobra en ese momento).

## Vencimiento automático

El comando `custodia:vencer` corre todos los días a las 06:30 en cada empresa
(`tenants:run custodia:vencer`, ya agendado en el scheduler):

- Custodias vencidas con acción **DEVOLVER**: se inicia la devolución sola (motivo "Venció la custodia
  sin que la retiren").
- Con **DESTRUIR** o **REMATAR**: no se hace nada automático; aparecen como vencidas en la pestaña
  para que alguien lo confirme con "Destruir o rematar".

En producción hace falta el cron del scheduler (`php artisan schedule:run` cada minuto).

## Permisos

| Permiso | Para qué | Roles de sistema |
|---|---|---|
| `devolucion.gestionar` | Toda la pantalla LOG-14 | despachador, operador (y admin) |

Con un rol limitado a algunas sucursales, cada acción exige el permiso en la sucursal de la custodia
o del envío (403 `SIN_PERMISO` si no).

## Estados

| Custodia | Significado |
|---|---|
| VIGENTE | En la sucursal, esperando retiro |
| RETIRADA | La retiró el destinatario (o alguien con su CI) en ventanilla |
| DEVUELTA | Volvió al remitente con una guía de retorno |
| DESTRUIDA / REMATADA | Venció y se destruyó o remató; la guía quedó anulada |

| Guía | En LOG-14 |
|---|---|
| NEN | Intento fallido (puede estar "por devolver") |
| CUS | En custodia |
| DEV | En devolución al remitente |
| ANU | Destruida o rematada al vencer la custodia |
