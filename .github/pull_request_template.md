<!-- Las ramas de trabajo (feat/…, fix/…) se abren contra `dev`. Solo `dev` se abre contra `main`. -->

## Qué cambia

<!-- Una o dos líneas: qué pantalla o flujo, y por qué. -->

## ¿Cambia la API?

- [ ] No: no toca rutas, requests ni respuestas.
- [ ] Sí, compatible: agrega campos o endpoints nuevos; lo que ya existe responde igual.
- [ ] Sí, **no compatible**: quita o renombra campos, cambia tipos o códigos de error. Avisado al
      equipo de frontend en: <!-- enlace -->

Si cambia la API:

- [ ] Corrí `php artisan api:contratos` y commiteé `storage/openapi/` y `docs/postman/`.
- [ ] Hay un test que cubre el cambio (y el contrato de su módulo en `tests/Feature/OpenApi/`).
- [ ] Las reglas nuevas responden 422 con mensaje en español y, si la app tiene que reaccionar, un
      `codigo` estable.

## Cómo se probó

<!-- Tests, y si se probó contra el entorno local (docker-compose.dev.yml). -->
