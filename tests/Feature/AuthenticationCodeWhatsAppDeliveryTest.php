<?php

namespace Tests\Feature;

use App\Contracts\Authentication\AuthenticationCodeDeliveryChannel;
use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\Channels\WhatsAppAuthenticationCodeChannel;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class AuthenticationCodeWhatsAppDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private User $user;

    private RecordingWhatsAppProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'WhatsApp OTP Salon',
            'slug' => 'whatsapp-otp-salon',
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'WhatsApp OTP User',
            'email' => 'whatsapp-otp@example.test',
            'phone' => '+22822212345',
            'password' => 'password-for-whatsapp-otp-tests',
            'role' => 'client',
            'active' => true,
        ]);

        $this->provider = new RecordingWhatsAppProvider();

        config()->set([
            'whatsapp.authentication.template_name' =>
                'authentication_code_copy_code_button',
            'whatsapp.authentication.language' => 'fr',
        ]);
    }

    public function test_channel_implements_delivery_contract(): void
    {
        $channel = $this->channel();

        $this->assertInstanceOf(
            AuthenticationCodeDeliveryChannel::class,
            $channel
        );

        $this->assertSame(
            AuthenticationCode::CHANNEL_WHATSAPP,
            $channel->channel()
        );
    }

    public function test_registration_code_is_sent_with_copy_code_template(): void
    {
        $this->channel()->deliver(
            $this->user,
            AuthenticationCode::PURPOSE_REGISTRATION,
            '+228 22 21 23 45',
            '123456'
        );

        $this->assertCount(
            1,
            $this->provider->calls
        );

        $call = $this->provider->calls[0];

        $this->assertSame(
            '+22822212345',
            $call['recipient']
        );

        $this->assertSame(
            'authentication_code_copy_code_button',
            $call['template_name']
        );

        $this->assertSame(
            'fr',
            $call['language']
        );

        $this->assertSame(
            $this->expectedComponents('123456'),
            $call['components']
        );
    }

    public function test_password_reset_purpose_is_supported(): void
    {
        $this->channel()->deliver(
            $this->user,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            '+33612345678',
            '654321'
        );

        $this->assertSame(
            '+33612345678',
            $this->provider->calls[0]['recipient']
        );

        $this->assertSame(
            $this->expectedComponents('654321'),
            $this->provider->calls[0]['components']
        );
    }

    public function test_phone_change_purpose_is_supported(): void
    {
        $this->channel()->deliver(
            $this->user,
            AuthenticationCode::PURPOSE_PHONE_CHANGE,
            '+2250701234567',
            '112233'
        );

        $this->assertSame(
            '+2250701234567',
            $this->provider->calls[0]['recipient']
        );

        $this->assertSame(
            $this->expectedComponents('112233'),
            $this->provider->calls[0]['components']
        );
    }

    public function test_email_change_purpose_is_rejected(): void
    {
        $this->expectException(
            DomainException::class
        );

        $this->expectExceptionMessage(
            'Unsupported WhatsApp authentication code purpose.'
        );

        $this->channel()->deliver(
            $this->user,
            AuthenticationCode::PURPOSE_EMAIL_CHANGE,
            '+22822212345',
            '123456'
        );
    }

    public function test_invalid_code_format_is_rejected_before_provider_call(): void
    {
        try {
            $this->channel()->deliver(
                $this->user,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '+22822212345',
                '12AB56'
            );

            $this->fail(
                'Invalid OTP format was accepted.'
            );
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Invalid authentication code format.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_invalid_destination_is_rejected_before_provider_call(): void
    {
        try {
            $this->channel()->deliver(
                $this->user,
                AuthenticationCode::PURPOSE_REGISTRATION,
                'not-a-phone',
                '123456'
            );

            $this->fail(
                'Invalid WhatsApp destination was accepted.'
            );
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Invalid phone destination.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_national_destination_without_region_is_rejected(): void
    {
        try {
            $this->channel()->deliver(
                $this->user,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '0612345678',
                '123456'
            );

            $this->fail(
                'National phone without region was accepted.'
            );
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Invalid phone destination.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_unpersisted_user_is_rejected_before_provider_call(): void
    {
        $user = new User([
            'name' => 'Transient WhatsApp User',
            'phone' => '+22822212345',
        ]);

        try {
            $this->channel()->deliver(
                $user,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '+22822212345',
                '123456'
            );

            $this->fail(
                'Unpersisted user was accepted.'
            );
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'WhatsApp authentication delivery requires a persisted salon user.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_missing_template_configuration_is_rejected(): void
    {
        config()->set(
            'whatsapp.authentication.template_name',
            null
        );

        try {
            $this->channel()->deliver(
                $this->user,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '+22822212345',
                '123456'
            );

            $this->fail(
                'Missing WhatsApp template was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'WhatsApp authentication template is not configured.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_missing_language_configuration_is_rejected(): void
    {
        config()->set(
            'whatsapp.authentication.language',
            null
        );

        try {
            $this->channel()->deliver(
                $this->user,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                '+22822212345',
                '123456'
            );

            $this->fail(
                'Missing WhatsApp template language was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'WhatsApp authentication template language is not configured.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            [],
            $this->provider->calls
        );
    }

    public function test_provider_failure_is_not_swallowed(): void
    {
        $this->provider->failure = new RuntimeException(
            'Provider delivery failure.'
        );

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'Provider delivery failure.'
        );

        $this->channel()->deliver(
            $this->user,
            AuthenticationCode::PURPOSE_PASSWORD_RESET,
            '+22822212345',
            '123456'
        );
    }

    private function channel(): WhatsAppAuthenticationCodeChannel
    {
        return new WhatsAppAuthenticationCodeChannel(
            $this->provider
        );
    }

    /**
     * Meta authentication templates with COPY_CODE receive the same OTP in
     * the body and in button index 0.
     *
     * @return array<int, array<string, mixed>>
     */
    private function expectedComponents(
        string $code
    ): array {
        return [
            [
                'type' => 'body',
                'parameters' => [
                    [
                        'type' => 'text',
                        'text' => $code,
                    ],
                ],
            ],
            [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => [
                    [
                        'type' => 'text',
                        'text' => $code,
                    ],
                ],
            ],
        ];
    }
}

final class RecordingWhatsAppProvider implements WhatsAppProviderInterface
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

        return 'wamid.authentication-code-test';
    }
}
