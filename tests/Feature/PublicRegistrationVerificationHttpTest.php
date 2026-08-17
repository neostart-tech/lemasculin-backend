<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use App\Services\Authentication\AuthenticationCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class PublicRegistrationVerificationHttpTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;

    private Salon $sabEsthetic;

    private AuthenticationCodeService $codes;

    private RegistrationVerificationWhatsAppProvider $whatsApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()->updateOrCreate(
            [
                'slug' => 'le-masculin',
            ],
            [
                'name' => 'Le Masculin',
                'domain' => null,
                'is_default' => true,
                'is_active' => true,
            ]
        );

        $this->sabEsthetic = Salon::query()->updateOrCreate(
            [
                'slug' => 'sab-esthetic',
            ],
            [
                'name' => 'Sab Esthetic',
                'domain' => null,
                'is_default' => false,
                'is_active' => true,
            ]
        );

        $this->codes = $this->app->make(
            AuthenticationCodeService::class
        );

        $this->whatsApp =
            new RegistrationVerificationWhatsAppProvider();

        $this->app->instance(
            WhatsAppProviderInterface::class,
            $this->whatsApp
        );

        Notification::fake();

        config()->set([
            'salons.default_slug' => 'le-masculin',
            'salons.header' => 'X-Salon-Slug',
            'whatsapp.authentication.template_name' =>
                'authentication_code_copy_code_button',
            'whatsapp.authentication.language' => 'fr',
        ]);
    }

    public function test_email_code_verifies_only_email_identity(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'verify-email@example.test',
            phone: '+22822212345'
        );

        $code = $this->issueEmail($user);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => ' Verify-Email@Example.Test ',
                'code' => $code,
            ]
        )
            ->assertOk()
            ->assertExactJson([
                'message' => 'Identité vérifiée.',
            ]);

        $user->refresh();

        $this->assertNotNull(
            $user->email_verified_at
        );

        $this->assertNull(
            $user->phone_verified_at
        );
    }

    public function test_phone_code_verifies_only_phone_identity_with_country_normalization(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'phone-owner@example.test',
            phone: '+22822212345'
        );

        $code = $this->issuePhone($user);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '22 21 23 45',
                'phone_country' => 'TG',
                'code' => $code,
            ]
        )
            ->assertOk()
            ->assertExactJson([
                'message' => 'Identité vérifiée.',
            ]);

        $user->refresh();

        $this->assertNull(
            $user->email_verified_at
        );

        $this->assertNotNull(
            $user->phone_verified_at
        );
    }

    public function test_phone_verification_links_matching_existing_client(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'phone-link-owner@example.test',
            phone: '+22822212346'
        );

        $client = $this->client(
            $this->sabEsthetic,
            '+22822212346'
        );

        $code = $this->issuePhone(
            $user
        );

        $response = $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '+22822212346',
                'code' => $code,
            ]
        );

        $response
            ->assertOk()
            ->assertExactJson([
                'message' => 'Identité vérifiée.',
            ])
            ->assertJsonMissing([
                'token',
                'user',
                'client',
            ]);

        $this->assertNotNull(
            $user->fresh()->phone_verified_at
        );

        $this->assertDatabaseHas(
            'clients',
            [
                'id' => $client->id,
                'salon_id' => $this->sabEsthetic->id,
                'user_id' => $user->id,
                'phone_normalized' => '+22822212346',
            ]
        );

        $this->assertSame(
            1,
            Client::query()
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_wrong_phone_code_never_links_matching_client(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'wrong-link-code@example.test',
            phone: '+22822212347'
        );

        $client = $this->client(
            $this->sabEsthetic,
            '+22822212347'
        );

        $this->issuePhone(
            $user
        );

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '+22822212347',
                'code' => '999999',
            ]
        )->assertBadRequest();

        $this->assertNull(
            $user->fresh()->phone_verified_at
        );

        $this->assertDatabaseHas(
            'clients',
            [
                'id' => $client->id,
                'user_id' => null,
            ]
        );
    }

    public function test_phone_verification_never_transfers_client_owned_by_other_user(): void
    {
        $owner = $this->user(
            $this->sabEsthetic,
            email: 'public-link-owner@example.test',
            phone: '+22822212358'
        );

        $requester = $this->user(
            $this->sabEsthetic,
            email: 'public-link-requester@example.test',
            phone: '+22822212348'
        );

        $client = $this->client(
            $this->sabEsthetic,
            '+22822212348',
            $owner
        );

        $code = $this->issuePhone(
            $requester
        );

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '+22822212348',
                'code' => $code,
            ]
        )->assertOk();

        $this->assertNotNull(
            $requester->fresh()->phone_verified_at
        );

        $this->assertDatabaseHas(
            'clients',
            [
                'id' => $client->id,
                'user_id' => $owner->id,
            ]
        );

        $this->assertDatabaseMissing(
            'clients',
            [
                'id' => $client->id,
                'user_id' => $requester->id,
            ]
        );
    }

    public function test_phone_verification_without_matching_client_creates_nothing(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'public-no-client@example.test',
            phone: '+22822212349'
        );

        $before = Client::query()->count();

        $code = $this->issuePhone(
            $user
        );

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '+22822212349',
                'code' => $code,
            ]
        )->assertOk();

        $this->assertNotNull(
            $user->fresh()->phone_verified_at
        );

        $this->assertSame(
            $before,
            Client::query()->count()
        );

        $this->assertFalse(
            Client::query()
                ->where('user_id', $user->id)
                ->exists()
        );
    }

    public function test_dual_identity_verification_is_independent(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'dual-verify@example.test',
            phone: '+33612345678'
        );

        $emailCode = $this->issueEmail($user);
        $phoneCode = $this->issuePhone($user);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'dual-verify@example.test',
                'code' => $emailCode,
            ]
        )->assertOk();

        $user->refresh();

        $this->assertNotNull(
            $user->email_verified_at
        );

        $this->assertNull(
            $user->phone_verified_at
        );

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '+33612345678',
                'code' => $phoneCode,
            ]
        )->assertOk();

        $user->refresh();

        $this->assertNotNull(
            $user->email_verified_at
        );

        $this->assertNotNull(
            $user->phone_verified_at
        );
    }

    public function test_wrong_code_returns_generic_error_without_verifying(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'wrong-code@example.test'
        );

        $this->issueEmail($user);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'wrong-code@example.test',
                'code' => '000000',
            ]
        )
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Code expiré ou invalide.',
            ]);

        $this->assertNull(
            $user->fresh()->email_verified_at
        );
    }

    public function test_unknown_identity_uses_same_generic_invalid_code_response(): void
    {
        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'unknown@example.test',
                'code' => '123456',
            ]
        )
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Code expiré ou invalide.',
            ]);
    }

    public function test_registration_code_cannot_cross_salon_boundary(): void
    {
        $user = $this->user(
            $this->leMasculin,
            email: 'cross-salon@example.test'
        );

        $code = $this->issueEmail($user);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'cross-salon@example.test',
                'code' => $code,
            ]
        )
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Code expiré ou invalide.',
            ]);

        $this->assertNull(
            $user->fresh()->email_verified_at
        );
    }

    public function test_email_code_cannot_verify_whatsapp_channel(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'channel@example.test',
            phone: '+22822212345'
        );

        $emailCode = $this->issueEmail($user);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '+22822212345',
                'code' => $emailCode,
            ]
        )
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Code expiré ou invalide.',
            ]);

        $this->assertNull(
            $user->fresh()->phone_verified_at
        );
    }

    public function test_verify_rejects_non_numeric_code_shape(): void
    {
        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'shape@example.test',
                'code' => 'ABC123',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'code',
            ]);
    }

    public function test_phone_verification_rejects_invalid_country(): void
    {
        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '22 21 23 45',
                'phone_country' => 'ZZ',
                'code' => '123456',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone_country',
            ]);
    }

    public function test_successful_verification_returns_no_token_user_or_client_link(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'no-token@example.test'
        );

        $code = $this->issueEmail($user);

        $response = $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'no-token@example.test',
                'code' => $code,
            ]
        );

        $response
            ->assertOk()
            ->assertJsonMissing([
                'token',
                'user',
                'client',
            ]);

        $this->assertSame(
            0,
            $user->tokens()->count()
        );

        $this->assertFalse(
            Client::query()
                ->where('user_id', $user->id)
                ->exists()
        );
    }

    public function test_email_resend_replaces_code_and_delivers_new_one(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'resend-email@example.test'
        );

        $this->issueEmail($user);

        $this->ageLatestCode($user);

        $oldCodeId = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'channel',
                AuthenticationCode::CHANNEL_EMAIL
            )
            ->latest('id')
            ->value('id');

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'resend-email@example.test',
            ]
        )
            ->assertOk()
            ->assertExactJson([
                'message' => (
                    'Un nouveau code de vérification '
                    .'a été envoyé.'
                ),
            ]);

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class
        );

        $latest = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'channel',
                AuthenticationCode::CHANNEL_EMAIL
            )
            ->latest('id')
            ->firstOrFail();

        $this->assertNotSame(
            (int) $oldCodeId,
            (int) $latest->id
        );

        $this->assertNull(
            $latest->consumed_at
        );
    }

    public function test_whatsapp_resend_normalizes_phone_and_delivers(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            phone: '+22822212345'
        );

        $this->issuePhone($user);

        $this->ageLatestCode($user);

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '22 21 23 45',
                'phone_country' => 'TG',
            ]
        )
            ->assertOk()
            ->assertExactJson([
                'message' => (
                    'Un nouveau code de vérification '
                    .'a été envoyé.'
                ),
            ]);

        $this->assertCount(
            1,
            $this->whatsApp->calls
        );

        $this->assertSame(
            '+22822212345',
            $this->whatsApp->calls[0]['recipient']
        );
    }

    public function test_unknown_resend_uses_generic_success_without_delivery(): void
    {
        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'unknown-resend@example.test',
            ]
        )
            ->assertOk()
            ->assertExactJson([
                'message' => (
                    'Un nouveau code de vérification '
                    .'a été envoyé.'
                ),
            ]);

        Notification::assertNothingSent();

        $this->assertSame(
            0,
            AuthenticationCode::query()->count()
        );
    }

    public function test_already_verified_identity_resend_is_generic_without_delivery(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'already@example.test'
        );

        $user->forceFill([
            'email_verified_at' => now(),
        ])->save();

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'already@example.test',
            ]
        )
            ->assertOk()
            ->assertExactJson([
                'message' => (
                    'Un nouveau code de vérification '
                    .'a été envoyé.'
                ),
            ]);

        Notification::assertNothingSent();

        $this->assertSame(
            0,
            AuthenticationCode::query()->count()
        );
    }

    public function test_resend_respects_authentication_code_cooldown(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'cooldown@example.test'
        );

        $this->issueEmail($user);

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'cooldown@example.test',
            ]
        )
            ->assertTooManyRequests()
            ->assertExactJson([
                'message' => (
                    'Veuillez patienter avant de demander '
                    .'un nouveau code.'
                ),
            ]);
    }

    public function test_resend_provider_failure_invalidates_new_code(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            phone: '+22822212345'
        );

        $this->issuePhone($user);

        $this->ageLatestCode($user);

        $this->whatsApp->fail = true;

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'whatsapp',
                'phone' => '+22822212345',
            ]
        )
            ->assertStatus(503)
            ->assertExactJson([
                'message' => (
                    'Le code de vérification ne peut pas '
                    .'être envoyé pour le moment.'
                ),
            ])
            ->assertDontSee(
                'simulated verification provider error'
            );

        $activeCount = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'channel',
                AuthenticationCode::CHANNEL_WHATSAPP
            )
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_REGISTRATION
            )
            ->whereNull('consumed_at')
            ->count();

        $this->assertSame(
            0,
            $activeCount
        );
    }

    public function test_http_rate_limiter_blocks_sixth_verification_request(): void
    {
        $payload = [
            'channel' => 'email',
            'email' => 'rate-verify@example.test',
            'code' => 'not-numeric',
        ];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->verify(
                $this->sabEsthetic,
                $payload
            )->assertUnprocessable();
        }

        $this->verify(
            $this->sabEsthetic,
            $payload
        )->assertTooManyRequests();
    }

    private function verify(
        Salon $salon,
        array $payload
    ) {
        return $this
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->postJson(
                '/api/auth/registration-verification/verify',
                $payload
            );
    }

    private function resend(
        Salon $salon,
        array $payload
    ) {
        return $this
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->postJson(
                '/api/auth/registration-verification/resend',
                $payload
            );
    }

    private function user(
        Salon $salon,
        ?string $email = null,
        ?string $phone = null
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Registration Verification',
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make(
                'password123'
            ),
            'role' => 'client',
            'active' => true,
        ]);
    }

    private function client(
        Salon $salon,
        string $phone,
        ?User $user = null
    ): Client {
        $category = ClientCategory::query()->firstOrCreate(
            [
                'name' => 'Standard',
            ],
            [
                'description' => 'Clients réguliers',
                'discount_percentage' => 0,
                'color' => '#9a6642',
            ]
        );

        return Client::query()->create([
            'salon_id' => $salon->id,
            'user_id' => $user?->id,
            'first_name' => 'Existing',
            'last_name' => 'Client',
            'email' => null,
            'email_normalized' => null,
            'phone' => $phone,
            'phone_normalized' => $phone,
            'client_category_id' => $category->id,
            'loyalty_points' => 0,
        ]);
    }

    private function issueEmail(
        User $user
    ): string {
        return $this->codes->issue(
            $user,
            AuthenticationCode::CHANNEL_EMAIL,
            AuthenticationCode::PURPOSE_REGISTRATION,
            (string) $user->email_normalized
        );
    }

    private function issuePhone(
        User $user
    ): string {
        return $this->codes->issue(
            $user,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_REGISTRATION,
            (string) $user->phone_normalized
        );
    }

    private function ageLatestCode(
        User $user
    ): void {
        $code = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->firstOrFail();

        $code->forceFill([
            'created_at' => now()->subMinutes(2),
            'updated_at' => now()->subMinutes(2),
        ])->save();
    }
}

final class RegistrationVerificationWhatsAppProvider implements WhatsAppProviderInterface
{
    public bool $fail = false;

    /**
     * @var array<int, array{
     *     recipient: string,
     *     template_name: string,
     *     language: string,
     *     components: array<int, array<string, mixed>>
     * }>
     */
    public array $calls = [];

    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components = []
    ): string {
        $this->calls[] = [
            'recipient' => $recipient,
            'template_name' => $templateName,
            'language' => $language,
            'components' => $components,
        ];

        if ($this->fail) {
            throw new RuntimeException(
                'simulated verification provider error'
            );
        }

        return 'wamid.registration-verification-test';
    }
}
