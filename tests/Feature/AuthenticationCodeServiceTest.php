<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationCodeServiceTest extends TestCase
{
    use RefreshDatabase;

    private AuthenticationCodeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(
            AuthenticationCodeService::class
        );

        config([
            'account_verification.code_length' => 6,
            'account_verification.expires_minutes' => 10,
            'account_verification.max_attempts' => 5,
            'account_verification.resend_cooldown_seconds' => 60,
            'account_verification.max_resends' => 5,
        ]);
    }

    public function test_issue_stores_hash_not_plain_code_and_normalizes_email(): void
    {
        $user = $this->user();

        $plainCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            ' User.Code@Example.TEST '
        );

        $this->assertMatchesRegularExpression(
            '/^\d{6}$/',
            $plainCode
        );

        $record = AuthenticationCode::query()
            ->sole();

        $this->assertSame(
            'user.code@example.test',
            $record->destination
        );

        $this->assertNotSame(
            $plainCode,
            $record->code_hash
        );

        $this->assertTrue(
            Hash::check(
                $plainCode,
                $record->code_hash
            )
        );
    }

    public function test_issue_normalizes_whatsapp_destination(): void
    {
        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_REGISTRATION,
            '00228 90 11 22 33'
        );

        $this->assertSame(
            '+22890112233',
            AuthenticationCode::query()
                ->sole()
                ->destination
        );
    }

    public function test_new_issue_invalidates_previous_active_code(): void
    {
        $user = $this->user();

        $first = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $second = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email,
                $first
            )
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email,
                $second
            )
        );

        $this->assertSame(
            2,
            AuthenticationCode::query()->count()
        );
    }

    public function test_correct_code_is_single_use(): void
    {
        $user = $this->user();

        $plainCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                $plainCode
            )
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                $plainCode
            )
        );

        $this->assertNotNull(
            AuthenticationCode::query()
                ->sole()
                ->consumed_at
        );
    }

    public function test_wrong_code_increments_attempts(): void
    {
        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                '000000'
            )
        );

        $record = AuthenticationCode::query()
            ->sole();

        $this->assertSame(
            1,
            $record->attempts
        );

        $this->assertNull(
            $record->consumed_at
        );
    }

    public function test_attempt_limit_consumes_code(): void
    {
        config([
            'account_verification.max_attempts' => 2,
        ]);

        $user = $this->user();

        $plainCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        foreach (['000000', '111111'] as $wrong) {
            $this->assertFalse(
                $this->service->verify(
                    $user,
                    AuthenticationCode::CHANNEL_EMAIL,
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    $user->email,
                    $wrong
                )
            );
        }

        $record = AuthenticationCode::query()
            ->sole()
            ->fresh();

        $this->assertSame(
            2,
            $record->attempts
        );

        $this->assertNotNull(
            $record->consumed_at
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                $plainCode
            )
        );
    }

    public function test_expired_code_is_rejected_and_consumed(): void
    {
        $user = $this->user();

        $plainCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        AuthenticationCode::query()
            ->sole()
            ->forceFill([
                'expires_at' => now()->subSecond(),
            ])
            ->save();

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                $plainCode
            )
        );

        $this->assertNotNull(
            AuthenticationCode::query()
                ->sole()
                ->fresh()
                ->consumed_at
        );
    }

    public function test_purpose_isolation_is_enforced(): void
    {
        $user = $this->user();

        $plainCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                $plainCode
            )
        );

        $this->assertNull(
            AuthenticationCode::query()
                ->sole()
                ->consumed_at
        );
    }

    public function test_channel_isolation_is_enforced(): void
    {
        $user = $this->user();

        $plainCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_WHATSAPP,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '+22890112233',
                $plainCode
            )
        );
    }

    public function test_same_destination_in_other_salon_cannot_verify_local_code(): void
    {
        $first = $this->user();
        $second = $this->user(
            $this->secondSalon(),
            'shared@example.test'
        );

        $plainCode = $this->service->issue(
            $first,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $first->email
        );

        $this->assertFalse(
            $this->service->verify(
                $second,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $first->email,
                $plainCode
            )
        );

        $this->assertNull(
            AuthenticationCode::query()
                ->sole()
                ->consumed_at
        );
    }

    public function test_resend_is_blocked_during_cooldown(): void
    {
        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $this->expectException(
            DomainException::class
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );
    }

    public function test_resend_replaces_previous_code_and_increments_counter(): void
    {
        config([
            'account_verification.resend_cooldown_seconds' => 0,
        ]);

        $user = $this->user();

        $first = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $second = $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $records = AuthenticationCode::query()
            ->orderBy('id')
            ->get();

        $this->assertCount(
            2,
            $records
        );

        $this->assertNotNull(
            $records[0]->consumed_at
        );

        $this->assertSame(
            1,
            $records[1]->resend_count
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email,
                $first
            )
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email,
                $second
            )
        );
    }

    public function test_resend_limit_is_enforced(): void
    {
        config([
            'account_verification.resend_cooldown_seconds' => 0,
            'account_verification.max_resends' => 1,
        ]);

        $user = $this->user();

        $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $this->expectException(
            DomainException::class
        );

        $this->service->resend(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );
    }

    private function user(
        ?Salon $salon = null,
        string $email = 'auth-code-service@example.test'
    ): User {
        $salon ??= Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Authentication Code Service User',
            'email' => $email,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }

    private function secondSalon(): Salon
    {
        return Salon::query()->firstOrCreate(
            ['slug' => 'sab-esthetic'],
            [
                'name' => 'Sab Esthetic',
                'domain' => null,
                'is_active' => true,
                'is_default' => false,
                'settings' => [
                    'timezone' => 'Africa/Lome',
                ],
            ]
        );
    }
}
