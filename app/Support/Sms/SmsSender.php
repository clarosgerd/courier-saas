<?php

namespace App\Support\Sms;

use App\Support\WhatsApp\EnvioWhatsApp;

/**
 * Salida por SMS (MSG-13: el remitente que no usa WhatsApp recibe su número de guía y el enlace de
 * seguimiento por SMS). Driver `log` hasta contratar un proveedor (SMS_DRIVER).
 *
 * Nunca lanza por un rechazo del proveedor (best-effort): lo informa en el resultado.
 */
interface SmsSender
{
    public function enviar(string $celular, string $texto): EnvioWhatsApp;
}
