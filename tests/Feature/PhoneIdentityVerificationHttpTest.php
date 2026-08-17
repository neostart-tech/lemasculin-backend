<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class PhoneIdentityVerificationHttpTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private User $user;

    private HttpPhoneVerificationWhatsAppProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'HTTP Phone Verification Salon',
            'slug' => 'http-phone-verification-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'HTTP Phone Verification User',
            'email' => 'http-phone-verification@example.test',
            'email_verified_at' => now(),
            'phone' => '+22822212345',
            'phone_verified_at' => null,
            'password' => Hash::make(
                'password-for-http-phone-verification'
            ),
            'role' => 'client',
            'active' => true,
        ]);

        $this->provider = new HttpPhoneVerificationWhatsAppProvider();

        $this->app->instance(
            WhatsAppProviderInterface::class,
            $this->provider
        );

        config()->set([
            'salons.header' => 'X-Salon-Slug',
            'whatsapp.authentication.template_name' =>
                'authentication_code_copy_code_button',
            'whatsapp.authentication.language' => 'fr',
            'account_verification.resend_cooldown_seconds' => 60,
            'account_verification.max_resends' => 5,
        ]);
    }

    public function test_request_route_requires_authentication(): void
    {
        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertUnauthorized();

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_authenticated_user_can_request_code_for_current_phone(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertOk()
            ->assertExactJson([
                'message' => 'Code de vérification envoyé.',
            ]);

        $this->assertCount(
            1,
            $this->provider->calls
        );

        $this->assertSame(
            '+22822212345',
            $this->provider->calls[0]['recipient']
        );
    }

    public function test_request_body_cannot_override_authenticated_users_phone(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request',
                [
                    'phone' => '+33612345678',
                    'phone_country' => 'FR',
                ]
            )
            ->assertOk();

        $this->assertSame(
            '+22822212345',
            $this->provider->calls[0]['recipient']
        );

        $this->assertDatabaseMissing(
            'authentication_codes',
            [
                'user_id' => $this->user->id,
                'destination' => '+33612345678',
                'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
            ]
        );
    }

    public function test_repeating_initial_request_cannot_bypass_resend_cooldown(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertOk();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertStatus(429)
            ->assertExactJson([
                'message' => (
                    'Veuillez patienter avant de demander '
                    .'un nouveau code.'
                ),
            ]);

        $this->assertCount(
            1,
            $this->provider->calls
        );
    }

    public function test_resend_route_respects_cooldown(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertOk();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/resend'
            )
            ->assertStatus(429)
            ->assertExactJson([
                'message' => (
                    'Veuillez patienter avant de demander '
                    .'un nouveau code.'
                ),
            ]);

        $this->assertCount(
            1,
            $this->provider->calls
        );
    }

    public function test_resend_after_cooldown_sends_new_code(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertOk();

        $firstCode = AuthenticationCode::query()
            ->where('user_id', $this->user->id)
            ->latest('id')
            ->firstOrFail();

        $firstCode->forceFill([
            'created_at' => now()->subSeconds(61),
        ])->save();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/resend'
            )
            ->assertOk()
            ->assertExactJson([
                'message' => 'Nouveau code de vérification envoyé.',
            ]);

        $this->assertCount(
            2,
            $this->provider->calls
        );
    }

    public function test_valid_code_verifies_authenticated_users_phone(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertOk();

        $plainCode = $this->provider->lastCode();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/verify',
                [
                    'code' => $plainCode,
                ]
            )
            ->assertOk()
            ->assertExactJson([
                'message' => 'Numéro de téléphone vérifié.',
            ]);

        $this->assertNotNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_wrong_code_returns_generic_error_and_does_not_verify(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertOk();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/verify',
                [
                    'code' => '999999',
                ]
            )
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Code expiré ou invalide.',
            ]);

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_verify_rejects_non_numeric_code_shape(): void
    {
        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/verify',
                [
                    'code' => '12AB56',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'code',
            ]);
    }

    public function test_salon_header_cannot_override_authenticated_users_salon(): void
    {
        $otherSalon = Salon::query()->create([
            'name' => 'Other HTTP Salon',
            'slug' => 'other-http-salon',
            'domain' => null,
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->actingAsUser();

        $this->withHeader(
            'X-Salon-Slug',
            $otherSalon->slug
        )
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertOk()
            ->assertExactJson([
                'message' => 'Code de vérification envoyé.',
            ]);

        $this->assertCount(
            1,
            $this->provider->calls
        );

        $this->assertSame(
            '+22822212345',
            $this->provider->calls[0]['recipient']
        );

        $this->assertDatabaseHas(
            'authentication_codes',
            [
                'salon_id' => $this->salon->id,
                'user_id' => $this->user->id,
                'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                'purpose' => AuthenticationCode::PURPOSE_REGISTRATION,
            ]
        );
    }

    public function test_inactive_user_is_rejected_by_existing_activeuser_middleware(): void
    {
        $this->user->forceFill([
            'active' => false,
        ])->save();

        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertUnauthorized();

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_http_rate_limiter_blocks_sixth_verification_request(): void
    {
        $this->actingAsUser();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withSalon()
                ->postJson(
                    '/api/auth/phone-verification/verify',
                    [
                        'code' => 'invalid',
                    ]
                )
                ->assertUnprocessable();
        }

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/verify',
                [
                    'code' => 'invalid',
                ]
            )
            ->assertTooManyRequests();
    }

    public function test_provider_failure_does_not_leave_active_code(): void
    {
        $this->provider->failure = new RuntimeException(
            'Simulated WhatsApp HTTP route failure.'
        );

        $this->actingAsUser();

        $this->withSalon()
            ->postJson(
                '/api/auth/phone-verification/request'
            )
            ->assertStatus(503)
            ->assertExactJson([
                'message' => (
                    'Le code de vérification ne peut pas '
                    .'être envoyé pour le moment.'
                ),
            ]);

        $this->assertDatabaseMissing(
            'authentication_codes',
            [
                'user_id' => $this->user->id,
                'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                'purpose' => AuthenticationCode::PURPOSE_REGISTRATION,
                'consumed_at' => null,
            ]
        );
    }

    private function actingAsUser(): void
    {
        Sanctum::actingAs(
            $this->user,
            ['*']
        );
    }

    private function withSalon(): static
    {
        return $this->withHeader(
            'X-Salon-Slug',
            $this->salon->slug
        );
    }
}

final class HttpPhoneVerificationWhatsAppProvider implements WhatsAppProviderInterface
{
    /**
     * @var array<int, array{
     *     recipient: string,
     *     template_name: string,
     *     language: string,
     *     components: array<int, array<string, mixed>>
     * }>
     */
    public array $calls = [];

    public ?RuntimeException $failure = null;

    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components = []
    ): string {
        if ($this->failure) {
            throw $this->failure;
        }

        $this->calls[] = [
            'recipient' => $recipient,
            'template_name' => $templateName,
            'language' => $language,
            'components' => $components,
        ];

        return 'wamid.http-phone-verification-test';
    }

    public function lastCode(): string
    {
        $call = $this->calls[
            array_key_last($this->calls)
        ];

        return (string) (
            $call['components'][0]
                ['parameters'][0]
                ['text']
            ?? ''
        );
    }
}
