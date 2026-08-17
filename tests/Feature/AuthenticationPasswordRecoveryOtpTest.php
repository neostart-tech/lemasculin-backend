<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Authentication\AuthenticationCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class AuthenticationPasswordRecoveryOtpTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;
    private Salon $sabEsthetic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()
            ->where('slug', 'le-masculin')
            ->firstOrFail();

        $this->sabEsthetic = Salon::query()->create([
            'name' => 'Sab Esthetic Recovery',
            'slug' => 'sab-esthetic-recovery',
            'domain' => null,
            'is_active' => true,
            'is_default' => false,
            'settings' => [
                'timezone' => 'Africa/Lome',
            ],
        ]);
    }

    public function test_verified_email_recovery_issues_and_delivers_otp(): void
    {
        Notification::fake();

        $user = $this->verifiedUser($this->leMasculin);

        $response = $this->forgot(
            $this->leMasculin,
            $user->email
        );

        $response
            ->assertOk()
            ->assertExactJson($this->genericRecoveryResponse())
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('code');

        $code = AuthenticationCode::query()
            ->where('salon_id', $this->leMasculin->id)
            ->where('user_id', $user->id)
            ->where(
                'channel',
                AuthenticationCode::CHANNEL_EMAIL
            )
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->whereNull('consumed_at')
            ->sole();

        $this->assertSame(
            mb_strtolower($user->email),
            $code->destination
        );

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class
        );

        $this->assertDatabaseMissing(
            'password_reset_tokens',
            [
                'salon_id' => $user->salon_id,
                'email' => mb_strtolower($user->email),
            ]
        );
    }

    public function test_unknown_email_keeps_generic_response_and_creates_no_otp(): void
    {
        Notification::fake();

        $known = $this->verifiedUser($this->leMasculin);

        $knownResponse = $this->forgot(
            $this->leMasculin,
            $known->email
        );

        AuthenticationCode::query()->delete();

        $unknownResponse = $this->forgot(
            $this->leMasculin,
            Str::uuid().'@example.test'
        );

        $this->assertSame(
            $knownResponse->getStatusCode(),
            $unknownResponse->getStatusCode()
        );

        $this->assertSame(
            $knownResponse->json(),
            $unknownResponse->json()
        );

        $this->assertDatabaseCount(
            'authentication_codes',
            0
        );
    }

    public function test_inactive_user_receives_no_recovery_otp(): void
    {
        Notification::fake();

        $user = $this->verifiedUser(
            $this->leMasculin,
            active: false
        );

        $this->forgot(
            $this->leMasculin,
            $user->email
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            );

        $this->assertDatabaseCount(
            'authentication_codes',
            0
        );

        Notification::assertNothingSent();
    }

    public function test_unverified_email_receives_no_recovery_otp(): void
    {
        Notification::fake();

        $user = $this->user(
            $this->leMasculin,
            verified: false
        );

        $this->forgot(
            $this->leMasculin,
            $user->email
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            );

        $this->assertDatabaseCount(
            'authentication_codes',
            0
        );

        Notification::assertNothingSent();
    }

    public function test_delivery_failure_leaves_no_active_unsent_otp(): void
    {
        $user = $this->verifiedUser($this->leMasculin);

        $this->mock(
            AuthenticationCodeDeliveryService::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('deliver')
                    ->once()
                    ->andThrow(
                        new \RuntimeException(
                            'Simulated mail transport failure.'
                        )
                    );
            }
        );

        $this->forgot(
            $this->leMasculin,
            $user->email
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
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

    public function test_forgot_password_does_not_revoke_existing_session(): void
    {
        Notification::fake();

        $user = $this->verifiedUser($this->leMasculin);

        $token = $user
            ->createToken('recovery-existing-session')
            ->plainTextToken;

        $this->forgot(
            $this->leMasculin,
            $user->email
        )->assertOk();

        $this->withHeaders([
            'X-Salon-Slug' => $this->leMasculin->slug,
            'Authorization' => 'Bearer '.$token,
        ])
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_new_recovery_request_invalidates_previous_otp(): void
    {
        Notification::fake();

        $user = $this->verifiedUser($this->leMasculin);

        $this->forgot(
            $this->leMasculin,
            $user->email
        )->assertOk();

        $first = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->latest('id')
            ->firstOrFail();

        $this->forgot(
            $this->leMasculin,
            strtoupper($user->email)
        )->assertOk();

        $records = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $records);

        $this->assertNotNull(
            $records->first()->consumed_at
        );

        $this->assertNull(
            $records->last()->consumed_at
        );

        $this->assertSame(
            $first->id,
            $records->first()->id
        );
    }

    public function test_valid_otp_resets_password_revokes_sessions_and_is_consumed(): void
    {
        $user = $this->verifiedUser(
            $this->leMasculin,
            password: 'recovery-old-password'
        );

        $user->createToken('first-device');
        $user->createToken('second-device');

        $plainCode = $this->issuePasswordResetCode($user);

        $this->reset(
            $this->leMasculin,
            $user->email,
            $plainCode,
            'recovery-new-password'
        )
            ->assertOk()
            ->assertExactJson([
                'message' => (
                    'Mot de passe mis à jour avec succès !'
                ),
            ]);

        $this->assertTrue(
            Hash::check(
                'recovery-new-password',
                $user->fresh()->password
            )
        );

        $this->assertSame(
            0,
            $user->tokens()->count()
        );

        $this->assertNotNull(
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->sole()
                ->consumed_at
        );
    }

    public function test_wrong_otp_keeps_password_and_existing_session(): void
    {
        $user = $this->verifiedUser(
            $this->leMasculin,
            password: 'wrong-code-old-password'
        );

        $token = $user
            ->createToken('session-before-wrong-code')
            ->plainTextToken;

        $this->issuePasswordResetCode($user);

        $this->reset(
            $this->leMasculin,
            $user->email,
            '000000',
            'wrong-code-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'wrong-code-old-password',
                $user->fresh()->password
            )
        );

        $this->withHeaders([
            'X-Salon-Slug' => $this->leMasculin->slug,
            'Authorization' => 'Bearer '.$token,
        ])
            ->getJson('/api/auth/me')
            ->assertOk();

        $record = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->sole();

        $this->assertSame(1, $record->attempts);
        $this->assertNull($record->consumed_at);
    }

    public function test_expired_otp_is_rejected_and_consumed(): void
    {
        $user = $this->verifiedUser(
            $this->leMasculin,
            password: 'expired-code-old-password'
        );

        $plainCode = $this->issuePasswordResetCode($user);

        AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->update([
                'expires_at' => now()->subSecond(),
            ]);

        $this->reset(
            $this->leMasculin,
            $user->email,
            $plainCode,
            'expired-code-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'expired-code-old-password',
                $user->fresh()->password
            )
        );

        $this->assertNotNull(
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->sole()
                ->consumed_at
        );
    }

    public function test_reset_otp_is_strictly_scoped_to_current_salon(): void
    {
        $foreignUser = $this->verifiedUser(
            $this->sabEsthetic,
            password: 'foreign-old-password'
        );

        $plainCode = $this->issuePasswordResetCode(
            $foreignUser
        );

        $this->reset(
            $this->leMasculin,
            $foreignUser->email,
            $plainCode,
            'foreign-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'foreign-old-password',
                $foreignUser->fresh()->password
            )
        );

        $this->assertNull(
            AuthenticationCode::query()
                ->where('user_id', $foreignUser->id)
                ->sole()
                ->consumed_at
        );
    }

    public function test_reset_otp_is_single_use(): void
    {
        $user = $this->verifiedUser(
            $this->leMasculin,
            password: 'single-use-old-password'
        );

        $plainCode = $this->issuePasswordResetCode($user);

        $this->reset(
            $this->leMasculin,
            $user->email,
            $plainCode,
            'single-use-new-password'
        )->assertOk();

        $this->reset(
            $this->leMasculin,
            $user->email,
            $plainCode,
            'single-use-second-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'single-use-new-password',
                $user->fresh()->password
            )
        );
    }

    public function test_reset_rejects_non_numeric_otp_shape(): void
    {
        $user = $this->verifiedUser($this->leMasculin);

        $this->reset(
            $this->leMasculin,
            $user->email,
            'legacy-reset-token',
            'numeric-code-required'
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);
    }

    public function test_legacy_reset_token_cannot_be_used_after_otp_transition(): void
    {
        $user = $this->verifiedUser(
            $this->leMasculin,
            password: 'legacy-token-old-password'
        );

        DB::table('password_reset_tokens')->insert([
            'salon_id' => $user->salon_id,
            'email' => mb_strtolower($user->email),
            'token' => Hash::make('123456'),
            'created_at' => now(),
        ]);

        $this->reset(
            $this->leMasculin,
            $user->email,
            '123456',
            'legacy-token-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'legacy-token-old-password',
                $user->fresh()->password
            )
        );
    }

    private function forgot(
        Salon $salon,
        string $email
    ) {
        return $this
            ->withHeader('X-Salon-Slug', $salon->slug)
            ->postJson(
                '/api/auth/forgot-password',
                ['email' => $email]
            );
    }

    private function reset(
        Salon $salon,
        string $email,
        string $token,
        string $password
    ) {
        return $this
            ->withHeader('X-Salon-Slug', $salon->slug)
            ->postJson(
                '/api/auth/reset-password',
                [
                    'email' => $email,
                    /*
                     * Historical request key intentionally preserved.
                     * Its value is now the numeric OTP.
                     */
                    'token' => $token,
                    'password' => $password,
                    'password_confirmation' => $password,
                ]
            );
    }

    private function genericRecoveryResponse(): array
    {
        return [
            'message' => (
                'Si un compte correspond à cette adresse, '
                .'des instructions ont été envoyées.'
            ),
        ];
    }

    private function verifiedUser(
        Salon $salon,
        bool $active = true,
        string $password = 'recovery-password'
    ): User {
        return $this->user(
            $salon,
            $active,
            true,
            $password
        );
    }

    private function user(
        Salon $salon,
        bool $active = true,
        bool $verified = true,
        string $password = 'recovery-password'
    ): User {
        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Recovery '.Str::random(8),
            'email' => Str::uuid().'@example.test',
            'password' => Hash::make($password),
            'role' => 'client',
            'active' => $active,
        ]);

        if ($verified) {
            $user->forceFill([
                'email_verified_at' => now(),
            ])->save();
        }

        return $user->fresh();
    }

    private function issuePasswordResetCode(
        User $user
    ): string {
        return app(AuthenticationCodeService::class)
            ->issue(
                $user,
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                $user->email
            );
    }
}
