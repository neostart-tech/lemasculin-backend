<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BusinessOutboxEmailNotification extends Notification
{
    use Queueable;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly string $eventType,
        private readonly array $payload
    ) {
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(
        object $notifiable
    ): MailMessage {
        return match ($this->eventType) {
            'payment.received' => (
                $this->paymentReceivedMail()
            ),
            'order.paid' => (
                $this->orderPaidMail()
            ),
            default => (
                $this->unsupportedEventMail()
            ),
        };
    }

    private function paymentReceivedMail(): MailMessage
    {
        $amount = (string) (
            $this->payload['amount']
            ?? ''
        );

        $purpose = match (
            $this->payload['purpose']
            ?? null
        ) {
            'deposit' => 'acompte',
            'balance' => 'solde',
            'full' => 'paiement',
            default => 'paiement',
        };

        return (new MailMessage())
            ->subject('Confirmation de paiement')
            ->greeting('Bonjour,')
            ->line(
                'Votre '.$purpose
                .' a bien été enregistré.'
            )
            ->when(
                $amount !== '',
                fn (MailMessage $mail) => (
                    $mail->line(
                        'Montant : '.$amount
                    )
                )
            )
            ->line(
                'Merci pour votre confiance.'
            );
    }

    private function orderPaidMail(): MailMessage
    {
        $reference = (string) (
            $this->payload['reference']
            ?? ''
        );

        $total = (string) (
            $this->payload['total_price']
            ?? ''
        );

        return (new MailMessage())
            ->subject('Confirmation de votre commande')
            ->greeting('Bonjour,')
            ->line(
                'Le paiement de votre commande '
                .'a bien été confirmé.'
            )
            ->when(
                $reference !== '',
                fn (MailMessage $mail) => (
                    $mail->line(
                        'Référence : '.$reference
                    )
                )
            )
            ->when(
                $total !== '',
                fn (MailMessage $mail) => (
                    $mail->line(
                        'Montant : '.$total
                    )
                )
            )
            ->line(
                'Merci pour votre confiance.'
            );
    }

    private function unsupportedEventMail(): MailMessage
    {
        return (new MailMessage())
            ->subject('Notification')
            ->greeting('Bonjour,')
            ->line(
                'Une mise à jour concernant votre compte '
                .'est disponible.'
            );
    }
}
