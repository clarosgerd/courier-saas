<?php

namespace App\Support\Sms;

use App\Support\WhatsApp\EnvioWhatsApp;
use Illuminate\Support\Facades\Log;

/** SMS sin proveedor real configurado (SMS_DRIVER=log): queda en el log. */
class LogSmsSender implements SmsSender
{
    public function enviar(string $celular, string $texto): EnvioWhatsApp
    {
        Log::info('SMS (driver log, sin proveedor real configurado -- ver SMS_DRIVER)', ['celular' => $celular, 'texto' => $texto]);

        return new EnvioWhatsApp(ok: true);
    }
}
