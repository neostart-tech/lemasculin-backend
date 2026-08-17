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
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AccountIdentityChangeAdversarialSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'Identity Change Security Salon',
            'slug' => 'identity-change-security-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Identity Change Security User',
            'email' => 'identity-security@example.test',
            'phone' => '+22890112233',
            'password' => Hash::make('identity-security-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->user->forceFill([
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
        ])->save();

        config()->set([
            'account_verification.resend_cooldown_seconds' => 60,
            'account_verification.max_resends' => 5,
        ]);
    }

    public function test_repeating_same_change_request_cannot_bypass_resend_cooldown(): void
    {
        $this->fakeDelivery(times: 1);
        $this->actingAsUser();

        $payload = [
            'channel' => AuthenticationCode::CHANNEL_EMAIL,
            'destination' => 'cooldown-target@example.test',
            'current_password' => 'identity-security-password',
        ];

        $this->withSalon()
            ->postJson('/api/auth/identity-change/request', $payload)
            ->assertOk();

        $this->withSalon()
            ->postJson('/api/auth/identity-change/request', $payload)
            ->assertStatus(429);

        $this->assertSame(
            1,
            AuthenticationCode::query()
                ->where('user_id', $this->user->id)
                ->where('purpose', AuthenticationCode::PURPOSE_EMAIL_CHANGE)
                ->count()
        );
    }

    public function test_new_destination_invalidates_previous_pending_change_code(): void
    {
        $codes = [];

        $this->fakeDelivery(
            times: 2,
            assertion: function (
                User $user,
                string $channel,
                string $purpose,
                string $destination,
                string $plainCode
            ) use (&$codes): void {
                $codes[$destination] = $plainCode;
            }
        );

        $this->actingAsUser();

        $first = 'first-change@example.test';
        $second = 'second-change@example.test';

        $this->requestEmailChange($first)->assertOk();
        $this->requestEmailChange($second)->assertOk();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $first,
                    'code' => $codes[$first],
                ]
            )
            ->assertStatus(400);

        $this->assertSame(
            'identity-security@example.test',
            $this->user->fresh()->email_normalized
        );

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $second,
                    'code' => $codes[$second],
                ]
            )
            ->assertOk();

        $this->assertSame(
            $second,
            $this->user->fresh()->email_normalized
        );
    }

    public function test_expired_change_code_never_replaces_identity(): void
    {
        $plainCode = null;

        $this->fakeDelivery(
            assertion: function (
                User $user,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $this->actingAsUser();

        $destination = 'expired-change@example.test';

        $this->requestEmailChange($destination)->assertOk();

        $code = AuthenticationCode::query()
            ->where('user_id', $this->user->id)
            ->where('destination', $destination)
            ->latest('id')
            ->firstOrFail();

        $code->forceFill([
            'expires_at' => now()->subSecond(),
        ])->save();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'code' => $plainCode,
                ]
            )
            ->assertStatus(400);

        $this->assertSame(
            'identity-security@example.test',
            $this->user->fresh()->email_normalized
        );
    }

    public function test_duplicate_created_after_request_blocks_verification_without_replacing_identity(): void
    {
        $plainCode = null;

        $this->fakeDelivery(
            assertion: function (
                User $user,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $this->actingAsUser();

        $destination = 'race-duplicate@example.test';

        $this->requestEmailChange($destination)->assertOk();

        User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Race Duplicate User',
            'email' => $destination,
            'password' => Hash::make('race-duplicate-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'code' => $plainCode,
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['destination']);

        $this->assertSame(
            'identity-security@example.test',
            $this->user->fresh()->email_normalized
        );
    }

    public function test_delivery_failure_invalidates_exact_unsent_change_code(): void
    {
        $delivery = Mockery::mock(
            AuthenticationCodeDeliveryService::class
        );

        $delivery
            ->shouldReceive('deliver')
            ->once()
            ->andThrow(new RuntimeException('provider-secret-detail'));

        $this->app->instance(
            AuthenticationCodeDeliveryService::class,
            $delivery
        );

        $this->actingAsUser();

        $destination = 'delivery-failure@example.test';

        $this->requestEmailChange($destination)
            ->assertStatus(503)
            ->assertJsonMissing(['provider-secret-detail']);

        $code = AuthenticationCode::query()
            ->where('user_id', $this->user->id)
            ->where('destination', $destination)
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull($code->consumed_at);

        $this->assertSame(
            'identity-security@example.test',
            $this->user->fresh()->email_normalized
        );
    }

    public function test_spoofed_salon_header_cannot_move_identity_change_to_other_salon(): void
    {
        $otherSalon = $this->otherSalon();
        $plainCode = null;

        $this->fakeDelivery(
            assertion: function (
                User $user,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $this->actingAsUser();

        $destination = 'anchored-salon@example.test';

        $this->withHeader('X-Salon-Slug', $otherSalon->slug)
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'current_password' => 'identity-security-password',
                ]
            )
            ->assertOk();

        $this->assertDatabaseHas(
            'authentication_codes',
            [
                'salon_id' => $this->salon->id,
                'user_id' => $this->user->id,
                'destination' => $destination,
            ]
        );

        $this->assertDatabaseMissing(
            'authentication_codes',
            [
                'salon_id' => $otherSalon->id,
                'user_id' => $this->user->id,
                'destination' => $destination,
            ]
        );

        $this->withHeader('X-Salon-Slug', $otherSalon->slug)
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'code' => $plainCode,
                ]
            )
            ->assertOk();
    }

    public function test_same_destination_in_other_salon_does_not_block_change(): void
    {
        $otherSalon = $this->otherSalon();

        User::query()->create([
            'salon_id' => $otherSalon->id,
            'name' => 'Other Salon Identity',
            'email' => 'shared-change@example.test',
            'password' => Hash::make('other-salon-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $this->fakeDelivery();
        $this->actingAsUser();

        $this->requestEmailChange(
            'shared-change@example.test'
        )->assertOk();
    }

    public function test_inactive_account_cannot_complete_pending_change(): void
    {
        $plainCode = null;

        $this->fakeDelivery(
            assertion: function (
                User $user,
                string $channel,
                string $purpose,
                string $destination,
                string $code
            ) use (&$plainCode): void {
                $plainCode = $code;
            }
        );

        $this->actingAsUser();

        $destination = 'inactive-pending@example.test';

        $this->requestEmailChange($destination)->assertOk();

        $this->user->forceFill([
            'active' => false,
        ])->save();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/verify',
                [
                    'channel' => AuthenticationCode::CHANNEL_EMAIL,
                    'destination' => $destination,
                    'code' => $plainCode,
                ]
            )
            ->assertUnauthorized();

        $this->assertSame(
            'identity-security@example.test',
            $this->user->fresh()->email_normalized
        );
    }

    public function test_invalid_phone_country_never_creates_change_code(): void
    {
        $this->fakeNoDelivery();
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                    'destination' => '06 12 34 56 78',
                    'phone_country' => 'XX',
                    'current_password' => 'identity-security-password',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['destination']);

        $this->assertDatabaseMissing(
            'authentication_codes',
            [
                'user_id' => $this->user->id,
                'purpose' => AuthenticationCode::PURPOSE_PHONE_CHANGE,
            ]
        );
    }

    public function test_phone_change_never_transfers_client_owned_by_another_user(): void
    {
        $owner = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Existing Client Owner',
            'email' => 'existing-owner@example.test',
            'password' => Hash::make('existing-owner-password'),
            'role' => 'client',
            'active' => true,
        ]);

        $destination = '+33612345678';

        $category = ClientCategory::query()
            ->firstOrCreate(
                [
                    'name' => 'Identity Change Standard',
                ],
                [
                    'description' => 'Clients de test',
                    'discount_percentage' => 0,
                    'color' => '#9a6642',
                ]
            );

        $ownedClient = Client::query()->create([
            'salon_id' => $this->salon->id,
            'user_id' => $owner->id,
            'first_name' => 'Owned',
            'last_name' => 'Client',
            'email' => null,
            'email_normalized' => null,
            'phone' => $destination,
            'phone_normalized' => $destination,
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);

        $plainCode = null;

        $this->fakeDelivery(
            assertion: function (
                User $user,
                string $channel,
                string $purpose,
                string $sentDestination,
                string $code
            ) use (&$plainCode, $destination): void {
                $this->assertSame(
                    $destination,
                    $sentDestination
                );

                $plainCode = $code;
            }
        );

        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/identity-change/request',
                [
                    'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                    'destination' => $destination,
                    'current_password' => 'identity-security-password',
                ]
            )
            ->assertOk();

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

        $this->assertSame(
            $owner->id,
            $ownedClient->fresh()->user_id
        );

        $this->assertSame(
            $destination,
            $this->user->fresh()->phone_normalized
        );
    }

    private function actingAsUser(): void
    {
        Sanctum::actingAs($this->user);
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
                    'current_password' => 'identity-security-password',
                ]
            );
    }

    private function otherSalon(): Salon
    {
        return Salon::query()->create([
            'name' => 'Other Identity Security Salon',
            'slug' => 'other-identity-security-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);
    }

    private function fakeNoDelivery(): void
    {
        $delivery = Mockery::mock(
            AuthenticationCodeDeliveryService::class
        );

        $delivery->shouldNotReceive('deliver');

        $this->app->instance(
            AuthenticationCodeDeliveryService::class,
            $delivery
        );
    }

    private function fakeDelivery(
        int $times = 1,
        ?callable $assertion = null
    ): void {
        $delivery = Mockery::mock(
            AuthenticationCodeDeliveryService::class
        );

        $delivery
            ->shouldReceive('deliver')
            ->times($times)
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
                            $user,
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
