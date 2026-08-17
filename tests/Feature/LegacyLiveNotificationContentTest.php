<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\StockItem;
use App\Models\User;
use App\Notifications\CommandeTraiteeNotification;
use App\Notifications\NouvelleCommandeNotification;
use App\Notifications\StockEpuiseNotification;
use App\Notifications\StockFaibleNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Tests\TestCase;

class LegacyLiveNotificationContentTest extends TestCase
{
    public function test_live_notifications_do_not_expose_laravel_placeholders(): void
    {
        $files = [
            app_path(
                'Notifications/'
                .'CommandeTraiteeNotification.php'
            ),
            app_path(
                'Notifications/'
                .'NouvelleCommandeNotification.php'
            ),
            app_path(
                'Notifications/'
                .'StockEpuiseNotification.php'
            ),
            app_path(
                'Notifications/'
                .'StockFaibleNotification.php'
            ),
        ];

        foreach ($files as $file) {
            $source = file_get_contents($file);

            $this->assertIsString($source);

            $this->assertStringNotContainsString(
                'The introduction to the notification.',
                $source
            );

            $this->assertStringNotContainsString(
                'Notification Action',
                $source
            );

            $this->assertStringNotContainsString(
                'Thank you for using our application!',
                $source
            );

            $this->assertStringNotContainsString(
                'use Illuminate\\Contracts\\Queue\\ShouldQueue;',
                $source
            );
        }
    }

    public function test_legacy_live_notifications_are_not_accidentally_queued(): void
    {
        foreach ([
            CommandeTraiteeNotification::class,
            NouvelleCommandeNotification::class,
            StockEpuiseNotification::class,
            StockFaibleNotification::class,
        ] as $class) {
            $this->assertFalse(
                is_subclass_of(
                    $class,
                    ShouldQueue::class
                ),
                $class.' must remain synchronous unless '
                    .'queue operations are explicitly enabled.'
            );
        }
    }

    public function test_order_processed_mail_contains_business_content(): void
    {
        $order = new Order();
        $order->setAttribute('reference', 'CMD-TEST-001');

        $mail = (
            new CommandeTraiteeNotification($order)
        )->toMail(new User());

        $this->assertInstanceOf(
            MailMessage::class,
            $mail
        );

        $this->assertSame(
            'Votre commande a été traitée',
            $mail->subject
        );

        $this->assertContains(
            'Référence : CMD-TEST-001',
            $mail->introLines
        );
    }

    public function test_stock_alert_mails_contain_item_context(): void
    {
        $item = new StockItem();
        $item->setAttribute('name', 'Huile test');
        $item->setAttribute('current_stock', 2);

        $low = (
            new StockFaibleNotification($item)
        )->toMail(new User());

        $empty = (
            new StockEpuiseNotification($item)
        )->toMail(new User());

        $this->assertSame(
            'Stock faible : Huile test',
            $low->subject
        );

        $this->assertContains(
            'Quantité restante : 2',
            $low->introLines
        );

        $this->assertSame(
            'Stock épuisé : Huile test',
            $empty->subject
        );
    }

    public function test_new_order_admin_mail_is_actionable_without_invented_frontend_url(): void
    {
        $mail = (
            new NouvelleCommandeNotification()
        )->toMail(new User());

        $this->assertSame(
            'Nouvelle commande confirmée',
            $mail->subject
        );

        $this->assertNull(
            $mail->actionUrl
        );
    }
}
