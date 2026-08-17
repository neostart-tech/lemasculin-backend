<?php

namespace App\Services\Authentication;

use App\Models\AuthenticationCode;
use App\Models\User;
use App\Support\PhoneNormalizer;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AccountIdentityChangeService
{
    public function __construct(
        private readonly AuthenticationCodeService $codeService,
        private readonly AuthenticationCodeDeliveryService $deliveryService,
        private readonly ClientAccountLinker $clientAccountLinker
    ) {
    }

    public function requestChange(
        User $user,
        string $channel,
        string $destination,
        ?string $phoneCountry,
        string $currentPassword
    ): void {
        $currentUser = $this->currentUser(
            $user
        );

        if (
            !Hash::check(
                $currentPassword,
                (string) $currentUser->password
            )
        ) {
            throw ValidationException::withMessages([
                'current_password' => [
                    'Le mot de passe actuel est incorrect.',
                ],
            ]);
        }

        $normalizedDestination = $this->normalizeDestination(
            $channel,
            $destination,
            $phoneCountry
        );

        $this->assertDestinationCanReplace(
            $currentUser,
            $channel,
            $normalizedDestination
        );

        $purpose = $this->purposeForChannel(
            $channel
        );

        $plainCode = $this->codeService
            ->issueOrResendForDestination(
                $currentUser,
                $channel,
                $purpose,
                $normalizedDestination
            );

        try {
            $this->deliveryService->deliver(
                $currentUser,
                $channel,
                $purpose,
                $normalizedDestination,
                $plainCode
            );
        } catch (Throwable $exception) {
            $this->codeService->invalidateIssuedCode(
                $currentUser,
                $channel,
                $purpose,
                $normalizedDestination,
                $plainCode
            );

            throw $exception;
        }
    }

    public function verifyChange(
        User $user,
        string $channel,
        string $destination,
        ?string $phoneCountry,
        string $plainCode
    ): bool {
        $currentUser = $this->currentUser(
            $user
        );

        $normalizedDestination = $this->normalizeDestination(
            $channel,
            $destination,
            $phoneCountry
        );

        $purpose = $this->purposeForChannel(
            $channel
        );

        $verified = $this->codeService->verify(
            $currentUser,
            $channel,
            $purpose,
            $normalizedDestination,
            $plainCode
        );

        if (!$verified) {
            return false;
        }

        $changed = DB::transaction(
            function () use (
                $currentUser,
                $channel,
                $normalizedDestination
            ): bool {
                $lockedUser = User::query()
                    ->whereKey(
                        $currentUser->getKey()
                    )
                    ->where(
                        'salon_id',
                        $currentUser->salon_id
                    )
                    ->lockForUpdate()
                    ->first();

                if (
                    !$lockedUser
                    || !$lockedUser->active
                ) {
                    return false;
                }

                $this->assertDestinationCanReplace(
                    $lockedUser,
                    $channel,
                    $normalizedDestination
                );

                if (
                    $channel
                    === AuthenticationCode::CHANNEL_EMAIL
                ) {
                    $lockedUser->forceFill([
                        'email' => $normalizedDestination,
                        'email_verified_at' => now(),
                    ])->save();
                } else {
                    $lockedUser->forceFill([
                        'phone' => $normalizedDestination,
                        'phone_verified_at' => now(),
                    ])->save();
                }

                $lockedUser->tokens()->delete();

                return true;
            },
            3
        );

        if (
            $changed
            && $channel
                === AuthenticationCode::CHANNEL_WHATSAPP
        ) {
            $this->clientAccountLinker
                ->linkVerifiedPhone(
                    $currentUser->fresh()
                );
        }

        return $changed;
    }

    private function assertDestinationCanReplace(
        User $user,
        string $channel,
        string $destination
    ): void {
        $column = match ($channel) {
            AuthenticationCode::CHANNEL_EMAIL =>
                'email_normalized',

            AuthenticationCode::CHANNEL_WHATSAPP =>
                'phone_normalized',

            default => throw new DomainException(
                'Unsupported identity change channel.'
            ),
        };

        $currentDestination = trim(
            (string) $user->getAttribute($column)
        );

        if (
            $currentDestination !== ''
            && $currentDestination === $destination
        ) {
            throw ValidationException::withMessages([
                'destination' => [
                    'La nouvelle identité doit être différente '
                    .'de l’identité actuelle.',
                ],
            ]);
        }

        $duplicate = User::query()
            ->where(
                'salon_id',
                $user->salon_id
            )
            ->where(
                $column,
                $destination
            )
            ->where(
                'id',
                '!=',
                $user->getKey()
            )
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'destination' => [
                    'Cette identité est déjà utilisée.',
                ],
            ]);
        }
    }

    private function normalizeDestination(
        string $channel,
        string $destination,
        ?string $phoneCountry
    ): string {
        if (
            $channel
            === AuthenticationCode::CHANNEL_EMAIL
        ) {
            $normalized = mb_strtolower(
                trim($destination)
            );

            if (
                $normalized === ''
                || filter_var(
                    $normalized,
                    FILTER_VALIDATE_EMAIL
                ) === false
            ) {
                throw ValidationException::withMessages([
                    'destination' => [
                        'L’adresse email est invalide.',
                    ],
                ]);
            }

            return $normalized;
        }

        if (
            $channel
            !== AuthenticationCode::CHANNEL_WHATSAPP
        ) {
            throw ValidationException::withMessages([
                'channel' => [
                    'Le canal de vérification est invalide.',
                ],
            ]);
        }

        $region = $phoneCountry !== null
            ? strtoupper(
                trim($phoneCountry)
            )
            : null;

        try {
            $normalized = PhoneNormalizer::normalize(
                $destination,
                $region
            );
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'destination' => [
                    'Le numéro de téléphone est invalide.',
                ],
            ]);
        }

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'destination' => [
                    'Le numéro de téléphone est invalide.',
                ],
            ]);
        }

        return $normalized;
    }

    private function purposeForChannel(
        string $channel
    ): string {
        return match ($channel) {
            AuthenticationCode::CHANNEL_EMAIL =>
                AuthenticationCode::PURPOSE_EMAIL_CHANGE,

            AuthenticationCode::CHANNEL_WHATSAPP =>
                AuthenticationCode::PURPOSE_PHONE_CHANGE,

            default => throw new DomainException(
                'Unsupported identity change channel.'
            ),
        };
    }

    private function currentUser(
        User $user
    ): User {
        if (
            !$user->exists
            || !$user->getKey()
            || !$user->salon_id
        ) {
            throw new DomainException(
                'Identity change requires a persisted salon user.'
            );
        }

        $currentUser = User::query()
            ->whereKey(
                $user->getKey()
            )
            ->where(
                'salon_id',
                $user->salon_id
            )
            ->first();

        if (
            !$currentUser
            || !$currentUser->active
        ) {
            throw new DomainException(
                'Identity change requires an active salon user.'
            );
        }

        return $currentUser;
    }
}
