<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Artisan::command(
    'business-notifications:process {--limit=50 : Maximum number of due notifications to process}',
    function (): int {
        $rawLimit = $this->option('limit');

        if (
            (!is_string($rawLimit) && !is_int($rawLimit))
            || !preg_match(
                '/^(?:[1-9]|[1-9][0-9]|100)$/',
                (string) $rawLimit
            )
        ) {
            $this->error(
                'The limit option must be an integer between 1 and 100.'
            );

            return \Illuminate\Console\Command::FAILURE;
        }

        $limit = (int) $rawLimit;

        try {
            $processed = app(
                \App\Services\Notifications\BusinessNotificationOutboxProcessor::class
            )->processDue($limit);
        } catch (\Throwable) {
            /*
             * Do not expose provider responses, exception messages,
             * credentials or transport details in command output.
             */
            $this->error(
                'Business notification processing failed.'
            );

            return \Illuminate\Console\Command::FAILURE;
        }

        $this->info(
            "Business notifications processed: {$processed}"
        );

        return \Illuminate\Console\Command::SUCCESS;
    }
)->purpose(
    'Process due transactional business notification outbox entries.'
);

\Illuminate\Support\Facades\Schedule::command(
    'business-notifications:process --limit=50'
)
    ->everyMinute()
    ->name('business-notification-outbox-worker');
