<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AuthenticationPhonePasswordRecoveryOtpTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'Phone Recovery Salon',
            'slug' => 'phone-recovery-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);
    }

    public function test_verified_phone_recovery_issues_and_delivers_whatsapp_otp(): void
    {
        $user = $this->phoneUser();

        $plainCode = null;

        $this->fakeDelivery(
            function (
                User $deliveredUser,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (
                $user,
                &$plainCode
            ): void {
                $this->assertSame(
                    $user->id,
                    $deliveredUser->id
                );

                $this->assertSame(
                    AuthenticationCode::CHANNEL_WHATSAPP,
                    $channel
                );

                $this->assertSame(
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    $purpose
                );

                $this->assertSame(
                    '+33612345678',
                    $destination
                );

                $plainCode = $code;
            }
        );

        $this->forgot(
            '+33612345678'
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            )
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('code');

        $this->assertNotNull(
            $plainCode
        );

        $record = AuthenticationCode::query()
            ->where('salon_id', $this->salon->id)
            ->where('user_id', $user->id)
            ->where(
                'channel',
                AuthenticationCode::CHANNEL_WHATSAPP
            )
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_PASSWORD_RESET
            )
            ->whereNull('consumed_at')
            ->sole();

        $this->assertSame(
            '+33612345678',
            $record->destination
        );
    }

    public function test_national_phone_recovery_uses_explicit_country_and_canonical_destination(): void
    {
        $user = $this->phoneUser();

        $plainCode = null;

        $this->fakeDelivery(
            function (
                User $deliveredUser,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (
                $user,
                &$plainCode
            ): void {
                $this->assertSame(
                    $user->id,
                    $deliveredUser->id
                );

                $this->assertSame(
                    '+33612345678',
                    $destination
                );

                $plainCode = $code;
            }
        );

        $this->forgot(
            '06 12 34 56 78',
            'FR'
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            );

        $this->assertNotNull(
            $plainCode
        );

        $this->assertDatabaseHas(
            'authentication_codes',
            [
                'salon_id' => $this->salon->id,
                'user_id' => $user->id,
                'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                'purpose' => AuthenticationCode::PURPOSE_PASSWORD_RESET,
                'destination' => '+33612345678',
            ]
        );
    }

    public function test_national_phone_without_country_is_rejected_without_otp(): void
    {
        $this->phoneUser();

        $this->fakeNoDelivery();

        $this->forgot(
            '06 12 34 56 78'
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
            ]);

        $this->assertDatabaseCount(
            'authentication_codes',
            0
        );
    }

    public function test_unknown_phone_keeps_generic_response_and_creates_no_otp(): void
    {
        $known = $this->phoneUser();

        $this->fakeDelivery(
            function (
                User $user,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use ($known): void {
                $this->assertSame(
                    $known->id,
                    $user->id
                );
            }
        );

        $knownResponse = $this->forgot(
            '+33612345678'
        );

        AuthenticationCode::query()->delete();

        $this->fakeNoDelivery();

        $unknownResponse = $this->forgot(
            '+33699999999'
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

    public function test_unverified_phone_receives_no_recovery_otp(): void
    {
        $this->phoneUser(
            verified: false
        );

        $this->fakeNoDelivery();

        $this->forgot(
            '+33612345678'
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            );

        $this->assertDatabaseCount(
            'authentication_codes',
            0
        );
    }

    public function test_inactive_phone_user_receives_no_recovery_otp(): void
    {
        $this->phoneUser(
            active: false
        );

        $this->fakeNoDelivery();

        $this->forgot(
            '+33612345678'
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            );

        $this->assertDatabaseCount(
            'authentication_codes',
            0
        );
    }

    public function test_whatsapp_delivery_failure_leaves_no_active_unsent_recovery_otp(): void
    {
        $user = $this->phoneUser();

        $delivery = Mockery::mock(
            AuthenticationCodeDeliveryService::class
        );

        $delivery
            ->shouldReceive('deliver')
            ->once()
            ->andThrow(
                new RuntimeException(
                    'whatsapp-provider-secret-detail'
                )
            );

        $this->app->instance(
            AuthenticationCodeDeliveryService::class,
            $delivery
        );

        $this->forgot(
            '+33612345678'
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            )
            ->assertJsonMissing([
                'whatsapp-provider-secret-detail',
            ]);

        $this->assertSame(
            0,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'channel',
                    AuthenticationCode::CHANNEL_WHATSAPP
                )
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->whereNull('consumed_at')
                ->count()
        );
    }

    public function test_valid_whatsapp_otp_resets_password_revokes_sessions_and_is_consumed(): void
    {
        $user = $this->phoneUser(
            password: 'phone-recovery-old-password'
        );

        $user->createToken('phone-recovery-first-device');
        $user->createToken('phone-recovery-second-device');

        $plainCode = null;

        $this->fakeDelivery(
            function (
                User $deliveredUser,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $this->forgot(
            '+33612345678'
        )->assertOk();

        $this->assertNotNull(
            $plainCode
        );

        $this->reset(
            '+33612345678',
            $plainCode,
            'phone-recovery-new-password'
        )
            ->assertOk()
            ->assertExactJson([
                'message' => 'Mot de passe mis à jour avec succès !',
            ]);

        $fresh = $user->fresh();

        $this->assertTrue(
            Hash::check(
                'phone-recovery-new-password',
                $fresh->password
            )
        );

        $this->assertSame(
            0,
            $fresh->tokens()->count()
        );

        $this->assertNotNull(
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->where(
                    'channel',
                    AuthenticationCode::CHANNEL_WHATSAPP
                )
                ->where(
                    'purpose',
                    AuthenticationCode::PURPOSE_PASSWORD_RESET
                )
                ->sole()
                ->consumed_at
        );
    }

    public function test_wrong_whatsapp_otp_keeps_password_and_existing_session(): void
    {
        $user = $this->phoneUser(
            password: 'wrong-phone-recovery-old-password'
        );

        $token = $user
            ->createToken('phone-session-before-wrong-otp')
            ->plainTextToken;

        $plainCode = null;

        $this->fakeDelivery(
            function (
                User $deliveredUser,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $this->forgot(
            '+33612345678'
        )->assertOk();

        $this->assertNotNull(
            $plainCode
        );

        $wrongCode = $plainCode === '000000'
            ? '111111'
            : '000000';

        $this->reset(
            '+33612345678',
            $wrongCode,
            'wrong-phone-recovery-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'wrong-phone-recovery-old-password',
                $user->fresh()->password
            )
        );

        $this->withHeaders([
            'X-Salon-Slug' => $this->salon->slug,
            'Authorization' => 'Bearer '.$token,
        ])
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath(
                'id',
                $user->id
            );
    }

    public function test_phone_recovery_is_strictly_scoped_to_current_salon(): void
    {
        $foreignSalon = Salon::query()->create([
            'name' => 'Foreign Phone Recovery Salon',
            'slug' => 'foreign-phone-recovery-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);

        $foreignUser = $this->phoneUser(
            salon: $foreignSalon,
            phone: '+33611111111',
            password: 'foreign-phone-old-password'
        );

        $plainCode = null;

        $this->fakeDelivery(
            function (
                User $user,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $this->forgotForSalon(
            $foreignSalon,
            '+33611111111'
        )->assertOk();

        $this->assertNotNull(
            $plainCode
        );

        $this->reset(
            '+33611111111',
            $plainCode,
            'foreign-phone-new-password'
        )->assertBadRequest();

        $this->assertTrue(
            Hash::check(
                'foreign-phone-old-password',
                $foreignUser->fresh()->password
            )
        );
    }

    public function test_email_recovery_code_cannot_reset_password_through_phone_channel(): void
    {
        $user = $this->phoneUser(
            email: 'dual-recovery@example.test'
        );

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        $emailCode = app(
            \App\Services\Authentication\AuthenticationCodeService::class
        )->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            'dual-recovery@example.test'
        );

        $this->reset(
            '+33612345678',
            $emailCode,
            'cross-channel-new-password'
        )->assertBadRequest();

        $this->assertFalse(
            Hash::check(
                'cross-channel-new-password',
                $user->fresh()->password
            )
        );
    }

    public function test_client_phone_without_user_identity_cannot_receive_password_recovery(): void
    {
        $category = ClientCategory::query()
            ->firstOrCreate(
                [
                    'name' => 'Phone Recovery Client Category',
                ],
                [
                    'description' => 'Clients de test',
                    'discount_percentage' => 0,
                    'color' => '#9a6642',
                ]
            );

        Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => null,
            'first_name' => 'Business',
            'last_name' => 'Only',
            'email' => null,
            'email_normalized' => null,
            'phone' => '+33622222222',
            'phone_normalized' => '+33622222222',
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $this->fakeNoDelivery();

        $this->forgot(
            '+33622222222'
        )
            ->assertOk()
            ->assertExactJson(
                $this->genericRecoveryResponse()
            );

        $this->assertDatabaseCount(
            'authentication_codes',
            0
        );
    }

    private function phoneUser(
        bool $verified = true,
        bool $active = true,
        string $password = 'phone-recovery-password',
        ?Salon $salon = null,
        string $phone = '+33612345678',
        ?string $email = null
    ): User {
        $salon ??= $this->salon;

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Phone Recovery User',
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make($password),
            'role' => 'client',
            'active' => $active,
        ]);

        if ($verified) {
            $user->forceFill([
                'phone_verified_at' => now(),
            ])->save();
        }

        return $user->fresh();
    }

    private function forgot(
        string $identifier,
        ?string $phoneCountry = null
    ) {
        return $this->forgotForSalon(
            $this->salon,
            $identifier,
            $phoneCountry
        );
    }

    private function forgotForSalon(
        Salon $salon,
        string $identifier,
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
            $salon->slug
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

    private function fakeDelivery(
        callable $assertion
    ): void {
        $delivery = Mockery::mock(
            AuthenticationCodeDeliveryService::class
        );

        $delivery
            ->shouldReceive('deliver')
            ->once()
            ->withArgs(
                function (
                    User $user,
                    string $channel,
                    string $purpose,
                    string $destination,
                    string $plainCode
                ) use ($assertion): bool {
                    $this->assertMatchesRegularExpression(
                        '/^\d{4,9}$/',
                        $plainCode
                    );

                    $assertion(
                        $user,
                        $channel,
                        $purpose,
                        $destination,
                        $plainCode
                    );

                    return true;
                }
            );

        $this->app->instance(
            AuthenticationCodeDeliveryService::class,
            $delivery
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
}
