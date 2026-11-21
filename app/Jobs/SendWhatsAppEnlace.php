<?php

namespace App\Jobs;

use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Autogestión del destinatario (fase 8) -- manda el enlace recién generado
 * por WhatsApp. En cola, no en el request (mismo criterio que
 * `GenerateGuiaLabel`: una llamada a un proveedor externo no debe bloquear
 * la respuesta HTTP).
 */
class SendWhatsAppEnlace implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $celular,
        public string $numeroGuia,
        public string $url,
    ) {}

    public function handle(WhatsAppSender $sender): void
    {
        $sender->enviarPlantilla(
            $this->celular,
            config('services.whatsapp.plantilla_enlace_destinatario'),
            [$this->numeroGuia, $this->url],
        );
    }
}
