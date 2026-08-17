<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Tests\TestCase;

class AuthenticationCodeAdversarialSecurityTest extends TestCase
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

    public function test_new_destination_invalidates_previous_code_for_same_flow(): void
    {
        $user = $this->user();

        $first = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'first-change@example.test'
        );

        $second = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            'second-change@example.test'
        );

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_EMAIL_CHANGE,
                'first-change@example.test',
                $first
            )
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_EMAIL_CHANGE,
                'second-change@example.test',
                $second
            )
        );

        $this->assertSame(
            0,
            AuthenticationCode::query()
                ->whereNull('consumed_at')
                ->count()
        );
    }

    public function test_code_cannot_be_used_by_another_user_in_same_salon(): void
    {
        $owner = $this->user();
        $other = $this->user(
            $this->salon(),
            'other-user@example.test'
        );

        $plainCode = $this->service->issue(
            $owner,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $owner->email
        );

        $this->assertFalse(
            $this->service->verify(
                $other,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $owner->email,
                $plainCode
            )
        );

        $this->assertNull(
            AuthenticationCode::query()
                ->sole()
                ->consumed_at
        );
    }

    public function test_code_cannot_cross_salon_boundary(): void
    {
        $owner = $this->user();
        $foreign = $this->user(
            $this->secondSalon(),
            'foreign@example.test'
        );

        $plainCode = $this->service->issue(
            $owner,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $owner->email
        );

        $this->assertFalse(
            $this->service->verify(
                $foreign,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $owner->email,
                $plainCode
            )
        );

        $this->assertNull(
            AuthenticationCode::query()
                ->sole()
                ->consumed_at
        );
    }

    public function test_wrong_destination_does_not_consume_valid_code(): void
    {
        $user = $this->user();

        $plainCode = $this->service->issue(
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
                'wrong-destination@example.test',
                $plainCode
            )
        );

        $record = AuthenticationCode::query()->sole();

        $this->assertNull($record->consumed_at);
        $this->assertSame(0, $record->attempts);
    }

    public function test_email_and_whatsapp_codes_are_independent(): void
    {
        $user = $this->user();

        $emailCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $phoneCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_REGISTRATION,
            '+228 90 11 22 33'
        );

        $this->assertSame(
            2,
            AuthenticationCode::query()
                ->whereNull('consumed_at')
                ->count()
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email,
                $emailCode
            )
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_WHATSAPP,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '+22890112233',
                $phoneCode
            )
        );
    }

    public function test_different_purposes_are_independent(): void
    {
        $user = $this->user();

        $registration = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $reset = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            $user->email
        );

        $this->assertSame(
            2,
            AuthenticationCode::query()
                ->whereNull('consumed_at')
                ->count()
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email,
                $registration
            )
        );

        $this->assertTrue(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                $reset
            )
        );
    }

    public function test_unsupported_channel_is_rejected_without_storage(): void
    {
        $user = $this->user();

        try {
            $this->service->issue(
                $user,
                'sms',
                AuthenticationCode::PURPOSE_REGISTRATION,
                '+22890112233'
            );

            $this->fail(
                'Unsupported channel was accepted.'
            );
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount(
                'authentication_codes',
                0
            );
        }
    }

    public function test_unsupported_purpose_is_rejected_without_storage(): void
    {
        $user = $this->user();

        try {
            $this->service->issue(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                'privilege_escalation',
                $user->email
            );

            $this->fail(
                'Unsupported purpose was accepted.'
            );
        } catch (InvalidArgumentException) {
            $this->assertDatabaseCount(
                'authentication_codes',
                0
            );
        }
    }

    public function test_invalid_email_destination_is_rejected(): void
    {
        $user = $this->user();

        $this->expectException(
            InvalidArgumentException::class
        );

        try {
            $this->service->issue(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                'not-an-email'
            );
        } finally {
            $this->assertDatabaseCount(
                'authentication_codes',
                0
            );
        }
    }

    public function test_invalid_phone_destination_is_rejected(): void
    {
        $user = $this->user();

        $this->expectException(
            InvalidArgumentException::class
        );

        try {
            $this->service->issue(
                $user,
                AuthenticationCode::CHANNEL_WHATSAPP,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '---'
            );
        } finally {
            $this->assertDatabaseCount(
                'authentication_codes',
                0
            );
        }
    }

    public function test_unpersisted_user_is_rejected(): void
    {
        $user = new User([
            'salon_id' => $this->salon()->id,
            'name' => 'Unpersisted',
            'email' => 'unpersisted@example.test',
        ]);

        $this->expectException(
            InvalidArgumentException::class
        );

        try {
            $this->service->issue(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                'unpersisted@example.test'
            );
        } finally {
            $this->assertDatabaseCount(
                'authentication_codes',
                0
            );
        }
    }

    public function test_code_length_below_minimum_is_rejected(): void
    {
        config([
            'account_verification.code_length' => 3,
        ]);

        $user = $this->user();

        $this->expectException(
            DomainException::class
        );

        try {
            $this->service->issue(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email
            );
        } finally {
            $this->assertDatabaseCount(
                'authentication_codes',
                0
            );
        }
    }

    public function test_code_length_above_maximum_is_rejected(): void
    {
        config([
            'account_verification.code_length' => 10,
        ]);

        $user = $this->user();

        $this->expectException(
            DomainException::class
        );

        try {
            $this->service->issue(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $user->email
            );
        } finally {
            $this->assertDatabaseCount(
                'authentication_codes',
                0
            );
        }
    }

    public function test_plain_code_never_appears_in_serialized_record(): void
    {
        $user = $this->user();

        $plainCode = $this->service->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $user->email
        );

        $record = AuthenticationCode::query()->sole();

        $serialized = json_encode(
            $record->toArray(),
            JSON_THROW_ON_ERROR
        );

        $this->assertStringNotContainsString(
            $plainCode,
            $serialized
        );

        $this->assertArrayNotHasKey(
            'code_hash',
            $record->toArray()
        );

        $this->assertNotSame(
            $plainCode,
            $record->getRawOriginal('code_hash')
        );
    }

    public function test_exact_attempt_limit_cannot_be_bypassed_by_correct_code(): void
    {
        config([
            'account_verification.max_attempts' => 1,
        ]);

        $user = $this->user();

        $plainCode = $this->service->issue(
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

        $this->assertFalse(
            $this->service->verify(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email,
                $plainCode
            )
        );

        $record = AuthenticationCode::query()->sole();

        $this->assertSame(1, $record->attempts);
        $this->assertNotNull($record->consumed_at);
    }

    private function user(
        ?Salon $salon = null,
        string $email = 'adversarial-code@example.test'
    ): User {
        $salon ??= $this->salon();

        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Authentication Code Adversarial User',
            'email' => $email,
            'password' => Hash::make('identity-password'),
            'role' => 'client',
            'active' => true,
        ]);
    }

    private function salon(): Salon
    {
        return Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();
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
