import { crearConexion } from '@comun/api/http';
import type { paths } from './schema';

/**
 * Cliente de la API del portal (`/api/cli/...`), tipado con el contrato `stagecli-api.json`
 * (`npm run tipos` lo regenera). Su token es aparte del de StageADMIN.
 */

/** Se dispara cuando la API responde 401: la sesión venció o la cerraron desde otro equipo. */
export const SESION_VENCIDA = 'stagecli:sesion-vencida';

export const { api, token, enviarFormulario, subir, descargar, urlArchivo } = crearConexion<paths>({
  claveToken: 'stagecli.token',
  eventoSesionVencida: SESION_VENCIDA,
  publicas: ['/cli/acceso', '/cli/acceso/codigo', '/cli/registro', '/cli/registro/verificar'],
});

export { datos, ErrorApi } from '@comun/api/http';
