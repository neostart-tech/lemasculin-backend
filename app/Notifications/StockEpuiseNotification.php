<?php

namespace App\Notifications;

use App\Models\StockItem;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StockEpuiseNotification extends Notification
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

        return (new MailMessage())
            ->subject(
                $name !== ''
                    ? 'Stock épuisé : '.$name
                    : 'Stock épuisé'
            )
            ->greeting('Bonjour,')
            ->line(
                $name !== ''
                    ? 'Le stock de "'.$name.'" est épuisé.'
                    : 'Un article de votre stock est épuisé.'
            )
            ->line(
                'Un réapprovisionnement est nécessaire '
                .'avant une nouvelle vente.'
            );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'stock_empty',
            'stock_item_id' => $this->item->getKey(),
            'name' => $this->item->getAttribute('name'),
            'current_stock' => $this->item->getAttribute(
                'current_stock'
            ),
        ];
    }
}
