<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Client;
use App\Models\Salon;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PublicAccountRegistrationHttpTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;

    private Salon $sabEsthetic;

    private RegistrationWhatsAppProvider $whatsApp;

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

        $this->whatsApp = new RegistrationWhatsAppProvider();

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

    public function test_email_only_registration_creates_unverified_client_user_and_email_otp(): void
    {
        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Email Only',
                'email' => ' Email.Only@Example.Test ',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response
            ->assertCreated()
            ->assertExactJson([
                'message' => (
                    'Compte créé. Vérifiez votre identité '
                    .'pour continuer.'
                ),
                'verification_required' => [
                    'email',
                ],
            ]);

        $user = User::query()
            ->where('salon_id', $this->sabEsthetic->id)
            ->where(
                'email_normalized',
                'email.only@example.test'
            )
            ->firstOrFail();

        $this->assertNull($user->phone_normalized);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->phone_verified_at);
        $this->assertSame('client', $user->role);
        $this->assertTrue($user->active);
        $this->assertTrue(
            Hash::check(
                'password123',
                $user->password
            )
        );

        $this->assertDatabaseHas(
            'authentication_codes',
            [
                'salon_id' => $this->sabEsthetic->id,
                'user_id' => $user->id,
                'channel' => AuthenticationCode::CHANNEL_EMAIL,
                'purpose' => AuthenticationCode::PURPOSE_REGISTRATION,
                'destination' => 'email.only@example.test',
                'consumed_at' => null,
            ]
        );

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class
        );

        $this->assertSame([], $this->whatsApp->calls);
    }

    public function test_phone_only_registration_normalizes_national_phone_and_sends_whatsapp_otp(): void
    {
        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Phone Only',
                'phone' => '22 21 23 45',
                'phone_country' => 'TG',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response
            ->assertCreated()
            ->assertExactJson([
                'message' => (
                    'Compte créé. Vérifiez votre identité '
                    .'pour continuer.'
                ),
                'verification_required' => [
                    'whatsapp',
                ],
            ]);

        $user = User::query()
            ->where('salon_id', $this->sabEsthetic->id)
            ->where(
                'phone_normalized',
                '+22822212345'
            )
            ->firstOrFail();

        $this->assertNull($user->email_normalized);
        $this->assertNull($user->email_verified_at);
        $this->assertNull($user->phone_verified_at);
        $this->assertSame('client', $user->role);

        $this->assertDatabaseHas(
            'authentication_codes',
            [
                'salon_id' => $this->sabEsthetic->id,
                'user_id' => $user->id,
                'channel' => AuthenticationCode::CHANNEL_WHATSAPP,
                'purpose' => AuthenticationCode::PURPOSE_REGISTRATION,
                'destination' => '+22822212345',
                'consumed_at' => null,
            ]
        );

        $this->assertCount(
            1,
            $this->whatsApp->calls
        );

        $this->assertSame(
            '+22822212345',
            $this->whatsApp->calls[0]['recipient']
        );

        Notification::assertNothingSent();
    }

    public function test_email_and_phone_registration_issues_independent_codes(): void
    {
        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Dual Identity',
                'email' => 'dual@example.test',
                'phone' => '+33612345678',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response
            ->assertCreated()
            ->assertExactJson([
                'message' => (
                    'Compte créé. Vérifiez votre identité '
                    .'pour continuer.'
                ),
                'verification_required' => [
                    'email',
                    'whatsapp',
                ],
            ]);

        $user = User::query()
            ->where('salon_id', $this->sabEsthetic->id)
            ->where(
                'email_normalized',
                'dual@example.test'
            )
            ->firstOrFail();

        $codes = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->where(
                'purpose',
                AuthenticationCode::PURPOSE_REGISTRATION
            )
            ->whereNull('consumed_at')
            ->get();

        $this->assertCount(2, $codes);

        $this->assertSame(
            [
                AuthenticationCode::CHANNEL_EMAIL,
                AuthenticationCode::CHANNEL_WHATSAPP,
            ],
            $codes
                ->pluck('channel')
                ->sort()
                ->values()
                ->all()
        );

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class
        );

        $this->assertCount(
            1,
            $this->whatsApp->calls
        );
    }

    public function test_registration_requires_at_least_one_identity(): void
    {
        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'No Identity',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'identity',
            ]);

        $this->assertSame(
            0,
            User::query()->count()
        );
    }

    public function test_registration_requires_secure_confirmed_password(): void
    {
        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Weak Password',
                'email' => 'weak@example.test',
                'password' => 'short',
                'password_confirmation' => 'different',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'password',
            ]);

        $this->assertSame(
            0,
            User::query()->count()
        );
    }

    public function test_national_phone_requires_explicit_country(): void
    {
        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'No Phone Country',
                'phone' => '22 21 23 45',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone',
            ]);

        $this->assertSame(
            0,
            User::query()->count()
        );
    }

    public function test_unknown_phone_country_is_rejected(): void
    {
        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Bad Country',
                'phone' => '22 21 23 45',
                'phone_country' => 'ZZ',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone_country',
            ]);

        $this->assertSame(
            0,
            User::query()->count()
        );
    }

    public function test_duplicate_email_is_rejected_inside_same_salon(): void
    {
        $this->existingUser(
            $this->sabEsthetic,
            email: 'duplicate@example.test'
        );

        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Duplicate Email',
                'email' => ' DUPLICATE@example.test ',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
            ]);
    }

    public function test_same_email_is_allowed_in_another_salon(): void
    {
        $this->existingUser(
            $this->leMasculin,
            email: 'shared@example.test'
        );

        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Shared Email',
                'email' => 'shared@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        )->assertCreated();

        $this->assertDatabaseHas(
            'users',
            [
                'salon_id' => $this->sabEsthetic->id,
                'email_normalized' => 'shared@example.test',
            ]
        );
    }

    public function test_duplicate_phone_is_rejected_inside_same_salon(): void
    {
        $this->existingUser(
            $this->sabEsthetic,
            phone: '+22822212345'
        );

        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Duplicate Phone',
                'phone' => '+228 22 21 23 45',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'phone',
            ]);
    }

    public function test_same_phone_is_allowed_in_another_salon(): void
    {
        $this->existingUser(
            $this->leMasculin,
            phone: '+22822212345'
        );

        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Shared Phone',
                'phone' => '+22822212345',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        )->assertCreated();

        $this->assertDatabaseHas(
            'users',
            [
                'salon_id' => $this->sabEsthetic->id,
                'phone_normalized' => '+22822212345',
            ]
        );
    }

    public function test_registration_ignores_role_active_and_salon_injection(): void
    {
        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Injection Attempt',
                'email' => 'injection@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'admin',
                'active' => false,
                'salon_id' => $this->leMasculin->id,
            ]
        )->assertCreated();

        $user = User::query()
            ->where(
                'email_normalized',
                'injection@example.test'
            )
            ->firstOrFail();

        $this->assertSame(
            $this->sabEsthetic->id,
            $user->salon_id
        );

        $this->assertSame(
            'client',
            $user->role
        );

        $this->assertTrue(
            $user->active
        );
    }

    public function test_registration_returns_no_token_and_creates_no_client_before_verification(): void
    {
        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'No Premature Link',
                'email' => 'no-link@example.test',
                'phone' => '+33612345678',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response
            ->assertCreated()
            ->assertJsonMissing([
                'token',
                'user',
            ]);

        $user = User::query()
            ->where(
                'email_normalized',
                'no-link@example.test'
            )
            ->firstOrFail();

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

    public function test_registration_is_rate_limited(): void
    {
        $payload = [
            'name' => 'Rate Limit',
            'email' => 'rate-limit@example.test',
        ];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->register(
                $this->sabEsthetic,
                $payload
            )->assertUnprocessable();
        }

        $this->register(
            $this->sabEsthetic,
            $payload
        )->assertTooManyRequests();
    }

    private function register(
        Salon $salon,
        array $payload
    ) {
        return $this
            ->withHeader(
                'X-Salon-Slug',
                $salon->slug
            )
            ->postJson(
                '/api/auth/register',
                $payload
            );
    }

    private function existingUser(
        Salon $salon,
        ?string $email = null,
        ?string $phone = null
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Existing User',
            'email' => $email,
            'phone' => $phone,
            'email_verified_at' => $email
                ? now()
                : null,
            'phone_verified_at' => $phone
                ? now()
                : null,
            'password' => Hash::make(
                'existing-password'
            ),
            'role' => 'client',
            'active' => true,
        ]);
    }
}

final class RegistrationWhatsAppProvider implements WhatsAppProviderInterface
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

        return 'wamid.registration-http-test';
    }
}
