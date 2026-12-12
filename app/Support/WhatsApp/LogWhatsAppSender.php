<?php

namespace App\Support\WhatsApp;

use Illuminate\Support\Facades\Log;

/** Driver por defecto ('log') -- mismo criterio que el driver 'log' de Mail: no revienta nada mientras no haya credenciales reales de Meta configuradas. */
class LogWhatsAppSender implements WhatsAppSender
{
    public function enviarPlantilla(string $celular, string $plantilla, array $parametros = []): EnvioWhatsApp
    {
        Log::info('WhatsApp (driver log, sin proveedor real configurado -- ver WHATSAPP_DRIVER)', [
            'celular' => $celular, 'plantilla' => $plantilla, 'parametros' => $parametros,
        ]);

        return new EnvioWhatsApp(ok: true);
    }

    public function enviarCodigo(string $celular, string $plantilla, string $codigo): EnvioWhatsApp
    {
        return $this->enviarPlantilla($celular, $plantilla, [$codigo]);
    }
}
