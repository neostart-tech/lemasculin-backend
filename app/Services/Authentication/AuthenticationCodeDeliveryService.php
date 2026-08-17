<?php

namespace App\Services\Authentication;

use App\Models\AuthenticationCode;
use App\Models\User;
use App\Services\Authentication\Channels\EmailAuthenticationCodeChannel;
use App\Services\Authentication\Channels\WhatsAppAuthenticationCodeChannel;
use DomainException;

class AuthenticationCodeDeliveryService
{
    public function __construct(
        private readonly EmailAuthenticationCodeChannel $emailChannel,
        private readonly WhatsAppAuthenticationCodeChannel $whatsAppChannel
    ) {
    }

    public function deliver(
        User $user,
        string $channel,
        string $purpose,
        string $destination,
        string $plainCode
    ): void {
        match ($channel) {
            AuthenticationCode::CHANNEL_EMAIL =>
                $this->emailChannel->deliver(
                    $user,
                    $purpose,
                    $destination,
                    $plainCode
                ),

            AuthenticationCode::CHANNEL_WHATSAPP =>
                $this->whatsAppChannel->deliver(
                    $user,
                    $purpose,
                    $destination,
                    $plainCode
                ),

            default => throw new DomainException(
                'Unsupported authentication delivery channel.'
            ),
        };
    }
}
