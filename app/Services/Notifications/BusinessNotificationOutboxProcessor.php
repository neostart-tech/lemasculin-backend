<?php

namespace App\Services\Notifications;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\NotificationOutbox;
use App\Notifications\BusinessOutboxEmailNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

class BusinessNotificationOutboxProcessor
{
    public function __construct(
        private readonly WhatsAppProviderInterface $whatsApp
    ) {
    }

    public function processDue(int $limit = 50): int
    {
        $limit = max(
            1,
            min($limit, 100)
        );

        $this->recoverStaleProcessing();

        $processed = 0;

        while ($processed < $limit) {
            $entry = $this->claimNext();

            if ($entry === null) {
                break;
            }

            try {
                /*
                 * External delivery deliberately happens outside
                 * the database transaction used to claim the row.
                 */
                $this->deliver($entry);

                $this->markSent($entry);
            } catch (Throwable $exception) {
                $this->markDeliveryFailure(
                    $entry,
                    $exception
                );
            }

            $processed++;
        }

        return $processed;
    }

    private function claimNext(): ?NotificationOutbox
    {
        return DB::transaction(
            function (): ?NotificationOutbox {
                $entry = NotificationOutbox::query()
                    ->where('status', 'pending')
                    ->where(
                        'available_at',
                        '<=',
                        now()
                    )
                    ->orderBy('available_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                if ($entry === null) {
                    return null;
                }

                $entry->status = 'processing';
                $entry->processing_at = now();
                $entry->attempts = (
                    (int) $entry->attempts
                    + 1
                );
                $entry->save();

                return $entry->fresh();
            },
            3
        );
    }

    private function deliver(
        NotificationOutbox $entry
    ): void {
        if ($entry->channel === 'email') {
            Notification::route(
                'mail',
                $entry->destination
            )->notify(
                new BusinessOutboxEmailNotification(
                    $entry->event_type,
                    $entry->payload
                )
            );

            return;
        }

        if ($entry->channel === 'whatsapp') {
            $this->deliverWhatsApp($entry);

            return;
        }

        throw new RuntimeException(
            'Unsupported business notification channel.'
        );
    }

    private function deliverWhatsApp(
        NotificationOutbox $entry
    ): void {
        $configuration = $this->whatsAppConfiguration(
            $entry->event_type
        );

        $this->whatsApp->sendTemplate(
            $entry->destination,
            $configuration['template_name'],
            $configuration['language'],
            []
        );
    }

    /**
     * @return array{
     *     template_name: string,
     *     language: string
     * }
     */
    private function whatsAppConfiguration(
        string $eventType
    ): array {
        $configurationKey = match ($eventType) {
            'payment.received' => 'payment_received',
            'order.paid' => 'order_paid',
            default => throw new RuntimeException(
                'Unsupported business notification event.'
            ),
        };

        $templateName = config(
            "business_notifications.whatsapp.{$configurationKey}.template_name"
        );

        $language = config(
            "business_notifications.whatsapp.{$configurationKey}.language"
        );

        if (
            !is_string($templateName)
            || trim($templateName) === ''
            || !is_string($language)
            || trim($language) === ''
        ) {
            throw new RuntimeException(
                'Business WhatsApp template configuration is invalid.'
            );
        }

        return [
            'template_name' => trim($templateName),
            'language' => trim($language),
        ];
    }

    private function recoverStaleProcessing(): void
    {
        $timeoutSeconds = max(
            1,
            (int) config(
                'business_notifications.processing_timeout_seconds',
                300
            )
        );

        $maxAttempts = max(
            1,
            (int) config(
                'business_notifications.max_attempts',
                3
            )
        );

        $cutoff = now()->subSeconds(
            $timeoutSeconds
        );

        DB::transaction(
            function () use (
                $cutoff,
                $maxAttempts
            ): void {
                $staleEntries = NotificationOutbox::query()
                    ->where('status', 'processing')
                    ->where(function ($query) use ($cutoff): void {
                        $query
                            ->whereNull('processing_at')
                            ->orWhere(
                                'processing_at',
                                '<=',
                                $cutoff
                            );
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($staleEntries as $entry) {
                    $entry->processing_at = null;
                    $entry->sent_at = null;
                    $entry->failed_at = now();
                    $entry->last_error = (
                        'stale_processing_timeout'
                    );

                    if (
                        (int) $entry->attempts
                        >= $maxAttempts
                    ) {
                        $entry->status = 'failed';
                        $entry->save();

                        continue;
                    }

                    $entry->status = 'pending';
                    $entry->available_at = now();
                    $entry->save();
                }
            },
            3
        );
    }

    private function markSent(
        NotificationOutbox $entry
    ): void {
        DB::transaction(
            function () use ($entry): void {
                $locked = NotificationOutbox::query()
                    ->lockForUpdate()
                    ->find($entry->getKey());

                if (
                    $locked === null
                    || $locked->status !== 'processing'
                ) {
                    return;
                }

                $locked->status = 'sent';
                $locked->processing_at = null;
                $locked->sent_at = now();
                $locked->failed_at = null;
                $locked->last_error = null;
                $locked->save();
            },
            3
        );
    }

    private function markDeliveryFailure(
        NotificationOutbox $entry,
        Throwable $exception
    ): void {
        $maxAttempts = max(
            1,
            (int) config(
                'business_notifications.max_attempts',
                3
            )
        );

        $retrySeconds = max(
            1,
            (int) config(
                'business_notifications.retry_seconds',
                60
            )
        );

        DB::transaction(
            function () use (
                $entry,
                $exception,
                $maxAttempts,
                $retrySeconds
            ): void {
                $locked = NotificationOutbox::query()
                    ->lockForUpdate()
                    ->find($entry->getKey());

                if (
                    $locked === null
                    || $locked->status !== 'processing'
                ) {
                    return;
                }

                $locked->processing_at = null;
                $locked->sent_at = null;
                $locked->failed_at = now();

                /*
                 * Store only the exception class. Provider responses,
                 * tokens and other exception messages must never be
                 * persisted in the business outbox.
                 */
                $locked->last_error = $exception::class;

                if (
                    (int) $locked->attempts
                    >= $maxAttempts
                ) {
                    $locked->status = 'failed';
                    $locked->save();

                    return;
                }

                $locked->status = 'pending';
                $locked->available_at = now()
                    ->addSeconds($retrySeconds);
                $locked->save();
            },
            3
        );
    }
}
