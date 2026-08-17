<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\PhoneIdentityVerificationService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PhoneIdentityVerificationServiceTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private User $user;

    private PhoneVerificationRecordingWhatsAppProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'Phone Verification Salon',
            'slug' => 'phone-verification-salon',
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Phone Verification User',
            'email' => 'phone-verification@example.test',
            'email_verified_at' => now(),
            'phone' => '+22822212345',
            'phone_verified_at' => null,
            'password' => 'password-for-phone-verification-tests',
            'role' => 'client',
            'active' => true,
        ]);

        $this->provider = new PhoneVerificationRecordingWhatsAppProvider();

        $this->app->instance(
            WhatsAppProviderInterface::class,
            $this->provider
        );

        config()->set([
            'whatsapp.authentication.template_name' =>
                'authentication_code_copy_code_button',
            'whatsapp.authentication.language' => 'fr',
            'account_verification.resend_cooldown_seconds' => 60,
            'account_verification.max_resends' => 5,
        ]);
    }

    public function test_issue_creates_and_delivers_registration_otp_for_current_phone(): void
    {
        $this->service()->issue(
            $this->user
        );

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
                'destination' => '+22822212345',
                'consumed_at' => null,
            ]
        );

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_resend_replaces_active_code_and_increments_counter(): void
    {
        $service = $this->service();

        $service->issue(
            $this->user
        );

        $first = AuthenticationCode::query()
            ->where('user_id', $this->user->id)
            ->latest('id')
            ->firstOrFail();

        $firstPlainCode = $this->provider->lastCode();

        $first->forceFill([
            'created_at' => now()->subSeconds(61),
        ])->save();

        $service->resend(
            $this->user
        );

        $first->refresh();

        $second = AuthenticationCode::query()
            ->where('user_id', $this->user->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull(
            $first->consumed_at
        );

        $this->assertNotSame(
            $first->id,
            $second->id
        );

        $this->assertSame(
            1,
            $second->resend_count
        );

        $this->assertNotSame(
            $firstPlainCode,
            $this->provider->lastCode()
        );
    }

    public function test_correct_code_marks_current_phone_verified(): void
    {
        $service = $this->service();

        $service->issue(
            $this->user
        );

        $plainCode = $this->provider->lastCode();

        $verified = $service->verify(
            $this->user,
            $plainCode
        );

        $this->assertTrue(
            $verified
        );

        $this->assertNotNull(
            $this->user->fresh()->phone_verified_at
        );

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

    public function test_successful_phone_verification_links_matching_existing_client(): void
    {
        $client = $this->client(
            (string) $this->user->phone_normalized
        );

        $service = $this->service();

        $service->issue(
            $this->user
        );

        $verified = $service->verify(
            $this->user,
            $this->provider->lastCode()
        );

        $this->assertTrue(
            $verified
        );

        $this->assertNotNull(
            $this->user->fresh()->phone_verified_at
        );

        $this->assertDatabaseHas(
            'clients',
            [
                'id' => $client->id,
                'salon_id' => $this->salon->id,
                'user_id' => $this->user->id,
                'phone_normalized' =>
                    $this->user->phone_normalized,
            ]
        );

        $this->assertSame(
            1,
            Client::query()
                ->where(
                    'user_id',
                    $this->user->id
                )
                ->count()
        );
    }

    public function test_wrong_code_does_not_verify_phone(): void
    {
        $service = $this->service();

        $service->issue(
            $this->user
        );

        $verified = $service->verify(
            $this->user,
            '999999'
        );

        $this->assertFalse(
            $verified
        );

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_wrong_code_never_links_matching_existing_client(): void
    {
        $client = $this->client(
            (string) $this->user->phone_normalized
        );

        $service = $this->service();

        $service->issue(
            $this->user
        );

        $verified = $service->verify(
            $this->user,
            '999999'
        );

        $this->assertFalse(
            $verified
        );

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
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
        $owner = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Historical Client Owner',
            'email' => 'service-link-owner@example.test',
            'email_verified_at' => now(),
            'phone' => '+22822212359',
            'phone_verified_at' => now(),
            'password' => 'password-for-phone-verification-tests',
            'role' => 'client',
            'active' => true,
        ]);

        $client = $this->client(
            (string) $this->user->phone_normalized,
            $owner
        );

        $service = $this->service();

        $service->issue(
            $this->user
        );

        $verified = $service->verify(
            $this->user,
            $this->provider->lastCode()
        );

        $this->assertTrue(
            $verified
        );

        $this->assertNotNull(
            $this->user->fresh()->phone_verified_at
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
                'user_id' => $this->user->id,
            ]
        );
    }

    public function test_phone_verification_without_matching_client_creates_nothing(): void
    {
        $before = Client::query()->count();

        $service = $this->service();

        $service->issue(
            $this->user
        );

        $verified = $service->verify(
            $this->user,
            $this->provider->lastCode()
        );

        $this->assertTrue(
            $verified
        );

        $this->assertNotNull(
            $this->user->fresh()->phone_verified_at
        );

        $this->assertSame(
            $before,
            Client::query()->count()
        );

        $this->assertFalse(
            Client::query()
                ->where(
                    'user_id',
                    $this->user->id
                )
                ->exists()
        );
    }

    public function test_expired_code_does_not_verify_phone(): void
    {
        $service = $this->service();

        $service->issue(
            $this->user
        );

        $plainCode = $this->provider->lastCode();

        AuthenticationCode::query()
            ->where('user_id', $this->user->id)
            ->latest('id')
            ->firstOrFail()
            ->forceFill([
                'expires_at' => now()->subMinute(),
            ])
            ->save();

        $verified = $service->verify(
            $this->user,
            $plainCode
        );

        $this->assertFalse(
            $verified
        );

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_delivery_failure_consumes_unsent_code_and_keeps_phone_unverified(): void
    {
        $this->provider->failure = new RuntimeException(
            'Simulated WhatsApp delivery failure.'
        );

        try {
            $this->service()->issue(
                $this->user
            );

            $this->fail(
                'WhatsApp delivery failure was swallowed.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Simulated WhatsApp delivery failure.',
                $exception->getMessage()
            );
        }

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );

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

    public function test_user_without_phone_cannot_issue_verification(): void
    {
        $user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Email Only User',
            'email' => 'email-only@example.test',
            'email_verified_at' => now(),
            'phone' => null,
            'password' => 'password-for-email-only-user',
            'role' => 'client',
            'active' => true,
        ]);

        $this->expectException(
            DomainException::class
        );

        $this->expectExceptionMessage(
            'Phone identity is not configured.'
        );

        $this->service()->issue(
            $user
        );
    }

    public function test_inactive_user_cannot_issue_verification(): void
    {
        $this->user->forceFill([
            'active' => false,
        ])->save();

        $this->expectException(
            DomainException::class
        );

        $this->expectExceptionMessage(
            'Inactive account cannot verify phone identity.'
        );

        $this->service()->issue(
            $this->user
        );
    }

    public function test_already_verified_phone_cannot_issue_new_registration_code(): void
    {
        $this->user->forceFill([
            'phone_verified_at' => now(),
        ])->save();

        $this->expectException(
            DomainException::class
        );

        $this->expectExceptionMessage(
            'Phone identity is already verified.'
        );

        $this->service()->issue(
            $this->user
        );
    }

    public function test_code_from_another_user_cannot_verify_phone(): void
    {
        $other = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'Other Phone User',
            'email' => 'other-phone@example.test',
            'email_verified_at' => now(),
            'phone' => '+22822212346',
            'phone_verified_at' => null,
            'password' => 'password-for-other-phone-user',
            'role' => 'client',
            'active' => true,
        ]);

        $service = $this->service();

        $service->issue(
            $other
        );

        $otherCode = $this->provider->lastCode();

        $verified = $service->verify(
            $this->user,
            $otherCode
        );

        $this->assertFalse(
            $verified
        );

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_code_cannot_cross_salon_boundary(): void
    {
        $otherSalon = Salon::query()->create([
            'name' => 'Other Phone Salon',
            'slug' => 'other-phone-salon',
            'is_default' => false,
            'is_active' => true,
        ]);

        $other = User::query()->create([
            'salon_id' => $otherSalon->id,
            'name' => 'Cross Salon User',
            'email' => 'cross-salon-phone@example.test',
            'email_verified_at' => now(),
            'phone' => '+22822212345',
            'phone_verified_at' => null,
            'password' => 'password-for-cross-salon-user',
            'role' => 'client',
            'active' => true,
        ]);

        $service = $this->service();

        $service->issue(
            $other
        );

        $otherCode = $this->provider->lastCode();

        $verified = $service->verify(
            $this->user,
            $otherCode
        );

        $this->assertFalse(
            $verified
        );

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_changing_phone_after_issue_prevents_old_code_from_verifying_new_phone(): void
    {
        $service = $this->service();

        $service->issue(
            $this->user
        );

        $oldCode = $this->provider->lastCode();

        $this->user->forceFill([
            'phone' => '+22822212346',
            'phone_normalized' => '+22822212346',
            'phone_verified_at' => null,
        ])->save();

        $verified = $service->verify(
            $this->user->fresh(),
            $oldCode
        );

        $this->assertFalse(
            $verified
        );

        $this->assertNull(
            $this->user->fresh()->phone_verified_at
        );
    }

    public function test_verification_does_not_revoke_existing_session(): void
    {
        $token = $this->user->createToken(
            'phone-verification-existing-session'
        );

        $service = $this->service();

        $service->issue(
            $this->user
        );

        $verified = $service->verify(
            $this->user,
            $this->provider->lastCode()
        );

        $this->assertTrue(
            $verified
        );

        $this->assertDatabaseHas(
            'personal_access_tokens',
            [
                'id' => $token->accessToken->id,
                'tokenable_id' => $this->user->id,
            ]
        );
    }

    private function client(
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
            'salon_id' => $this->salon->id,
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

    private function service(): PhoneIdentityVerificationService
    {
        return app(
            PhoneIdentityVerificationService::class
        );
    }
}

final class PhoneVerificationRecordingWhatsAppProvider implements WhatsAppProviderInterface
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

        return 'wamid.phone-verification-test';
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
