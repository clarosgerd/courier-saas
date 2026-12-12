<?php

namespace App\Support\WhatsApp;

/**
 * Autogestión del destinatario (fase 8) -- salida por WhatsApp. Decisión
 * del usuario: Meta Cloud API como proveedor, solo salida en esta vuelta
 * (sin webhook de entrada todavía, eso necesita la firma de Meta y queda
 * para cuando se encare `mensaje_entrante`).
 *
 * Solo manda plantillas, nunca texto libre: un mensaje iniciado por la
 * empresa (no una respuesta dentro de la ventana de 24h de servicio al
 * cliente) tiene que usar una plantilla ya aprobada en Meta Business
 * Manager -- el contenido real de la plantilla se aprueba ahí, no lo
 * decide este código.
 */
interface WhatsAppSender
{
    /**
     * Nunca lanza por un rechazo del proveedor (el envío es best-effort): lo informa en el resultado.
     *
     * @param  list<string>  $parametros  valores para los {{1}}, {{2}}... de la plantilla, en orden.
     */
    public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): EnvioWhatsApp;

    /**
     * Código de un solo uso con una plantilla de AUTENTICACIÓN de Meta: el código va en el cuerpo y
     * también en el botón "Copiar código" (Meta rechaza el envío si falta en el botón).
     */
    public function enviarCodigo(string $celular, string $plantilla, string $codigo): EnvioWhatsApp;
}
