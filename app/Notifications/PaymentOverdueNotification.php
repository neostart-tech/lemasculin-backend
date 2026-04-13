<?php

namespace App\Notifications;

use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class PaymentOverdueNotification extends Notification
{
    use Queueable;

    private $payment;

    /**
     * Create a new notification instance.
     */
    public function __construct(Payment $payment)
    {
        $this->payment = $payment;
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
            ->error()
            ->subject('Payment Overdue')
            ->line('Amount: ' . $this->payment->amount . ' ' . config('app.currency', 'CFA'))
            ->line('Client: ' . $this->payment->client->first_name . ' ' . $this->payment->client->last_name)
            ->action('View Overdue Payment', url('/payments/' . $this->payment->id))
            ->line('Please take immediate action!');
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'payment_id' => $this->payment->id,
            'amount' => $this->payment->amount,
            'client_id' => $this->payment->client_id,
            'message' => 'Payment overdue.'
        ];
    }
}
