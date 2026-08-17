<?php

namespace App\Services\Authentication\Channels;

use App\Contracts\Authentication\AuthenticationCodeDeliveryChannel;
use App\Contracts\Notifications\WhatsAppProviderInterface;
use App\Models\AuthenticationCode;
use App\Models\User;
use App\Support\PhoneNormalizer;
use DomainException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final class WhatsAppAuthenticationCodeChannel implements AuthenticationCodeDeliveryChannel
{
    public function __construct(
        private readonly WhatsAppProviderInterface $provider
    ) {
    }

    public function channel(): string
    {
        return AuthenticationCode::CHANNEL_WHATSAPP;
    }

    public function deliver(
        User $user,
        string $purpose,
        string $destination,
        string $plainCode
    ): void {
        $this->assertPurpose($purpose);
        $this->assertCode($plainCode);
        $this->assertPersistedUser($user);

        $normalizedDestination = $this->normalizeDestination(
            $destination
        );

        $templateName = $this->requiredConfigString(
            'whatsapp.authentication.template_name',
            'WhatsApp authentication template is not configured.'
        );

        $language = $this->requiredConfigString(
            'whatsapp.authentication.language',
            'WhatsApp authentication template language is not configured.'
        );

        /*
         * Authentication OTP delivery stays synchronous. The plain code must
         * never be serialized into a queue job or persisted outside the
         * authentication_codes hash.
         */
        $this->provider->sendTemplate(
            $normalizedDestination,
            $templateName,
            $language,
            $this->components($plainCode)
        );
    }

    private function assertPurpose(
        string $purpose
    ): void {
        if (
            !in_array(
                $purpose,
                [
                    AuthenticationCode::PURPOSE_REGISTRATION,
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    AuthenticationCode::PURPOSE_PHONE_CHANGE,
                ],
                true
            )
        ) {
            throw new DomainException(
                'Unsupported WhatsApp authentication code purpose.'
            );
        }
    }

    private function assertCode(
        string $plainCode
    ): void {
        if (
            preg_match(
                '/^\d{4,9}$/',
                $plainCode
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid authentication code format.'
            );
        }
    }

    private function assertPersistedUser(
        User $user
    ): void {
        if (
            !$user->exists
            || !$user->getKey()
            || !$user->salon_id
        ) {
            throw new InvalidArgumentException(
                'WhatsApp authentication delivery requires a persisted salon user.'
            );
        }
    }

    private function normalizeDestination(
        string $destination
    ): string {
        try {
            $normalized = PhoneNormalizer::normalize(
                $destination
            );
        } catch (
            ValidationException
            | InvalidArgumentException
        ) {
            throw new InvalidArgumentException(
                'Invalid phone destination.'
            );
        }

        if ($normalized === '') {
            throw new InvalidArgumentException(
                'Invalid phone destination.'
            );
        }

        return $normalized;
    }

    private function requiredConfigString(
        string $key,
        string $error
    ): string {
        $value = config($key);

        if (!is_string($value)) {
            throw new RuntimeException(
                $error
            );
        }

        $value = trim($value);

        if ($value === '') {
            throw new RuntimeException(
                $error
            );
        }

        return $value;
    }

    /**
     * Meta AUTHENTICATION templates using COPY_CODE receive the OTP once in
     * the template body and once as the button parameter at index 0.
     *
     * @return array<int, array<string, mixed>>
     */
    private function components(
        string $plainCode
    ): array {
        return [
            [
                'type' => 'body',
                'parameters' => [
                    [
                        'type' => 'text',
                        'text' => $plainCode,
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
                        'text' => $plainCode,
                    ],
                ],
            ],
        ];
    }
}
