<?php

namespace Tests\Feature;

use App\Services\Notifications\BusinessNotificationOutboxProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class BusinessNotificationOutboxCommandTest extends TestCase
{
    private const COMMAND = 'business-notifications:process';

    public function test_business_notification_outbox_command_is_registered(): void
    {
        $this->assertArrayHasKey(
            self::COMMAND,
            Artisan::all()
        );
    }

    public function test_command_uses_default_limit_and_reports_processed_count(): void
    {
        $processor = Mockery::mock(
            BusinessNotificationOutboxProcessor::class
        );

        $processor
            ->shouldReceive('processDue')
            ->once()
            ->with(50)
            ->andReturn(3);

        $this->app->instance(
            BusinessNotificationOutboxProcessor::class,
            $processor
        );

        $exitCode = Artisan::call(
            self::COMMAND
        );

        $this->assertSame(
            Command::SUCCESS,
            $exitCode
        );

        $this->assertStringContainsString(
            '3',
            Artisan::output()
        );
    }

    public function test_command_accepts_explicit_bounded_limit(): void
    {
        $processor = Mockery::mock(
            BusinessNotificationOutboxProcessor::class
        );

        $processor
            ->shouldReceive('processDue')
            ->once()
            ->with(7)
            ->andReturn(2);

        $this->app->instance(
            BusinessNotificationOutboxProcessor::class,
            $processor
        );

        $exitCode = Artisan::call(
            self::COMMAND,
            [
                '--limit' => 7,
            ]
        );

        $this->assertSame(
            Command::SUCCESS,
            $exitCode
        );

        $this->assertStringContainsString(
            '2',
            Artisan::output()
        );
    }

    public function test_command_rejects_invalid_limit_without_calling_processor(): void
    {
        foreach ([0, 101, 'abc'] as $invalidLimit) {
            $processor = Mockery::mock(
                BusinessNotificationOutboxProcessor::class
            );

            $processor
                ->shouldNotReceive('processDue');

            $this->app->instance(
                BusinessNotificationOutboxProcessor::class,
                $processor
            );

            $exitCode = Artisan::call(
                self::COMMAND,
                [
                    '--limit' => $invalidLimit,
                ]
            );

            $this->assertSame(
                Command::FAILURE,
                $exitCode
            );

            $this->assertStringContainsString(
                'limit',
                mb_strtolower(
                    Artisan::output()
                )
            );
        }
    }

    public function test_command_failure_does_not_expose_processor_exception_message(): void
    {
        $processor = Mockery::mock(
            BusinessNotificationOutboxProcessor::class
        );

        $processor
            ->shouldReceive('processDue')
            ->once()
            ->with(50)
            ->andThrow(
                new RuntimeException(
                    'provider-secret-token-must-not-leak'
                )
            );

        $this->app->instance(
            BusinessNotificationOutboxProcessor::class,
            $processor
        );

        $exitCode = Artisan::call(
            self::COMMAND
        );

        $output = Artisan::output();

        $this->assertSame(
            Command::FAILURE,
            $exitCode
        );

        $this->assertStringContainsString(
            'failed',
            mb_strtolower($output)
        );

        $this->assertStringNotContainsString(
            'provider-secret-token-must-not-leak',
            $output
        );
    }
}
