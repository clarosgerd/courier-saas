import { crearConexion } from '@comun/api/http';
import type { paths } from './schema';

/**
 * Cliente de la API de la empresa, tipado con el contrato `stageadmin-api.json`
 * (`npm run tipos` lo regenera). Mismo dominio que la app: `/api/...`.
 */

/** Se dispara cuando la API responde 401: la sesión venció o la revocaron. */
export const SESION_VENCIDA = 'stageadmin:sesion-vencida';

export const { api, token, enviarFormulario, subir, descargar } = crearConexion<paths>({
  claveToken: 'stageadmin.token',
  eventoSesionVencida: SESION_VENCIDA,
  publicas: ['/login'],
});

export { datos, ErrorApi } from '@comun/api/http';
