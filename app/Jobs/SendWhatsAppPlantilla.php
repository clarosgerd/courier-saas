<?php

namespace App\Jobs;

use App\Support\WhatsApp\WhatsAppSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envío genérico de una plantilla de WhatsApp (siempre plantilla aprobada en Meta, nunca texto
 * libre -- ver `WhatsAppSender`). `$claveConfig` es la clave en `services.whatsapp.*` con el
 * nombre de la plantilla, así el nombre real se cambia por .env sin tocar código.
 */
class SendWhatsAppPlantilla implements ShouldQueue
{
    use Queueable;

    /** @param  list<string>  $parametros */
    public function __construct(
        public string $celular,
        public string $claveConfig,
        public array $parametros = [],
    ) {}

    public function handle(WhatsAppSender $sender): void
    {
        $sender->enviarPlantilla($this->celular, config("services.whatsapp.{$this->claveConfig}"), $this->parametros);
    }
}
