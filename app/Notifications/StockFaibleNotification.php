<?php

namespace App\Notifications;

use App\Models\StockItem;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StockFaibleNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly StockItem $item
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
        $name = trim(
            (string) $this->item->getAttribute('name')
        );

        $currentStock = $this->item->getAttribute(
            'current_stock'
        );

        return (new MailMessage())
            ->subject(
                $name !== ''
                    ? 'Stock faible : '.$name
                    : 'Stock faible'
            )
            ->greeting('Bonjour,')
            ->line(
                $name !== ''
                    ? 'Le stock de "'.$name.'" est faible.'
                    : 'Un article de votre stock atteint '
                        .'un niveau faible.'
            )
            ->when(
                $currentStock !== null,
                fn (MailMessage $mail) => $mail->line(
                    'Quantité restante : '
                    .(string) $currentStock
                )
            )
            ->line(
                'Pensez à prévoir un réapprovisionnement.'
            );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'stock_low',
            'stock_item_id' => $this->item->getKey(),
            'name' => $this->item->getAttribute('name'),
            'current_stock' => $this->item->getAttribute(
                'current_stock'
            ),
        ];
    }
}
