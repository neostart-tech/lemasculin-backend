<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\NotificationOutbox;
use App\Models\Salon;
use App\Services\Notifications\BusinessNotificationOutboxProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class BusinessNotificationOutboxProcessorAdversarialTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private AdversarialBusinessWhatsAppProvider $whatsApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->whatsApp =
            new AdversarialBusinessWhatsAppProvider();

        $this->app->instance(
            WhatsAppProviderInterface::class,
            $this->whatsApp
        );

        config()->set([
            'business_notifications.max_attempts' => 3,
            'business_notifications.retry_seconds' => 60,
            'business_notifications.processing_timeout_seconds'
                => 300,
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

    public function test_stale_processing_delivery_is_recovered_and_can_be_sent(): void
    {
        $entry = $this->outbox(
            channel: 'whatsapp',
            eventType: 'payment.received',
            destination: '+22890123456',
            attempts: 1
        );

        $entry->forceFill([
            'status' => 'processing',
            'processing_at' => now()->subMinutes(10),
            'available_at' => now()->subMinutes(10),
        ])->save();

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(1, $processed);

        $entry->refresh();

        $this->assertSame('sent', $entry->status);
        $this->assertSame(2, $entry->attempts);
        $this->assertNull($entry->processing_at);
        $this->assertNotNull($entry->sent_at);

        $this->assertCount(
            1,
            $this->whatsApp->calls
        );
    }

    public function test_recent_processing_delivery_is_not_stolen_by_another_worker(): void
    {
        $entry = $this->outbox(
            channel: 'whatsapp',
            eventType: 'payment.received',
            destination: '+22890123456',
            attempts: 1
        );

        $entry->forceFill([
            'status' => 'processing',
            'processing_at' => now()->subSeconds(30),
            'available_at' => now()->subMinute(),
        ])->save();

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(0, $processed);

        $entry->refresh();

        $this->assertSame('processing', $entry->status);
        $this->assertSame(1, $entry->attempts);

        $this->assertCount(
            0,
            $this->whatsApp->calls
        );
    }

    public function test_stale_processing_at_max_attempts_becomes_terminal_failed_without_delivery(): void
    {
        $entry = $this->outbox(
            channel: 'whatsapp',
            eventType: 'payment.received',
            destination: '+22890123456',
            attempts: 3
        );

        $entry->forceFill([
            'status' => 'processing',
            'processing_at' => now()->subMinutes(10),
            'available_at' => now()->subMinutes(10),
        ])->save();

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(0, $processed);

        $entry->refresh();

        $this->assertSame('failed', $entry->status);
        $this->assertSame(3, $entry->attempts);
        $this->assertNull($entry->processing_at);
        $this->assertNotNull($entry->failed_at);
        $this->assertSame(
            'stale_processing_timeout',
            $entry->last_error
        );

        $this->assertCount(
            0,
            $this->whatsApp->calls
        );
    }

    public function test_unsupported_channel_is_retryable_and_does_not_escape_processor(): void
    {
        $entry = $this->outbox(
            channel: 'sms',
            eventType: 'payment.received',
            destination: '+22890123456'
        );

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(1, $processed);

        $entry->refresh();

        $this->assertSame('pending', $entry->status);
        $this->assertSame(1, $entry->attempts);
        $this->assertSame(
            RuntimeException::class,
            $entry->last_error
        );
        $this->assertTrue(
            $entry->available_at->isFuture()
        );
    }

    public function test_unsupported_whatsapp_event_becomes_terminal_after_max_attempts(): void
    {
        $entry = $this->outbox(
            channel: 'whatsapp',
            eventType: 'unknown.event',
            destination: '+22890123456',
            attempts: 2
        );

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(10);

        $this->assertSame(1, $processed);

        $entry->refresh();

        $this->assertSame('failed', $entry->status);
        $this->assertSame(3, $entry->attempts);
        $this->assertSame(
            RuntimeException::class,
            $entry->last_error
        );

        $this->assertCount(
            0,
            $this->whatsApp->calls
        );
    }

    public function test_process_due_respects_requested_limit(): void
    {
        Notification::fake();

        $first = $this->outbox(
            channel: 'email',
            eventType: 'payment.received',
            destination: 'first@example.test'
        );

        $second = $this->outbox(
            channel: 'email',
            eventType: 'payment.received',
            destination: 'second@example.test'
        );

        $processed = app(
            BusinessNotificationOutboxProcessor::class
        )->processDue(1);

        $this->assertSame(1, $processed);

        $first->refresh();
        $second->refresh();

        $this->assertSame(
            1,
            NotificationOutbox::query()
                ->where('status', 'sent')
                ->whereIn(
                    'id',
                    [$first->id, $second->id]
                )
                ->count()
        );

        $this->assertSame(
            1,
            NotificationOutbox::query()
                ->where('status', 'pending')
                ->whereIn(
                    'id',
                    [$first->id, $second->id]
                )
                ->count()
        );
    }

    private function outbox(
        string $channel,
        string $eventType,
        string $destination,
        int $attempts = 0
    ): NotificationOutbox {
        $payload = $eventType === 'order.paid'
            ? [
                'order_id' => 'order-adversarial',
                'payment_id' => 'payment-adversarial',
                'reference' => 'CMD-ADV',
                'total_price' => '2000.00',
            ]
            : [
                'payment_id' => 'payment-adversarial',
                'reservation_id' => 'reservation-adversarial',
                'amount' => '500.00',
                'purpose' => 'deposit',
            ];

        return NotificationOutbox::query()->create([
            'salon_id' => $this->salon->id,
            'event_type' => $eventType,
            'aggregate_type' => (
                $eventType === 'order.paid'
                    ? 'order'
                    : 'payment'
            ),
            'aggregate_id' => (
                $payload['order_id']
                ?? $payload['payment_id']
            ),
            'recipient_type' => 'user',
            'recipient_id' => '123',
            'channel' => $channel,
            'destination' => $destination,
            'payload' => $payload,
            'deduplication_key' => (
                'processor-adversarial-'
                .\Illuminate\Support\Str::uuid()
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

final class AdversarialBusinessWhatsAppProvider implements WhatsAppProviderInterface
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

    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components = []
    ): string {
        $this->calls[] = [
            'recipient' => $recipient,
            'template_name' => $templateName,
            'language' => $language,
            'components' => $components,
        ];

        return 'wamid.adversarial-test';
    }
}
