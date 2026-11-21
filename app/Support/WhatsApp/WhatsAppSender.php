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
    /** @param  list<string>  $parametros  valores para los {{1}}, {{2}}... de la plantilla, en orden. */
    public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): void;
}
