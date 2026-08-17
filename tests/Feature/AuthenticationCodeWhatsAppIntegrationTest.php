<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\Salon;
use App\Models\User;
use App\Services\Authentication\AuthenticationCodeDeliveryService;
use App\Services\Notifications\WhatsApp\MetaWhatsAppProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class AuthenticationCodeWhatsAppIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Salon $salon;

    private User $user;

    private IntegrationRecordingWhatsAppProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->salon = Salon::query()->create([
            'name' => 'WhatsApp Integration Salon',
            'slug' => 'whatsapp-integration-salon',
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->user = User::query()->create([
            'salon_id' => $this->salon->id,
            'name' => 'WhatsApp Integration User',
            'email' => 'whatsapp-integration@example.test',
            'phone' => '+22822212345',
            'password' => 'password-for-whatsapp-integration-tests',
            'role' => 'client',
            'active' => true,
        ]);

        $this->provider = new IntegrationRecordingWhatsAppProvider();

        config()->set([
            'whatsapp.provider' => 'meta',
            'whatsapp.authentication.template_name' =>
                'authentication_code_copy_code_button',
            'whatsapp.authentication.language' => 'fr',
        ]);
    }

    public function test_delivery_service_delegates_whatsapp_to_configured_channel(): void
    {
        $this->app->instance(
            WhatsAppProviderInterface::class,
            $this->provider
        );

        app(AuthenticationCodeDeliveryService::class)
            ->deliver(
                $this->user,
                AuthenticationCode::CHANNEL_WHATSAPP,
                AuthenticationCode::PURPOSE_REGISTRATION,
                '+228 22 21 23 45',
                '123456'
            );

        $this->assertCount(
            1,
            $this->provider->calls
        );

        $this->assertSame(
            '+22822212345',
            $this->provider->calls[0]['recipient']
        );

        $this->assertSame(
            'authentication_code_copy_code_button',
            $this->provider->calls[0]['template_name']
        );

        $this->assertSame(
            'fr',
            $this->provider->calls[0]['language']
        );
    }

    public function test_delivery_service_propagates_whatsapp_provider_failure(): void
    {
        $this->provider->failure = new RuntimeException(
            'Simulated WhatsApp provider failure.'
        );

        $this->app->instance(
            WhatsAppProviderInterface::class,
            $this->provider
        );

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'Simulated WhatsApp provider failure.'
        );

        app(AuthenticationCodeDeliveryService::class)
            ->deliver(
                $this->user,
                AuthenticationCode::CHANNEL_WHATSAPP,
                AuthenticationCode::PURPOSE_PASSWORD_RESET,
                '+22822212345',
                '654321'
            );
    }

    public function test_whatsapp_provider_contract_resolves_to_meta_provider_when_selected(): void
    {
        config()->set(
            'whatsapp.provider',
            'meta'
        );

        $provider = app(
            WhatsAppProviderInterface::class
        );

        $this->assertInstanceOf(
            MetaWhatsAppProvider::class,
            $provider
        );
    }

    public function test_unsupported_whatsapp_provider_configuration_is_rejected(): void
    {
        config()->set(
            'whatsapp.provider',
            'unsupported-provider'
        );

        $this->app->forgetInstance(
            WhatsAppProviderInterface::class
        );

        $this->expectException(
            LogicException::class
        );

        $this->expectExceptionMessage(
            'Unsupported WhatsApp provider.'
        );

        app(
            WhatsAppProviderInterface::class
        );
    }

    public function test_authentication_template_configuration_is_exposed_by_config(): void
    {
        $this->assertSame(
            'authentication_code_copy_code_button',
            config(
                'whatsapp.authentication.template_name'
            )
        );

        $this->assertSame(
            'fr',
            config(
                'whatsapp.authentication.language'
            )
        );
    }
}

final class IntegrationRecordingWhatsAppProvider implements WhatsAppProviderInterface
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

        return 'wamid.integration-test';
    }
}
