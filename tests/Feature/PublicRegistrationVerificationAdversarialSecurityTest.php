<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use App\Services\Authentication\AuthenticationCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PublicRegistrationVerificationAdversarialSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Salon $leMasculin;

    private Salon $sabEsthetic;

    private AuthenticationCodeService $codes;

    private PublicVerificationAdversarialWhatsAppProvider $whatsApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leMasculin = Salon::query()->updateOrCreate(
            ['slug' => 'le-masculin'],
            [
                'name' => 'Le Masculin',
                'domain' => null,
                'is_default' => true,
                'is_active' => true,
            ]
        );

        $this->sabEsthetic = Salon::query()->updateOrCreate(
            ['slug' => 'sab-esthetic'],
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
            new PublicVerificationAdversarialWhatsAppProvider();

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

    public function test_registration_code_is_single_use(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'single-use@example.test'
        );

        $code = $this->issueEmail($user);

        $payload = [
            'channel' => 'email',
            'email' => 'single-use@example.test',
            'code' => $code,
        ];

        $this->verify(
            $this->sabEsthetic,
            $payload
        )->assertOk();

        $this->verify(
            $this->sabEsthetic,
            $payload
        )
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Code expiré ou invalide.',
            ]);
    }

    public function test_expired_registration_code_is_rejected_and_consumed(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'expired@example.test'
        );

        $code = $this->issueEmail($user);

        $authenticationCode = AuthenticationCode::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->firstOrFail();

        $authenticationCode->forceFill([
            'expires_at' => now()->subMinute(),
        ])->save();

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'expired@example.test',
                'code' => $code,
            ]
        )
            ->assertStatus(400)
            ->assertExactJson([
                'message' => 'Code expiré ou invalide.',
            ]);

        $this->assertNotNull(
            $authenticationCode
                ->fresh()
                ->consumed_at
        );

        $this->assertNull(
            $user->fresh()->email_verified_at
        );
    }

    public function test_attempt_limit_cannot_be_bypassed_with_correct_code_after_lockout(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'attempt-limit@example.test'
        );

        $code = $this->issueEmail($user);

        foreach (range(1, 5) as $attempt) {
            $this->verify(
                $this->sabEsthetic,
                [
                    'channel' => 'email',
                    'email' => 'attempt-limit@example.test',
                    'code' => '000000',
                ]
            )->assertStatus(400);
        }

        /*
         * Use a different source IP so this assertion exercises the OTP
         * attempt limit rather than the HTTP rate limiter.
         */
        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.52',
        ]);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'attempt-limit@example.test',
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

    public function test_public_verification_does_not_operate_on_staff_identity(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'staff-public@example.test',
            role: 'staff'
        );

        $code = $this->issueEmail($user);

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'staff-public@example.test',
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

    public function test_public_resend_does_not_send_for_staff_identity(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'staff-resend@example.test',
            role: 'staff'
        );

        $this->issueEmail($user);

        $this->ageLatestCode($user);

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'staff-resend@example.test',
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
            1,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_changing_email_after_issue_prevents_old_code_from_verifying_replacement(): void
    {
        $user = $this->user(
            $this->sabEsthetic,
            email: 'before-change@example.test'
        );

        $code = $this->issueEmail($user);

        $user->email = 'after-change@example.test';
        $user->forceFill([
            'email_verified_at' => null,
        ]);
        $user->save();

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'after-change@example.test',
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

    public function test_cross_salon_resend_is_generic_and_sends_nothing(): void
    {
        $user = $this->user(
            $this->leMasculin,
            email: 'cross-resend@example.test'
        );

        $this->issueEmail($user);
        $this->ageLatestCode($user);

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'cross-resend@example.test',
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
            1,
            AuthenticationCode::query()
                ->where('user_id', $user->id)
                ->count()
        );
    }

    public function test_malformed_non_scalar_identity_input_returns_validation_error(): void
    {
        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => [
                    'nested@example.test',
                ],
                'phone' => [
                    '+22822212345',
                ],
                'phone_country' => [
                    'TG',
                ],
                'code' => [
                    '123456',
                ],
            ]
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'email',
                'phone',
                'phone_country',
                'code',
            ]);
    }

    public function test_verify_rate_limit_cannot_be_bypassed_by_rotating_identity(): void
    {
        foreach (range(1, 5) as $index) {
            $this->verify(
                $this->sabEsthetic,
                [
                    'channel' => 'email',
                    'email' => (
                        'rotation-verify-'
                        .$index
                        .'@example.test'
                    ),
                    'code' => 'ABC123',
                ]
            )->assertUnprocessable();
        }

        $this->verify(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'rotation-verify-6@example.test',
                'code' => 'ABC123',
            ]
        )->assertTooManyRequests();
    }

    public function test_verify_and_resend_have_independent_http_rate_limit_budgets(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->verify(
                $this->sabEsthetic,
                [
                    'channel' => 'email',
                    'email' => 'independent-budget@example.test',
                    'code' => 'ABC123',
                ]
            )->assertUnprocessable();
        }

        $this->resend(
            $this->sabEsthetic,
            [
                'channel' => 'email',
                'email' => 'unknown-budget@example.test',
            ]
        )
            ->assertOk()
            ->assertExactJson([
                'message' => (
                    'Un nouveau code de vérification '
                    .'a été envoyé.'
                ),
            ]);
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
        ?string $phone = null,
        string $role = 'client'
    ): User {
        return User::query()->create([
            'salon_id' => $salon->id,
            'name' => 'Verification Adversarial',
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make(
                'password123'
            ),
            'role' => $role,
            'active' => true,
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

final class PublicVerificationAdversarialWhatsAppProvider implements WhatsAppProviderInterface
{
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

        return 'wamid.public-verification-adversarial';
    }
}
