<?php

namespace App\Notifications;

use App\Models\AuthenticationCode;
use DomainException;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;

class AuthenticationCodeEmailNotification extends Notification
{
    public function __construct(
        private readonly string $purpose,
        private readonly string $plainCode,
        private readonly string $salonName,
        private readonly int $expiresMinutes
    ) {
        if (
            !in_array(
                $purpose,
                [
                    AuthenticationCode::PURPOSE_REGISTRATION,
                    AuthenticationCode::PURPOSE_PASSWORD_RESET,
                    AuthenticationCode::PURPOSE_EMAIL_CHANGE,
                ],
                true
            )
        ) {
            throw new DomainException(
                'Unsupported email authentication code purpose.'
            );
        }

        /*
         * The delivery layer accepts only the same OTP shape produced
         * by AuthenticationCodeService: 4 to 9 decimal digits.
         */
        if (
            preg_match(
                '/^\\d{4,9}$/',
                $plainCode
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid authentication code format.'
            );
        }
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject($this->subject())
            ->greeting('Bonjour,')
            ->line($this->introduction())
            ->line(
                'Votre code de vérification est : '
                .$this->plainCode
            )
            ->line(
                'Ce code expire dans '
                .$this->expiresMinutes
                .' minute'
                .($this->expiresMinutes > 1 ? 's' : '')
                .'.'
            )
            ->line(
                'Si vous n’êtes pas à l’origine de cette demande, '
                .'vous pouvez ignorer cet email.'
            )
            ->salutation($this->salonName);

        return $message;
    }

    private function subject(): string
    {
        return match ($this->purpose) {
            AuthenticationCode::PURPOSE_REGISTRATION =>
                'Confirmez votre adresse email',

            AuthenticationCode::PURPOSE_PASSWORD_RESET =>
                'Code de réinitialisation de votre mot de passe',

            AuthenticationCode::PURPOSE_EMAIL_CHANGE =>
                'Confirmez votre nouvelle adresse email',

            default => throw new DomainException(
                'Unsupported email authentication code purpose.'
            ),
        };
    }

    private function introduction(): string
    {
        return match ($this->purpose) {
            AuthenticationCode::PURPOSE_REGISTRATION =>
                'Utilisez le code ci-dessous pour confirmer votre adresse email.',

            AuthenticationCode::PURPOSE_PASSWORD_RESET =>
                'Utilisez le code ci-dessous pour réinitialiser votre mot de passe.',

            AuthenticationCode::PURPOSE_EMAIL_CHANGE =>
                'Utilisez le code ci-dessous pour confirmer votre nouvelle adresse email.',

            default => throw new DomainException(
                'Unsupported email authentication code purpose.'
            ),
        };
    }
}
