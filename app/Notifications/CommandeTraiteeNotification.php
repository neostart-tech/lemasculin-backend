<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CommandeTraiteeNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly Order $commande
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reference = trim(
            (string) $this->commande->getAttribute('reference')
        );

        return (new MailMessage())
            ->subject('Votre commande a été traitée')
            ->greeting('Bonjour,')
            ->line(
                'Votre commande a été prise en charge '
                .'par notre équipe.'
            )
            ->when(
                $reference !== '',
                fn (MailMessage $mail) => $mail->line(
                    'Référence : '.$reference
                )
            )
            ->line(
                'Vous recevrez une nouvelle information '
                .'si son état évolue.'
            );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'order_processed',
            'order_id' => $this->commande->getKey(),
            'reference' => $this->commande->getAttribute(
                'reference'
            ),
        ];
    }
}
