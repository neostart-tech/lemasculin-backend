<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\NotificationOutbox;
use App\Models\Salon;
use App\Notifications\BusinessOutboxEmailNotification;
use App\Services\Notifications\BusinessNotificationOutboxProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class BusinessNotificationOutboxProcessorTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private RecordingBusinessWhatsAppProvider $whatsApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->whatsApp =
            new RecordingBusinessWhatsAppProvider();

        $this->app->instance(
            WhatsAppProviderInterface::class,
            $this->whatsApp
        );

        config()->set([
            'business_notifications.max_attempts' => 3,
            'business_notifications.retry_seconds' => 60,
            'business_notifications.whatsapp.payment_received.template_name'
                => 'payment_received',
            'business_notifications.whatsapp.payment_received.language'
                => 'fr',
            'business_notifications.whatsapp.order_paid.template_name'
                => 'order_paid',
            'business_notifications.whatsapp.order_paid.language'
                => 'fr',
        ]);
    }

    public function test_due_email_delivery_is_sent_and_marked_sent(): void
    {
        Notification::fake();

        $entry = $this->outbox(
            channel: 'email',
            destination: 'client@example.test',
            eventType: 'payment.received',
            payload: [
                'payment_id' => '42',
                'reservation_id' => '7',
                'amount' => '500.00',
                'purpose' => 'deposit',
            ]
        );

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(1, $processed);

        $entry->refresh();

        $this->assertSame('sent', $entry->status);
        $this->assertSame(1, $entry->attempts);
        $this->assertNull($entry->processing_at);
        $this->assertNotNull($entry->sent_at);
        $this->assertNull($entry->failed_at);
        $this->assertNull($entry->last_error);

        Notification::assertSentOnDemand(
            BusinessOutboxEmailNotification::class,
            function (
                BusinessOutboxEmailNotification $notification,
                array $channels,
                object $notifiable
            ): bool {
                return in_array('mail', $channels, true)
                    && (
                        $notifiable->routes['mail']
                        ?? null
                    ) === 'client@example.test';
            }
        );

        $this->assertFalse(
            is_subclass_of(
                BusinessOutboxEmailNotification::class,
                ShouldQueue::class
            ),
            'La notification email outbox ne doit pas être re-queueée.'
        );

        $this->assertCount(
            0,
            $this->whatsApp->calls
        );
    }

    public function test_due_whatsapp_delivery_uses_existing_provider_and_is_marked_sent(): void
    {
        $entry = $this->outbox(
            channel: 'whatsapp',
            destination: '+22890123456',
            eventType: 'order.paid',
            payload: [
                'order_id' => 'order-123',
                'payment_id' => '77',
                'reference' => 'CMD-123',
                'total_price' => '2000.00',
            ]
        );

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(1, $processed);

        $entry->refresh();

        $this->assertSame('sent', $entry->status);
        $this->assertSame(1, $entry->attempts);
        $this->assertNotNull($entry->sent_at);

        $this->assertCount(
            1,
            $this->whatsApp->calls
        );

        $this->assertSame(
            '+22890123456',
            $this->whatsApp->calls[0]['recipient']
        );

        $this->assertSame(
            'order_paid',
            $this->whatsApp->calls[0]['template_name']
        );

        $this->assertSame(
            'fr',
            $this->whatsApp->calls[0]['language']
        );
    }

    public function test_external_whatsapp_delivery_runs_outside_database_transaction(): void
    {
        $baseline = DB::transactionLevel();

        $this->whatsApp->transactionLevelProbe =
            static fn (): int => DB::transactionLevel();

        $this->outbox(
            channel: 'whatsapp',
            destination: '+22890123456',
            eventType: 'payment.received',
            payload: [
                'payment_id' => '99',
                'reservation_id' => '9',
                'amount' => '1000.00',
                'purpose' => 'full',
            ]
        );

        app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(
            [$baseline],
            $this->whatsApp->transactionLevels
        );
    }

    public function test_delivery_failure_is_retried_without_storing_sensitive_exception_message(): void
    {
        $this->whatsApp->failure =
            new RuntimeException(
                'provider-secret-token-should-not-be-stored'
            );

        $entry = $this->outbox(
            channel: 'whatsapp',
            destination: '+22890123456',
            eventType: 'payment.received',
            payload: [
                'payment_id' => '101',
                'reservation_id' => '11',
                'amount' => '500.00',
                'purpose' => 'deposit',
            ]
        );

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(1, $processed);

        $entry->refresh();

        $this->assertSame('pending', $entry->status);
        $this->assertSame(1, $entry->attempts);
        $this->assertNull($entry->processing_at);
        $this->assertNull($entry->sent_at);
        $this->assertNotNull($entry->failed_at);
        $this->assertSame(
            RuntimeException::class,
            $entry->last_error
        );
        $this->assertStringNotContainsString(
            'provider-secret-token',
            (string) $entry->last_error
        );
        $this->assertTrue(
            $entry->available_at->isFuture()
        );
    }

    public function test_due_retry_can_succeed_later(): void
    {
        $entry = $this->outbox(
            channel: 'whatsapp',
            destination: '+22890123456',
            eventType: 'payment.received',
            payload: [
                'payment_id' => '102',
                'reservation_id' => '12',
                'amount' => '500.00',
                'purpose' => 'deposit',
            ],
            attempts: 1
        );

        $entry->forceFill([
            'available_at' => now()->subSecond(),
            'failed_at' => now()->subMinute(),
            'last_error' => RuntimeException::class,
        ])->save();

        app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $entry->refresh();

        $this->assertSame('sent', $entry->status);
        $this->assertSame(2, $entry->attempts);
        $this->assertNotNull($entry->sent_at);
        $this->assertNull($entry->failed_at);
        $this->assertNull($entry->last_error);
    }

    public function test_failure_at_max_attempts_becomes_terminal_failed(): void
    {
        $this->whatsApp->failure =
            new RuntimeException(
                'third failure'
            );

        $entry = $this->outbox(
            channel: 'whatsapp',
            destination: '+22890123456',
            eventType: 'order.paid',
            payload: [
                'order_id' => 'order-456',
                'payment_id' => '88',
                'reference' => 'CMD-456',
                'total_price' => '3000.00',
            ],
            attempts: 2
        );

        app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $entry->refresh();

        $this->assertSame('failed', $entry->status);
        $this->assertSame(3, $entry->attempts);
        $this->assertNull($entry->processing_at);
        $this->assertNull($entry->sent_at);
        $this->assertNotNull($entry->failed_at);
        $this->assertSame(
            RuntimeException::class,
            $entry->last_error
        );
    }

    public function test_future_delivery_is_not_processed_early(): void
    {
        $entry = $this->outbox(
            channel: 'email',
            destination: 'future@example.test',
            eventType: 'payment.received',
            payload: [
                'payment_id' => '103',
                'reservation_id' => '13',
                'amount' => '500.00',
                'purpose' => 'deposit',
            ]
        );

        $entry->forceFill([
            'available_at' => now()->addHour(),
        ])->save();

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(0, $processed);

        $entry->refresh();

        $this->assertSame('pending', $entry->status);
        $this->assertSame(0, $entry->attempts);
        $this->assertNull($entry->processing_at);
        $this->assertNull($entry->sent_at);
    }

    public function test_sent_or_terminal_failed_entries_are_not_processed_again(): void
    {
        $sent = $this->outbox(
            channel: 'email',
            destination: 'sent@example.test',
            eventType: 'payment.received',
            payload: [
                'payment_id' => '104',
                'reservation_id' => '14',
                'amount' => '500.00',
                'purpose' => 'deposit',
            ]
        );

        $sent->forceFill([
            'status' => 'sent',
            'attempts' => 1,
            'sent_at' => now(),
        ])->save();

        $failed = $this->outbox(
            channel: 'whatsapp',
            destination: '+22890123456',
            eventType: 'order.paid',
            payload: [
                'order_id' => 'order-terminal',
                'payment_id' => '105',
                'reference' => 'CMD-TERM',
                'total_price' => '1000.00',
            ],
            attempts: 3
        );

        $failed->forceFill([
            'status' => 'failed',
            'failed_at' => now(),
            'last_error' => RuntimeException::class,
        ])->save();

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(0, $processed);
        $this->assertCount(
            0,
            $this->whatsApp->calls
        );
    }

    private function outbox(
        string $channel,
        string $destination,
        string $eventType,
        array $payload,
        int $attempts = 0
    ): NotificationOutbox {
        return NotificationOutbox::query()->create([
            'salon_id' => $this->salon->id,
            'event_type' => $eventType,
            'aggregate_type' => (
                $eventType === 'order.paid'
                    ? 'order'
                    : 'payment'
            ),
            'aggregate_id' => (
                (string) (
                    $payload['order_id']
                    ?? $payload['payment_id']
                )
            ),
            'recipient_type' => 'user',
            'recipient_id' => '123',
            'channel' => $channel,
            'destination' => $destination,
            'payload' => $payload,
            'deduplication_key' => (
                'processor-test-'.\Illuminate\Support\Str::uuid()
            ),
            'status' => 'pending',
            'attempts' => $attempts,
            'available_at' => now()->subSecond(),
            'processing_at' => null,
            'sent_at' => null,
            'failed_at' => null,
            'last_error' => null,
        ]);
    }
}

final class RecordingBusinessWhatsAppProvider implements WhatsAppProviderInterface
{
    /**
     * @var array<int, array{
     *     recipient: string,
     *     template_name: string,
     *     language: string,
     *     components: array<int, array<string, mixed>>
     * }>
     */
    public array $calls = [];

    /**
     * @var array<int, int>
     */
    public array $transactionLevels = [];

    public ?RuntimeException $failure = null;

    public ?\Closure $transactionLevelProbe = null;

    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components = []
    ): string {
        if ($this->transactionLevelProbe !== null) {
            $this->transactionLevels[] = (
                $this->transactionLevelProbe
            )();
        }

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->calls[] = [
            'recipient' => $recipient,
            'template_name' => $templateName,
            'language' => $language,
            'components' => $components,
        ];

        return 'wamid.business-outbox-test';
    }
}
