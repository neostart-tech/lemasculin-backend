<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Authentication\AuthenticationCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class AuthenticationPhonePasswordRecoveryAdversarialTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'Phone Recovery Adversarial Salon',
            'slug' => 'phone-recovery-adversarial-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);
    }

    public function test_phone_recovery_code_is_single_use(): void
    {
        $user = $this->verifiedPhoneUser(
            password: 'single-use-old-password'
        );

        $plainCode = $this->issuePhoneResetCode($user);

        $this->reset(
            '+33612345678',
            $plainCode,
            'single-use-first-password'
        )->assertOk();

        $this->reset(
            '+33612345678',
            $plainCode,
            'single-use-second-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'single-use-first-password',
                $user->fresh()->password
            )
        );
    }

    public function test_expired_phone_recovery_code_is_rejected_and_consumed(): void
    {
        $user = $this->verifiedPhoneUser(
            password: 'expired-phone-old-password'
        );

        $plainCode = $this->issuePhoneResetCode($user);

        $record = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'channel',
                AuthenticationCode::CHANNEL_WHATSAPP
            )
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->latest('id')
            ->firstOrFail();

        $record->forceFill([
            'expires_at' => now()->subSecond(),
        ])->save();

        $this->reset(
            '+33612345678',
            $plainCode,
            'expired-phone-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'expired-phone-old-password',
                $user->fresh()->password
            )
        );

        $this->assertNotNull(
            $record->fresh()->consumed_at
        );
    }

    public function test_changing_phone_after_issue_prevents_old_code_from_resetting_password(): void
    {
        $user = $this->verifiedPhoneUser(
            password: 'changed-phone-old-password'
        );

        $plainCode = $this->issuePhoneResetCode($user);

        $user->forceFill([
            'phone' => '+33687654321',
            'phone_verified_at' => now(),
        ])->save();

        $this->reset(
            '+33612345678',
            $plainCode,
            'changed-phone-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'changed-phone-old-password',
                $user->fresh()->password
            )
        );
    }

    public function test_unverifying_phone_after_issue_blocks_pending_reset(): void
    {
        $user = $this->verifiedPhoneUser(
            password: 'unverified-after-issue-old'
        );

        $plainCode = $this->issuePhoneResetCode($user);

        $user->forceFill([
            'phone_verified_at' => null,
        ])->save();

        $this->reset(
            '+33612345678',
            $plainCode,
            'unverified-after-issue-new'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'unverified-after-issue-old',
                $user->fresh()->password
            )
        );

        $this->assertSame(
            0,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->whereNull('consumed_at')
                ->count()
        );
    }

    public function test_deactivating_account_after_issue_blocks_pending_phone_reset(): void
    {
        $user = $this->verifiedPhoneUser(
            password: 'inactive-after-issue-old'
        );

        $plainCode = $this->issuePhoneResetCode($user);

        $user->forceFill([
            'active' => false,
        ])->save();

        $this->reset(
            '+33612345678',
            $plainCode,
            'inactive-after-issue-new'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'inactive-after-issue-old',
                $user->fresh()->password
            )
        );
    }

    public function test_successful_email_reset_invalidates_pending_whatsapp_reset_code(): void
    {
        $user = $this->verifiedDualUser(
            password: 'dual-channel-old-password'
        );

        $codes = app(
            AuthenticationCodeService::class
        );

        $emailCode = $codes->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            'dual-channel@example.test'
        );

        $phoneCode = $codes->issue(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            '+33612345678'
        );

        $this->reset(
            'dual-channel@example.test',
            $emailCode,
            'dual-channel-first-password'
        )->assertOk();

        $this->reset(
            '+33612345678',
            $phoneCode,
            'dual-channel-second-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'dual-channel-first-password',
                $user->fresh()->password
            )
        );

        $this->assertSame(
            0,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->whereNull('consumed_at')
                ->count()
        );
    }

    public function test_successful_whatsapp_reset_invalidates_pending_email_reset_code(): void
    {
        $user = $this->verifiedDualUser(
            password: 'dual-channel-phone-first-old'
        );

        $codes = app(
            AuthenticationCodeService::class
        );

        $emailCode = $codes->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            'dual-channel@example.test'
        );

        $phoneCode = $codes->issue(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            '+33612345678'
        );

        $this->reset(
            '+33612345678',
            $phoneCode,
            'dual-channel-phone-first-password'
        )->assertOk();

        $this->reset(
            'dual-channel@example.test',
            $emailCode,
            'dual-channel-email-second-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'dual-channel-phone-first-password',
                $user->fresh()->password
            )
        );

        $this->assertSame(
            0,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->whereNull('consumed_at')
                ->count()
        );
    }

    public function test_recovery_rate_limit_canonicalizes_international_phone_formatting(): void
    {
        $this->fakeNoDelivery();

        $formats = [
            '+33612345678',
            '+33 6 12 34 56 78',
            '+33 (6) 12 34 56 78',
            '0033 6 12 34 56 78',
            '+336 12 34 56 78',
        ];

        foreach ($formats as $format) {
            $this->forgot(
                $format
            )->assertOk();
        }

        $this->forgot(
            '+33 6 12 34 56 78'
        )->assertStatus(429);
    }

    public function test_recovery_rate_limit_canonicalizes_national_phone_with_country(): void
    {
        $this->fakeNoDelivery();

        $formats = [
            '06 12 34 56 78',
            '0612345678',
            '06.12.34.56.78',
            '06-12-34-56-78',
            '06 1234 5678',
        ];

        foreach ($formats as $format) {
            $this->forgot(
                $format,
                'FR'
            )->assertOk();
        }

        $this->forgot(
            '06 12 34 56 78',
            'fr'
        )->assertStatus(429);
    }

    public function test_malformed_recovery_identifier_never_breaks_rate_limiter(): void
    {
        $this->withHeader(
            'X-Salon-Slug',
            $this->salon->slug
        )
            ->postJson(
                '/api/auth/forgot-password',
                [
                    'email' => [
                        '+33612345678',
                    ],
                    'phone_country' => 'FR',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
            ]);
    }

    public function test_national_phone_can_complete_reset_with_same_country_context(): void
    {
        $user = $this->verifiedPhoneUser(
            password: 'national-reset-old-password'
        );

        $plainCode = $this->issuePhoneResetCode($user);

        $this->reset(
            '06 12 34 56 78',
            $plainCode,
            'national-reset-new-password',
            'FR'
        )->assertOk();

        $this->assertTrue(
            Hash::check(
                'national-reset-new-password',
                $user->fresh()->password
            )
        );
    }

    private function verifiedPhoneUser(
        string $password = 'phone-recovery-adversarial-password'
    ): User {
        $user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Phone Recovery Adversarial User',
            'email' => null,
            'phone' => '+33612345678',
            'password' => Hash::make($password),
            'role' => 'client',
            'active' => true,
        ]);

        $user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function verifiedDualUser(
        string $password
    ): User {
        $user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Dual Recovery User',
            'email' => 'dual-channel@example.test',
            'phone' => '+33612345678',
            'password' => Hash::make($password),
            'role' => 'client',
            'active' => true,
        ]);

        $user->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function issuePhoneResetCode(
        User $user
    ): string {
        return app(
            AuthenticationCodeService::class
        )->issue(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            '+33612345678'
        );
    }

    private function forgot(
        mixed $identifier,
        ?string $phoneCountry = null
    ) {
        $payload = [
            'email' => $identifier,
        ];

        if ($phoneCountry !== null) {
            $payload['phone_country'] = $phoneCountry;
        }

        return $this->withHeader(
            'X-Salon-Slug',
            $this->salon->slug
        )->postJson(
            '/api/auth/forgot-password',
            $payload
        );
    }

    private function reset(
        string $identifier,
        string $plainCode,
        string $newPassword,
        ?string $phoneCountry = null
    ) {
        $payload = [
            'email' => $identifier,
            'token' => $plainCode,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ];

        if ($phoneCountry !== null) {
            $payload['phone_country'] = $phoneCountry;
        }

        return $this->withHeader(
            'X-Salon-Slug',
            $this->salon->slug
        )->postJson(
            '/api/auth/reset-password',
            $payload
        );
    }

    private function fakeNoDelivery(): void
    {
        $delivery = Mockery::mock(
            AuthenticationCodeDeliveryService::class
        );

        $delivery->shouldNotReceive(
            'deliver'
        );

        $this->app->instance(
            AuthenticationCodeDeliveryService::class,
            $delivery
        );
    }
}
