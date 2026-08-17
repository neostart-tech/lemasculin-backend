<?php

namespace App\Services\Notifications\WhatsApp;

use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class MetaWhatsAppProvider implements WhatsAppProviderInterface
{
    /**
     * @param array<int, array<string, mixed>> $components
     */
    public function sendTemplate(
        string $recipient,
        string $templateName,
        string $language,
        array $components = []
    ): string {
        $normalizedRecipient = PhoneNormalizer::normalize(
            $recipient
        );

        if ($normalizedRecipient === '') {
            throw new RuntimeException(
                'Le destinataire WhatsApp est invalide.'
            );
        }

        $templateName = trim($templateName);

        if ($templateName === '') {
            throw new RuntimeException(
                'Le modèle WhatsApp est invalide.'
            );
        }

        $language = trim($language);

        if ($language === '') {
            throw new RuntimeException(
                'La langue du modèle WhatsApp est invalide.'
            );
        }

        $configuration = $this->configuration();

        $template = [
            'name' => $templateName,
            'language' => [
                'code' => $language,
            ],
        ];

        if ($components !== []) {
            $template['components'] = $components;
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            /*
             * Meta expects the WhatsApp recipient identifier without the
             * leading plus sign. PhoneNormalizer guarantees valid E.164 first.
             */
            'to' => ltrim(
                $normalizedRecipient,
                '+'
            ),
            'type' => 'template',
            'template' => $template,
        ];

        try {
            $response = Http::withToken(
                $configuration['access_token']
            )
                ->connectTimeout(
                    $this->timeoutSeconds(
                        'whatsapp.connect_timeout',
                        5
                    )
                )
                ->timeout(
                    $this->timeoutSeconds(
                        'whatsapp.timeout',
                        15
                    )
                )
                ->acceptJson()
                ->asJson()
                ->post(
                    $this->endpoint($configuration),
                    $payload
                );
        } catch (ConnectionException) {
            throw new RuntimeException(
                'Échec de l’envoi WhatsApp.'
            );
        }

        if (!$response->successful()) {
            /*
             * Do not expose Meta response bodies, access tokens or provider
             * implementation details through application exceptions.
             */
            throw new RuntimeException(
                'Échec de l’envoi WhatsApp.'
            );
        }

        $messageId = $response->json(
            'messages.0.id'
        );

        if (
            !is_string($messageId)
            || trim($messageId) === ''
        ) {
            throw new RuntimeException(
                'Réponse WhatsApp invalide.'
            );
        }

        return $messageId;
    }

    /**
     * @return array{
     *     api_url: string,
     *     graph_version: string,
     *     access_token: string,
     *     phone_number_id: string
     * }
     */
    private function configuration(): array
    {
        $configuration = [
            'api_url' => $this->configString(
                'whatsapp.api_url'
            ),
            'graph_version' => $this->configString(
                'whatsapp.graph_version'
            ),
            'access_token' => $this->configString(
                'whatsapp.access_token'
            ),
            'phone_number_id' => $this->configString(
                'whatsapp.phone_number_id'
            ),
        ];

        if (
            in_array(
                null,
                $configuration,
                true
            )
        ) {
            throw new RuntimeException(
                'La configuration WhatsApp Meta est incomplète.'
            );
        }

        /** @var array{
         *     api_url: string,
         *     graph_version: string,
         *     access_token: string,
         *     phone_number_id: string
         * } $configuration
         */
        $this->assertSafeConfiguration(
            $configuration
        );

        return $configuration;
    }

    /**
     * Validate every value that can influence the HTTP destination before
     * the Bearer token is attached to a request.
     *
     * @param array{
     *     api_url: string,
     *     graph_version: string,
     *     access_token: string,
     *     phone_number_id: string
     * } $configuration
     */
    private function assertSafeConfiguration(
        array $configuration
    ): void {
        $url = parse_url(
            $configuration['api_url']
        );

        $scheme = is_array($url)
            ? ($url['scheme'] ?? null)
            : null;

        $host = is_array($url)
            ? ($url['host'] ?? null)
            : null;

        $path = is_array($url)
            ? ($url['path'] ?? '')
            : null;

        $port = is_array($url)
            ? ($url['port'] ?? null)
            : null;

        $safeUrl = (
            is_array($url)
            && is_string($scheme)
            && strtolower($scheme) === 'https'
            && is_string($host)
            && strtolower($host) === 'graph.facebook.com'
            && ($path === '' || $path === '/')
            && ($port === null || $port === 443)
            && !array_key_exists('user', $url)
            && !array_key_exists('pass', $url)
            && !array_key_exists('query', $url)
            && !array_key_exists('fragment', $url)
        );

        $safeGraphVersion = preg_match(
            '/^v[1-9][0-9]*\.[0-9]+$/',
            $configuration['graph_version']
        ) === 1;

        $safePhoneNumberId = preg_match(
            '/^[0-9]+$/',
            $configuration['phone_number_id']
        ) === 1;

        $safeAccessToken = (
            !str_contains(
                $configuration['access_token'],
                "
"
            )
            && !str_contains(
                $configuration['access_token'],
                "
"
            )
        );

        if (
            !$safeUrl
            || !$safeGraphVersion
            || !$safePhoneNumberId
            || !$safeAccessToken
        ) {
            throw new RuntimeException(
                'La configuration WhatsApp Meta est invalide.'
            );
        }
    }

    private function timeoutSeconds(
        string $key,
        int $default
    ): int {
        return max(
            1,
            (int) config(
                $key,
                $default
            )
        );
    }

    private function configString(
        string $key
    ): ?string {
        $value = config($key);

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === ''
            ? null
            : $value;
    }

    /**
     * @param array{
     *     api_url: string,
     *     graph_version: string,
     *     access_token: string,
     *     phone_number_id: string
     * } $configuration
     */
    private function endpoint(
        array $configuration
    ): string {
        return rtrim(
            $configuration['api_url'],
            '/'
        )
            .'/'
            .trim(
                $configuration['graph_version'],
                '/'
            )
            .'/'
            .trim(
                $configuration['phone_number_id'],
                '/'
            )
            .'/messages';
    }
}
