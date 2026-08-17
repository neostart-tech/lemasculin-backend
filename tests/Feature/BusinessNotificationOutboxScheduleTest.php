<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class BusinessNotificationOutboxScheduleTest extends TestCase
{
    public function test_business_notification_outbox_worker_is_scheduled_every_minute(): void
    {
        $events = app(Schedule::class)->events();

        $matching = array_values(
            array_filter(
                $events,
                static function (Event $event): bool {
                    return is_string($event->command)
                        && str_contains(
                            $event->command,
                            'business-notifications:process'
                        );
                }
            )
        );

        $this->assertCount(
            1,
            $matching
        );

        $event = $matching[0];

        $this->assertStringContainsString(
            '--limit=50',
            (string) $event->command
        );

        $this->assertSame(
            '* * * * *',
            $event->getExpression()
        );

        /*
         * The processor itself owns concurrency control through
         * transactional claims. The scheduler therefore does not add
         * a second cache-based overlap lock.
         */
        $this->assertFalse(
            $event->withoutOverlapping
        );
    }
}
