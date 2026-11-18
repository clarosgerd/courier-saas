<?php

namespace App\Notifications;

use App\Models\Settlement;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Fila "Liquidación COD aprobada" de la matriz del charter: database + broadcast
 * + mail. La matriz dice "comercio" como destinatario, pero liquidar es por
 * mensajero (no existe un modelo Comercio real todavia, mismo limite que
 * merchant_code en T17/T22) -- se adapta al destinatario real que SI existe:
 * el mensajero cuya liquidacion se acaba de aprobar.
 */
class SettlementApprovedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Settlement $settlement,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'settlement_id' => $this->settlement->id,
            'total_collected' => $this->settlement->total_collected,
            'period_start' => $this->settlement->period_start,
            'period_end' => $this->settlement->period_end,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Liquidación aprobada')
            ->line("Tu liquidación del {$this->settlement->period_start} al {$this->settlement->period_end} fue aprobada.")
            ->line("Total: Bs {$this->settlement->total_collected} ({$this->settlement->shipments_count} guías).");
    }
}
