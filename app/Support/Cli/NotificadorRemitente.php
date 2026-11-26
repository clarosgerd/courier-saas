<?php

namespace App\Support\Cli;

use App\Jobs\SendWhatsAppPlantilla;
use App\Mail\AvisoRemitente;
use App\Models\ClienteUsuario;
use App\Models\EstadoTracking;
use App\Models\Guia;
use Illuminate\Support\Facades\Mail;

/**
 * StageCLI · avisos al remitente (cliente del portal) según su matriz de notificaciones (CLI-18):
 * WhatsApp (una plantilla genérica de aviso, `WHATSAPP_PLANTILLA_AVISO_REMITENTE`) y correo. Solo a
 * clientes que usan el portal (tienen usuarios); al usuario que armó la guía, o al de la cuenta.
 */
class NotificadorRemitente
{
    public function notificar(Guia $guia, string $evento): void
    {
        $cliente = $guia->cliente;
        if (! $cliente || ! $guia->numero || ! $cliente->clienteUsuarios()->where('activo', true)->exists()) {
            return;
        }
        $usuario = $guia->cliente_usuario_id ? ClienteUsuario::find($guia->cliente_usuario_id) : null;
        $estado = EstadoTracking::where('codigo', $guia->estado)->value('nombre_publico') ?? $guia->estado;
        $titulo = $evento === 'CAMBIO_DESTINATARIO' ? 'El destinatario pidió un cambio' : $estado;
        $destinatario = $guia->destinatario['nombre'] ?? null;
        $empresa = (string) (tenant('name') ?? config('app.name'));

        $celular = $usuario?->celular ?: $cliente->celular;
        if ($celular && PreferenciasNotificacion::quiere($cliente, $evento, 'WHATSAPP')) {
            SendWhatsAppPlantilla::dispatch($celular, 'plantilla_aviso_remitente', [$empresa, (string) $guia->numero, (string) ($destinatario ?? ''), $titulo])->afterCommit();
        }
        $email = $usuario?->email ?: $cliente->email;
        if ($email && PreferenciasNotificacion::quiere($cliente, $evento, 'EMAIL')) {
            Mail::to($email)->queue(new AvisoRemitente($empresa, (string) $guia->numero, $evento, $titulo, $destinatario, url('/?guia='.urlencode((string) $guia->numero))));
        }
    }
}
