<?php

namespace Tests\Feature;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Services\Notifications\WhatsApp\MetaWhatsAppProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MetaWhatsAppProviderContractTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'whatsapp.provider' => 'meta',
            'whatsapp.api_url' => 'https://graph.facebook.com',
            'whatsapp.graph_version' => 'v99.0',
            'whatsapp.access_token' => 'test-secret-token',
            'whatsapp.phone_number_id' => '1234567890',
        ]);
    }

    public function test_meta_provider_implements_whatsapp_contract(): void
    {
        $provider = app(MetaWhatsAppProvider::class);

        $this->assertInstanceOf(
            WhatsAppProviderInterface::class,
            $provider
        );
    }

    public function test_template_message_is_sent_to_configured_meta_endpoint(): void
    {
        Http::fake([
            '*' => Http::response([
                'messages' => [
                    ['id' => 'wamid.test-message'],
                ],
            ], 200),
        ]);

        $provider = app(MetaWhatsAppProvider::class);

        $messageId = $provider->sendTemplate(
            '+22822212345',
            'sab_authentication_code',
            'fr',
            []
        );

        $this->assertSame(
            'wamid.test-message',
            $messageId
        );

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === (
                    'https://graph.facebook.com/'
                    .'v99.0/1234567890/messages'
                )
                && $request->hasHeader(
                    'Authorization',
                    'Bearer test-secret-token'
                )
                && $request['messaging_product'] === 'whatsapp'
                && $request['recipient_type'] === 'individual'
                && $request['to'] === '22822212345'
                && $request['type'] === 'template'
                && $request['template']['name']
                    === 'sab_authentication_code'
                && $request['template']['language']['code']
                    === 'fr'
                && !array_key_exists(
                    'components',
                    $request['template']
                );
        });
    }

    public function test_template_components_are_forwarded_without_mutation(): void
    {
        Http::fake([
            '*' => Http::response([
                'messages' => [
                    ['id' => 'wamid.components'],
                ],
            ], 200),
        ]);

        $components = [
            [
                'type' => 'body',
                'parameters' => [
                    [
                        'type' => 'text',
                        'text' => '123456',
                    ],
                ],
            ],
        ];

        app(MetaWhatsAppProvider::class)
            ->sendTemplate(
                '+33612345678',
                'sab_authentication_code',
                'fr',
                $components
            );

        Http::assertSent(
            fn (Request $request): bool => (
                $request['template']['components']
                === $components
            )
        );
    }

    public function test_international_recipient_is_canonicalized_for_meta(): void
    {
        Http::fake([
            '*' => Http::response([
                'messages' => [
                    ['id' => 'wamid.formatted'],
                ],
            ], 200),
        ]);

        app(MetaWhatsAppProvider::class)
            ->sendTemplate(
                '+33 (6) 12-34-56-78',
                'sab_authentication_code',
                'fr'
            );

        Http::assertSent(
            fn (Request $request): bool => (
                $request['to'] === '33612345678'
            )
        );
    }

    public function test_invalid_recipient_is_rejected_before_http_call(): void
    {
        Http::fake();

        try {
            app(MetaWhatsAppProvider::class)
                ->sendTemplate(
                    'not-a-phone',
                    'sab_authentication_code',
                    'fr'
                );

            $this->fail(
                'Invalid recipient was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Le destinataire WhatsApp est invalide.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_blank_template_name_is_rejected_before_http_call(): void
    {
        Http::fake();

        try {
            app(MetaWhatsAppProvider::class)
                ->sendTemplate(
                    '+22822212345',
                    '   ',
                    'fr'
                );

            $this->fail(
                'Blank template was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Le modèle WhatsApp est invalide.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_blank_language_is_rejected_before_http_call(): void
    {
        Http::fake();

        try {
            app(MetaWhatsAppProvider::class)
                ->sendTemplate(
                    '+22822212345',
                    'sab_authentication_code',
                    '   '
                );

            $this->fail(
                'Blank language was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La langue du modèle WhatsApp est invalide.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_missing_configuration_fails_before_http_call(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.access_token',
            null
        );

        try {
            app(MetaWhatsAppProvider::class)
                ->sendTemplate(
                    '+22822212345',
                    'sab_authentication_code',
                    'fr'
                );

            $this->fail(
                'Missing configuration was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La configuration WhatsApp Meta est incomplète.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_meta_http_failure_uses_generic_exception_without_secret(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => [
                    'message' => 'Provider failure',
                ],
            ], 500),
        ]);

        try {
            app(MetaWhatsAppProvider::class)
                ->sendTemplate(
                    '+22822212345',
                    'sab_authentication_code',
                    'fr'
                );

            $this->fail(
                'Provider HTTP failure was ignored.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Échec de l’envoi WhatsApp.',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'test-secret-token',
                $exception->getMessage()
            );
        }
    }

    public function test_success_response_without_message_id_is_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'messaging_product' => 'whatsapp',
            ], 200),
        ]);

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'Réponse WhatsApp invalide.'
        );

        app(MetaWhatsAppProvider::class)
            ->sendTemplate(
                '+22822212345',
                'sab_authentication_code',
                'fr'
            );
    }
}
