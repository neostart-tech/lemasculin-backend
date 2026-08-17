<?php

namespace Tests\Feature;

use App\Services\Notifications\WhatsApp\MetaWhatsAppProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MetaWhatsAppProviderSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set([
            'whatsapp.provider' => 'meta',
            'whatsapp.api_url' => 'https://graph.facebook.com',
            'whatsapp.graph_version' => 'v99.0',
            'whatsapp.access_token' => 'security-secret-token',
            'whatsapp.phone_number_id' => '1234567890',
        ]);
    }

    public function test_insecure_http_endpoint_is_rejected_before_secret_is_sent(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.api_url',
            'http://graph.facebook.com'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_endpoint_with_embedded_credentials_is_rejected(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.api_url',
            'https://user:pass@graph.facebook.com'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_untrusted_https_host_is_rejected_before_secret_is_sent(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.api_url',
            'https://evil.example'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_endpoint_with_base_path_is_rejected(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.api_url',
            'https://graph.facebook.com/custom/path'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_endpoint_with_non_standard_port_is_rejected(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.api_url',
            'https://graph.facebook.com:8443'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_endpoint_with_query_string_is_rejected(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.api_url',
            'https://graph.facebook.com?redirect=evil'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_endpoint_with_fragment_is_rejected(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.api_url',
            'https://graph.facebook.com#fragment'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_graph_version_path_injection_is_rejected(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.graph_version',
            '../v99.0'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_phone_number_id_path_injection_is_rejected(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.phone_number_id',
            '123/messages/../../evil'
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_access_token_with_carriage_return_is_rejected_before_http_call(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.access_token',
            "valid-prefix
Injected-Header: value"
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_access_token_with_line_feed_is_rejected_before_http_call(): void
    {
        Http::fake();

        config()->set(
            'whatsapp.access_token',
            "valid-prefix
Injected-Header: value"
        );

        $this->assertConfigurationRejected();

        Http::assertNothingSent();
    }

    public function test_national_recipient_without_region_is_rejected(): void
    {
        Http::fake();

        try {
            $this->provider()->sendTemplate(
                '0612345678',
                'sab_authentication_code',
                'fr'
            );

            $this->fail(
                'National recipient was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Le destinataire WhatsApp est invalide.',
                $exception->getMessage()
            );
        }

        Http::assertNothingSent();
    }

    public function test_double_zero_recipient_is_canonicalized_without_plus(): void
    {
        Http::fake([
            '*' => Http::response([
                'messages' => [
                    ['id' => 'wamid.double-zero'],
                ],
            ], 200),
        ]);

        $this->provider()->sendTemplate(
            '0033 6 12 34 56 78',
            'sab_authentication_code',
            'fr'
        );

        Http::assertSent(
            fn (Request $request): bool => (
                $request['to'] === '33612345678'
            )
        );
    }

    public function test_access_token_is_never_put_in_url_or_json_payload(): void
    {
        Http::fake([
            '*' => Http::response([
                'messages' => [
                    ['id' => 'wamid.no-secret'],
                ],
            ], 200),
        ]);

        $this->provider()->sendTemplate(
            '+22822212345',
            'sab_authentication_code',
            'fr'
        );

        Http::assertSent(function (Request $request): bool {
            $body = $request->body();

            return !str_contains(
                $request->url(),
                'security-secret-token'
            )
                && !str_contains(
                    $body,
                    'security-secret-token'
                )
                && $request->hasHeader(
                    'Authorization',
                    'Bearer security-secret-token'
                );
        });
    }

    public function test_provider_error_body_cannot_escape_through_exception(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => [
                    'message' => (
                        'security-secret-token '
                        .'sensitive-provider-detail'
                    ),
                ],
            ], 500),
        ]);

        try {
            $this->provider()->sendTemplate(
                '+22822212345',
                'sab_authentication_code',
                'fr'
            );

            $this->fail(
                'Provider failure was ignored.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Échec de l’envoi WhatsApp.',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'security-secret-token',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'sensitive-provider-detail',
                $exception->getMessage()
            );
        }
    }

    public function test_rate_limit_response_is_generic(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => [
                    'message' => 'rate limited',
                ],
            ], 429),
        ]);

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'Échec de l’envoi WhatsApp.'
        );

        $this->provider()->sendTemplate(
            '+22822212345',
            'sab_authentication_code',
            'fr'
        );
    }

    public function test_blank_message_id_is_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'messages' => [
                    ['id' => '   '],
                ],
            ], 200),
        ]);

        $this->expectException(
            RuntimeException::class
        );

        $this->expectExceptionMessage(
            'Réponse WhatsApp invalide.'
        );

        $this->provider()->sendTemplate(
            '+22822212345',
            'sab_authentication_code',
            'fr'
        );
    }

    private function assertConfigurationRejected(): void
    {
        try {
            $this->provider()->sendTemplate(
                '+22822212345',
                'sab_authentication_code',
                'fr'
            );

            $this->fail(
                'Unsafe WhatsApp configuration was accepted.'
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'La configuration WhatsApp Meta est invalide.',
                $exception->getMessage()
            );

            $this->assertStringNotContainsString(
                'security-secret-token',
                $exception->getMessage()
            );
        }
    }

    private function provider(): MetaWhatsAppProvider
    {
        return app(MetaWhatsAppProvider::class);
    }
}
