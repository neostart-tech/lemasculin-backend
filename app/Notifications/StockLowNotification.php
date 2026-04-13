<?php

namespace App\Notifications;

use App\Models\StockItem;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class StockLowNotification extends Notification
{
    use Queueable;

    private $stockItem;

    /**
     * Create a new notification instance.
     */
    public function __construct(StockItem $stockItem)
    {
        $this->stockItem = $stockItem;
    }

    /**
     * Get the notification's delivery channels.
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->warning()
            ->subject('Stock Low Alert: ' . $this->stockItem->name)
            ->line('Current stock: ' . $this->stockItem->current_stock . ' ' . $this->stockItem->unit)
            ->line('Minimum threshold: ' . $this->stockItem->min_stock . ' ' . $this->stockItem->unit)
            ->action('View Inventory', url('/stock/' . $this->stockItem->id))
            ->line('Please replenish inventory soon!');
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'stock_item_id' => $this->stockItem->id,
            'name' => $this->stockItem->name,
            'current_stock' => $this->stockItem->current_stock,
            'message' => 'Stock is low.'
        ];
    }
}
