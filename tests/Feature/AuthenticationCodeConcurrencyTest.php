<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Throwable;

class AuthenticationCodeConcurrencyTest extends TestCase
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

    public function test_simultaneous_issue_leaves_exactly_one_active_code(): void
    {
        $user = $this->user(
            'concurrent-issue@example.test'
        );

        $results = $this->runWorkers(
            'issue',
            $user,
            null
        );

        $this->assertWorkersSucceeded(
            $results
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
    }

    public function test_simultaneous_verify_consumes_code_once(): void
    {
        $user = $this->user(
            'concurrent-verify@example.test'
        );

        $plainCode = app(
            AuthenticationCodeService::class
        )->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        $results = $this->runWorkers(
            'verify',
            $user,
            $plainCode
        );

        $this->assertWorkersSucceeded(
            $results
        );

        $verified = collect($results)
            ->pluck('verified')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            [false, true],
            $verified
        );

        $record = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->sole();

        $this->assertNotNull(
            $record->consumed_at
        );
    }

    private function runWorkers(
        string $operation,
        User $user,
        ?string $plainCode
    ): array {
        $directory = storage_path(
            'framework/testing/auth-code-concurrency-'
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
                        'Unable to fork authentication code worker.'
                    );
                }

                if ($pid === 0) {
                    $this->runWorker(
                        $operation,
                        $user->id,
                        $readyFiles[$index],
                        $startFile,
                        $resultFiles[$index],
                        $plainCode
                    );
                }

                $pids[] = $pid;
            }

            $this->waitUntilReady(
                $readyFiles
            );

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
                $results[$index]['process_exited'] =
                    pcntl_wifexited($status);

                $results[$index]['exit_code'] =
                    pcntl_wifexited($status)
                        ? pcntl_wexitstatus($status)
                        : -1;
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
        string $operation,
        int $userId,
        string $readyFile,
        string $startFile,
        string $resultFile,
        ?string $plainCode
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

            $service = app(
                AuthenticationCodeService::class
            );

            if ($operation === 'issue') {
                $code = $service->issue(
                    $user,
                    AuthenticationCode::CHANNEL_EMAIL,
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    $user->email
                );

                $result = [
                    'ok' => true,
                    'code_length' => strlen($code),
                ];
            } elseif ($operation === 'verify') {
                if ($plainCode === null) {
                    throw new \RuntimeException(
                        'Verification code is missing.'
                    );
                }

                $verified = $service->verify(
                    $user,
                    AuthenticationCode::CHANNEL_EMAIL,
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    $user->email,
                    $plainCode
                );

                $result = [
                    'ok' => true,
                    'verified' => $verified,
                ];
            } else {
                throw new \RuntimeException(
                    'Unsupported concurrency operation.'
                );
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
                    'ok' => false,
                    'exception' => get_class(
                        $throwable
                    ),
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
            $allReady = true;

            foreach ($readyFiles as $file) {
                if (!is_file($file)) {
                    $allReady = false;
                    break;
                }
            }

            if ($allReady) {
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
                'ok' => false,
                'exception' => 'MissingResult',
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

    private function assertWorkersSucceeded(
        array $results
    ): void {
        foreach ($results as $result) {
            $this->assertTrue(
                (bool) ($result['process_exited'] ?? false),
                json_encode(
                    $results,
                    JSON_PRETTY_PRINT
                )
            );

            $this->assertSame(
                0,
                $result['exit_code'] ?? -1,
                json_encode(
                    $results,
                    JSON_PRETTY_PRINT
                )
            );

            $this->assertTrue(
                (bool) ($result['ok'] ?? false),
                json_encode(
                    $results,
                    JSON_PRETTY_PRINT
                )
            );
        }
    }

    private function user(
        string $email
    ): User {
        return User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Authentication Code Concurrency User',
            'email' => $email,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }
}
