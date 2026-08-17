<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Client;
use App\Models\Salon;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use App\Services\Authentication\Channels\EmailAuthenticationCodeChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class PublicAccountRegistrationAdversarialSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;

    private Salon $sabEsthetic;

    private AdversarialRegistrationWhatsAppProvider $whatsApp;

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

        $this->whatsApp =
            new AdversarialRegistrationWhatsAppProvider();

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

    public function test_email_delivery_failure_removes_account_and_registration_codes(): void
    {
        $this->mock(
            EmailAuthenticationCodeChannel::class,
            function ($mock): void {
                $mock->shouldReceive('deliver')
                    ->once()
                    ->andThrow(
                        new RuntimeException(
                            'simulated secret email provider error'
                        )
                    );
            }
        );

        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Email Failure',
                'email' => 'email-failure@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response
            ->assertStatus(503)
            ->assertExactJson([
                'message' => (
                    'Le compte ne peut pas être créé '
                    .'pour le moment.'
                ),
            ])
            ->assertDontSee(
                'simulated secret email provider error'
            );

        $this->assertDatabaseMissing(
            'users',
            [
                'email_normalized' =>
                    'email-failure@example.test',
            ]
        );

        $this->assertSame(
            0,
            AuthenticationCode::query()->count()
        );

        $this->assertSame(
            0,
            Client::query()->count()
        );
    }

    public function test_whatsapp_delivery_failure_removes_phone_only_account_and_codes(): void
    {
        $this->whatsApp->fail = true;

        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'WhatsApp Failure',
                'phone' => '+22822212345',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response
            ->assertStatus(503)
            ->assertExactJson([
                'message' => (
                    'Le compte ne peut pas être créé '
                    .'pour le moment.'
                ),
            ])
            ->assertDontSee(
                'simulated secret whatsapp provider error'
            );

        $this->assertDatabaseMissing(
            'users',
            [
                'phone_normalized' => '+22822212345',
            ]
        );

        $this->assertSame(
            0,
            AuthenticationCode::query()->count()
        );

        $this->assertCount(
            1,
            $this->whatsApp->calls
        );
    }

    public function test_second_channel_failure_invalidates_already_delivered_first_channel_code(): void
    {
        $this->whatsApp->fail = true;

        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Partial Delivery',
                'email' => 'partial@example.test',
                'phone' => '+22822212345',
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response->assertStatus(503);

        Notification::assertSentOnDemand(
            AuthenticationCodeEmailNotification::class
        );

        $this->assertDatabaseMissing(
            'users',
            [
                'email_normalized' =>
                    'partial@example.test',
            ]
        );

        $this->assertSame(
            0,
            AuthenticationCode::query()->count()
        );

        $this->assertCount(
            1,
            $this->whatsApp->calls
        );
    }

    public function test_failed_registration_can_be_retried_after_provider_recovers(): void
    {
        $this->whatsApp->fail = true;

        $payload = [
            'name' => 'Retry Registration',
            'phone' => '+22822212345',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];

        $this->register(
            $this->sabEsthetic,
            $payload
        )->assertStatus(503);

        $this->assertDatabaseMissing(
            'users',
            [
                'phone_normalized' => '+22822212345',
            ]
        );

        $this->whatsApp->fail = false;

        $this->register(
            $this->sabEsthetic,
            $payload
        )->assertCreated();

        $this->assertDatabaseHas(
            'users',
            [
                'salon_id' => $this->sabEsthetic->id,
                'phone_normalized' => '+22822212345',
                'role' => 'client',
                'active' => true,
            ]
        );
    }

    public function test_registration_rate_limit_canonicalizes_email_case_and_whitespace(): void
    {
        $emails = [
            ' Rate-Limit@Example.Test ',
            'rate-limit@example.test',
            'RATE-LIMIT@EXAMPLE.TEST',
            ' rate-limit@example.test',
            'rate-limit@example.test ',
        ];

        foreach ($emails as $email) {
            $this->register(
                $this->sabEsthetic,
                [
                    'name' => 'Rate Email',
                    'email' => $email,
                ]
            )->assertUnprocessable();
        }

        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Rate Email',
                'email' => 'rate-limit@example.test',
            ]
        )->assertTooManyRequests();
    }

    public function test_registration_rate_limit_canonicalizes_phone_formatting(): void
    {
        $phones = [
            [
                'phone' => '+22822212345',
            ],
            [
                'phone' => '+228 22 21 23 45',
            ],
            [
                'phone' => '00228 22 21 23 45',
            ],
            [
                'phone' => '22 21 23 45',
                'phone_country' => 'TG',
            ],
            [
                'phone' => '22-21-23-45',
                'phone_country' => 'tg',
            ],
        ];

        foreach ($phones as $identity) {
            $this->register(
                $this->sabEsthetic,
                [
                    'name' => 'Rate Phone',
                    ...$identity,
                ]
            )->assertUnprocessable();
        }

        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Rate Phone',
                'phone' => '+22822212345',
            ]
        )->assertTooManyRequests();
    }

    public function test_registration_rate_limit_cannot_be_bypassed_by_changing_identity(): void
    {
        foreach (range(1, 5) as $index) {
            $this->register(
                $this->sabEsthetic,
                [
                    'name' => 'Rate Rotation',
                    'email' => (
                        'rotation-'
                        .$index
                        .'@example.test'
                    ),
                ]
            )->assertUnprocessable();
        }

        $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Rate Rotation',
                'email' => 'rotation-6@example.test',
            ]
        )->assertTooManyRequests();
    }

    public function test_registration_rate_limit_is_isolated_by_salon(): void
    {
        $payload = [
            'name' => 'Salon Rate',
            'email' => 'salon-rate@example.test',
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

        $this->register(
            $this->leMasculin,
            $payload
        )->assertUnprocessable();
    }

    public function test_malformed_non_scalar_identity_input_never_breaks_rate_limiter(): void
    {
        $response = $this->register(
            $this->sabEsthetic,
            [
                'name' => 'Malformed Identity',
                'email' => [
                    'nested@example.test',
                ],
                'phone' => [
                    '+22822212345',
                ],
                'phone_country' => [
                    'TG',
                ],
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ]
        );

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
                'phone',
                'phone_country',
            ]);

        $this->assertSame(
            0,
            User::query()->count()
        );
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
}

final class AdversarialRegistrationWhatsAppProvider implements WhatsAppProviderInterface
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
                'simulated secret whatsapp provider error'
            );
        }

        return 'wamid.registration-adversarial-test';
    }
}
