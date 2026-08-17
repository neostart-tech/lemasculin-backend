<?php

namespace App\Services\Authentication\Channels;

use App\Contracts\Authentication\AuthenticationCodeDeliveryChannel;
use App\Models\AuthenticationCode;
use App\Models\User;
use App\Notifications\AuthenticationCodeEmailNotification;
use InvalidArgumentException;
use Illuminate\Support\Facades\Notification;

class EmailAuthenticationCodeChannel implements AuthenticationCodeDeliveryChannel
{
    public function channel(): string
    {
        return AuthenticationCode::CHANNEL_EMAIL;
    }

    public function deliver(
        User $user,
        string $purpose,
        string $destination,
        string $plainCode
    ): void {
        $normalizedDestination = mb_strtolower(
            trim($destination)
        );

        if (
            $normalizedDestination === ''
            || filter_var(
                $normalizedDestination,
                FILTER_VALIDATE_EMAIL
            ) === false
        ) {
            throw new InvalidArgumentException(
                'Invalid email destination.'
            );
        }

        if (
            !$user->exists
            || !$user->getKey()
            || !$user->salon_id
        ) {
            throw new InvalidArgumentException(
                'Email authentication delivery requires a persisted salon user.'
            );
        }

        $salonName = (string) $user
            ->salon()
            ->value('name');

        if ($salonName === '') {
            $salonName = (string) config(
                'app.name',
                'Application'
            );
        }

        $expiresMinutes = max(
            1,
            (int) config(
                'account_verification.expires_minutes',
                10
            )
        );

        /*
         * OTP notifications are deliberately sent synchronously.
         * The current database queue must never serialize the plain code.
         */
        Notification::route(
            'mail',
            $normalizedDestination
        )->notify(
            new AuthenticationCodeEmailNotification(
                $purpose,
                $plainCode,
                $salonName,
                $expiresMinutes
            )
        );
    }
}
