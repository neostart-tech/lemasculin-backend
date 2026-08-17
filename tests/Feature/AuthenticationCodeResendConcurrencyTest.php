<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeService;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

class AuthenticationCodeResendConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private Salon $salon;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            !function_exists('pcntl_fork')
            || !function_exists('pcntl_waitpid')
        ) {
            $this->markTestSkipped(
                'The pcntl extension is required.'
            );
        }

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped(
                'This concurrency test requires MySQL.'
            );
        }

        config([
            'account_verification.code_length' => 6,
            'account_verification.expires_minutes' => 10,
            'account_verification.max_attempts' => 5,
            'account_verification.resend_cooldown_seconds' => 0,
            'account_verification.max_resends' => 5,
        ]);

        $this->salon = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();
    }

    public function test_simultaneous_resends_leave_one_active_code(): void
    {
        $user = $this->user(
            'resend-concurrency@example.test'
        );

        app(AuthenticationCodeService::class)->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        $results = $this->runWorkers($user);

        $this->assertSame(
            ['ok', 'ok'],
            collect($results)
                ->pluck('outcome')
                ->sort()
                ->values()
                ->all(),
            json_encode($results, JSON_PRETTY_PRINT)
        );

        $this->assertSame(
            3,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->count()
        );

        $this->assertSame(
            1,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->count()
        );

        $latest = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(2, $latest->resend_count);
        $this->assertNull($latest->consumed_at);
    }

    public function test_simultaneous_resends_cannot_exceed_limit(): void
    {
        config([
            'account_verification.max_resends' => 1,
        ]);

        $user = $this->user(
            'resend-limit-concurrency@example.test'
        );

        app(AuthenticationCodeService::class)->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        $results = $this->runWorkers(
            $user,
            allowDomainException: true
        );

        $this->assertSame(
            ['domain', 'ok'],
            collect($results)
                ->pluck('outcome')
                ->sort()
                ->values()
                ->all(),
            json_encode($results, JSON_PRETTY_PRINT)
        );

        $this->assertSame(
            2,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->count()
        );

        $this->assertSame(
            1,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->count()
        );

        $latest = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(1, $latest->resend_count);
    }

    private function runWorkers(
        User $user,
        bool $allowDomainException = false
    ): array {
        $directory = storage_path(
            'framework/testing/auth-code-resend-concurrency-'
            .Str::uuid()
        );

        if (!mkdir($directory, 0777, true)) {
            $this->fail(
                'Unable to create concurrency directory.'
            );
        }

        $startFile = $directory.'/start';
        $readyFiles = [
            $directory.'/ready-1',
            $directory.'/ready-2',
        ];
        $resultFiles = [
            $directory.'/result-1.json',
            $directory.'/result-2.json',
        ];

        DB::disconnect();
        $pids = [];

        try {
            foreach ([0, 1] as $index) {
                $pid = pcntl_fork();

                if ($pid === -1) {
                    $this->fail(
                        'Unable to fork resend worker.'
                    );
                }

                if ($pid === 0) {
                    $this->runWorker(
                        $user->id,
                        $readyFiles[$index],
                        $startFile,
                        $resultFiles[$index],
                        $allowDomainException
                    );
                }

                $pids[] = $pid;
            }

            $this->waitUntilReady($readyFiles);
            touch($startFile);

            $statuses = [];

            foreach ($pids as $pid) {
                $status = 0;
                pcntl_waitpid($pid, $status);
                $statuses[] = $status;
            }

            DB::purge();
            DB::reconnect();

            $results = array_map(
                fn (string $file): array =>
                    $this->readResult($file),
                $resultFiles
            );

            foreach ($statuses as $index => $status) {
                $this->assertTrue(
                    pcntl_wifexited($status),
                    json_encode(
                        $results,
                        JSON_PRETTY_PRINT
                    )
                );

                $this->assertSame(
                    0,
                    pcntl_wexitstatus($status),
                    json_encode(
                        $results,
                        JSON_PRETTY_PRINT
                    )
                );
            }

            return $results;
        } finally {
            DB::purge();
            DB::reconnect();

            foreach (
                array_merge(
                    [$startFile],
                    $readyFiles,
                    $resultFiles
                ) as $file
            ) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    private function runWorker(
        int $userId,
        string $readyFile,
        string $startFile,
        string $resultFile,
        bool $allowDomainException
    ): never {
        try {
            DB::purge();
            DB::reconnect();

            touch($readyFile);

            $deadline = microtime(true) + 15;

            while (!is_file($startFile)) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException(
                        'Start signal was not received.'
                    );
                }

                usleep(10000);
            }

            $user = User::query()
                ->findOrFail($userId);

            try {
                app(AuthenticationCodeService::class)
                    ->resend(
                        $user,
                        AuthenticationCode::CHANNEL_EMAIL,
                        AuthenticationCode::PURPOSE_PASSWORD_RESET,
                        $user->email
                    );

                $result = [
                    'outcome' => 'ok',
                ];
            } catch (DomainException $exception) {
                if (!$allowDomainException) {
                    throw $exception;
                }

                $result = [
                    'outcome' => 'domain',
                    'message' => $exception->getMessage(),
                ];
            }

            file_put_contents(
                $resultFile,
                json_encode(
                    $result,
                    JSON_THROW_ON_ERROR
                )
            );

            DB::disconnect();
            exit(0);
        } catch (Throwable $throwable) {
            file_put_contents(
                $resultFile,
                json_encode([
                    'outcome' => 'exception',
                    'exception' => get_class($throwable),
                    'message' => $throwable->getMessage(),
                ], JSON_THROW_ON_ERROR)
            );

            DB::disconnect();
            exit(1);
        }
    }

    private function waitUntilReady(
        array $readyFiles
    ): void {
        $deadline = microtime(true) + 15;

        while (true) {
            if (
                collect($readyFiles)
                    ->every(
                        fn (string $file): bool =>
                            is_file($file)
                    )
            ) {
                return;
            }

            if (microtime(true) >= $deadline) {
                $this->fail(
                    'Concurrency workers are not ready.'
                );
            }

            usleep(10000);
        }
    }

    private function readResult(
        string $file
    ): array {
        if (!is_file($file)) {
            return [
                'outcome' => 'missing',
                'message' => 'Worker result file is missing.',
            ];
        }

        return json_decode(
            (string) file_get_contents($file),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    private function user(
        string $email
    ): User {
        return User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Authentication Code Resend Concurrency User',
            'email' => $email,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }
}
