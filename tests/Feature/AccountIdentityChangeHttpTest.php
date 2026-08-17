<?php

namespace Tests\Feature;

use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class AccountIdentityChangeHttpTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'Identity Change Salon',
            'slug' => 'identity-change-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Identity Change User',
            'email' => 'current-identity@example.test',
            'phone' => '+22890112233',
            'password' => Hash::make(
                'identity-change-password'
            ),
            'role' => 'client',
            'active' => true,
        ]);

        $this->user->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save();
    }

    public function test_identity_change_request_requires_authentication(): void
    {
        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => 'new-identity@example.test',
                    'current_password' => 'identity-change-password',
                ]
            )
            ->assertUnauthorized();
    }

    public function test_email_change_request_keeps_current_verified_identity_until_otp_is_verified(): void
    {
        $plainCode = null;

        $this->fakeDelivery(
            function (
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $this->assertSame(
                    AuthenticationCode::CHANNEL_EMAIL,
                    $channel
                );
                $this->assertSame(
                    AuthenticationCode::PURPOSE_EMAIL_CHANGE,
                    $purpose
                );
                $this->assertSame(
                    'new-identity@example.test',
                    $destination
                );

                $plainCode = $code;
            }
        );

        $token = $this->user
            ->createToken('identity-change-existing-session');

        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => ' New-Identity@Example.Test ',
                    'current_password' => 'identity-change-password',
                ]
            )
            ->assertOk();

        $fresh = $this->user->fresh();

        $this->assertSame(
            'current-identity@example.test',
            $fresh->email_normalized
        );
        $this->assertNotNull(
            $fresh->email_verified_at
        );
        $this->assertNotNull($plainCode);

        $this->assertDatabaseHas(
            'authentication_codes',
            [
                'salon_id' => $this->salon->id,
                'user_id' => $this->user->id,
                'channel' => AuthenticationCode::CHANNEL_EMAIL,
                'purpose' => AuthenticationCode::PURPOSE_EMAIL_CHANGE,
                'destination' => 'new-identity@example.test',
            ]
        );

        $this->assertDatabaseHas(
            'personal_access_tokens',
            ['id' => $token->accessToken->id]
        );
    }

    public function test_identity_change_request_requires_current_password(): void
    {
        $this->fakeNoDelivery();

        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => 'new-identity@example.test',
                    'current_password' => 'wrong-password',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'current_password',
            ]);

        $this->assertDatabaseMissing(
            'authentication_codes',
            [
                'user_id' => $this->user->id,
                'purpose' => AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            ]
        );
    }

    public function test_email_change_request_rejects_duplicate_identity_in_same_salon(): void
    {
        User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Duplicate Email User',
            'email' => 'already-used@example.test',
            'password' => Hash::make('duplicate-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->fakeNoDelivery();

        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => 'already-used@example.test',
                    'current_password' => 'identity-change-password',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'destination',
            ]);

        $this->assertDatabaseMissing(
            'authentication_codes',
            [
                'user_id' => $this->user->id,
                'destination' => 'already-used@example.test',
            ]
        );
    }

    public function test_wrong_email_change_code_keeps_old_identity_and_sessions(): void
    {
        $this->fakeDelivery();

        $token = $this->user
            ->createToken('identity-change-wrong-code-session');

        $this->actingAsUser();

        $destination = 'pending-email@example.test';

        $this->requestEmailChange(
            $destination
        )->assertOk();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'code' => '999999',
                ]
            )
            ->assertStatus(400);

        $fresh = $this->user->fresh();

        $this->assertSame(
            'current-identity@example.test',
            $fresh->email_normalized
        );
        $this->assertNotNull(
            $fresh->email_verified_at
        );

        $this->assertDatabaseHas(
            'personal_access_tokens',
            ['id' => $token->accessToken->id]
        );
    }

    public function test_valid_email_change_code_replaces_identity_marks_it_verified_and_revokes_sessions(): void
    {
        $plainCode = null;

        $this->fakeDelivery(
            function (
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $token = $this->user
            ->createToken('identity-change-success-session');

        $this->actingAsUser();

        $destination = 'verified-new-email@example.test';

        $this->requestEmailChange(
            $destination
        )->assertOk();

        $this->assertNotNull($plainCode);

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'code' => $plainCode,
                ]
            )
            ->assertOk();

        $fresh = $this->user->fresh();

        $this->assertSame(
            $destination,
            $fresh->email_normalized
        );
        $this->assertSame(
            $destination,
            $fresh->email
        );
        $this->assertNotNull(
            $fresh->email_verified_at
        );

        $this->assertDatabaseMissing(
            'personal_access_tokens',
            ['id' => $token->accessToken->id]
        );
    }

    public function test_phone_change_request_normalizes_destination_without_mutating_current_phone(): void
    {
        $plainCode = null;

        $this->fakeDelivery(
            function (
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $this->assertSame(
                    AuthenticationCode::CHANNEL_WHATSAPP,
                    $channel
                );
                $this->assertSame(
                    AuthenticationCode::PURPOSE_PHONE_CHANGE,
                    $purpose
                );
                $this->assertSame(
                    '+33612345678',
                    $destination
                );

                $plainCode = $code;
            }
        );

        $token = $this->user
            ->createToken('phone-change-existing-session');

        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                    'destination' => '06 12 34 56 78',
                    'phone_country' => 'FR',
                    'current_password' => 'identity-change-password',
                ]
            )
            ->assertOk();

        $fresh = $this->user->fresh();

        $this->assertSame(
            '+22890112233',
            $fresh->phone_normalized
        );
        $this->assertNotNull(
            $fresh->phone_verified_at
        );
        $this->assertNotNull($plainCode);

        $this->assertDatabaseHas(
            'authentication_codes',
            [
                'salon_id' => $this->salon->id,
                'user_id' => $this->user->id,
                'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                'purpose' => AuthenticationCode::PURPOSE_PHONE_CHANGE,
                'destination' => '+33612345678',
            ]
        );

        $this->assertDatabaseHas(
            'personal_access_tokens',
            ['id' => $token->accessToken->id]
        );
    }

    public function test_valid_phone_change_code_replaces_identity_marks_it_verified_and_revokes_sessions(): void
    {
        $plainCode = null;

        $this->fakeDelivery(
            function (
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $token = $this->user
            ->createToken('phone-change-success-session');

        $this->actingAsUser();

        $destination = '+33612345678';

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                    'destination' => $destination,
                    'current_password' => 'identity-change-password',
                ]
            )
            ->assertOk();

        $this->assertNotNull($plainCode);

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                    'destination' => $destination,
                    'code' => $plainCode,
                ]
            )
            ->assertOk();

        $fresh = $this->user->fresh();

        $this->assertSame(
            $destination,
            $fresh->phone
        );
        $this->assertSame(
            $destination,
            $fresh->phone_normalized
        );
        $this->assertNotNull(
            $fresh->phone_verified_at
        );

        $this->assertDatabaseMissing(
            'personal_access_tokens',
            ['id' => $token->accessToken->id]
        );
    }

    public function test_admin_user_update_cannot_replace_verified_email_directly(): void
    {
        $admin = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Identity Admin',
            'email' => 'identity-admin@example.test',
            'password' => Hash::make('admin-password'),
            'role' => 'admin',
            'active' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->withSalon()
            ->putJson(
                "/api/users/{$this->user->id}",
                [
                    'name' => $this->user->name,
                    'email' => 'admin-replaced@example.test',
                    'phone' => $this->user->phone,
                    'role' => 'client',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
            ]);

        $fresh = $this->user->fresh();

        $this->assertSame(
            'current-identity@example.test',
            $fresh->email_normalized
        );
        $this->assertNotNull(
            $fresh->email_verified_at
        );
    }

    private function actingAsUser(): void
    {
        Sanctum::actingAs(
            $this->user
        );
    }

    private function withSalon()
    {
        return $this->withHeader(
            'X-Salon-Slug',
            $this->salon->slug
        );
    }

    private function requestEmailChange(
        string $destination
    ) {
        return $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'current_password' => 'identity-change-password',
                ]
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
        ?callable $assertion = null
    ): void {
        $delivery = Mockery::mock(
            AuthenticationCodeDeliveryService::class
        );

        $delivery
            ->shouldReceive('deliver')
            ->zeroOrMoreTimes()
            ->withArgs(
                function (
                    User $user,
                    string $channel,
                    string $purpose,
                    string $destination,
                    string $plainCode
                ) use ($assertion): bool {
                    $this->assertSame(
                        $this->user->id,
                        $user->id
                    );

                    $this->assertMatchesRegularExpression(
                        '/^\d{4,9}$/',
                        $plainCode
                    );

                    if ($assertion !== null) {
                        $assertion(
                            $channel,
                            $purpose,
                            $destination,
                            $plainCode
                        );
                    }

                    return true;
                }
            );

        $this->app->instance(
            AuthenticationCodeDeliveryService::class,
            $delivery
        );
    }
}
