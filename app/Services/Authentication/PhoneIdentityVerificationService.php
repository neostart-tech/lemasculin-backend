<?php

namespace App\Services\Authentication;

use App\Models\AuthenticationCode;
use App\Models\User;
use App\Support\PhoneNormalizer;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PhoneIdentityVerificationService
{
    public function __construct(
        private readonly AuthenticationCodeService $codeService,
        private readonly AuthenticationCodeDeliveryService $deliveryService,
        private readonly ClientAccountLinker $clientAccountLinker
    ) {
    }

    public function issue(
        User $user
    ): void {
        $currentUser = $this->currentUser(
            $user
        );

        $destination = $this->assertCanIssue(
            $currentUser
        );

        $plainCode = $this->codeService->issue(
            $currentUser,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $destination
        );

        $this->deliverOrInvalidate(
            $currentUser,
            $destination,
            $plainCode
        );
    }

    public function resend(
        User $user
    ): void {
        $currentUser = $this->currentUser(
            $user
        );

        $destination = $this->assertCanIssue(
            $currentUser
        );

        $plainCode = $this->codeService->resend(
            $currentUser,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $destination
        );

        $this->deliverOrInvalidate(
            $currentUser,
            $destination,
            $plainCode
        );
    }

    public function verify(
        User $user,
        string $plainCode
    ): bool {
        $currentUser = $this->currentUser(
            $user
        );

        if (!$currentUser->active) {
            throw new DomainException(
                'Inactive account cannot verify phone identity.'
            );
        }

        $destination = $this->phoneDestination(
            $currentUser
        );

        if ($currentUser->phone_verified_at !== null) {
            return false;
        }

        $verified = $this->codeService->verify(
            $currentUser,
            AuthenticationCode::CHANNEL_WHATSAPP,
            AuthenticationCode::PURPOSE_REGISTRATION,
            $destination,
            $plainCode
        );

        if (!$verified) {
            return false;
        }

        /*
         * Re-lock the identity after consuming the OTP. If the phone changed
         * concurrently, the old OTP stays consumed but must never verify the
         * replacement phone.
         */
        $markedVerified = DB::transaction(
            function () use (
                $currentUser,
                $destination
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
                    || $lockedUser->phone_verified_at !== null
                ) {
                    return false;
                }

                $currentDestination = $this->phoneDestination(
                    $lockedUser
                );

                if (
                    $currentDestination
                    !== $destination
                ) {
                    return false;
                }

                $lockedUser->forceFill([
                    'phone_verified_at' => now(),
                ])->save();

                return true;
            }
        );

        if (!$markedVerified) {
            return false;
        }

        /*
         * The identity transaction is complete before Client linking starts.
         * The linker performs its own locking and never creates or transfers
         * a Client profile.
         */
        $this->clientAccountLinker
            ->linkVerifiedPhone(
                $currentUser->fresh()
            );

        return true;
    }

    private function deliverOrInvalidate(
        User $user,
        string $destination,
        string $plainCode
    ): void {
        try {
            $this->deliveryService->deliver(
                $user,
                AuthenticationCode::CHANNEL_WHATSAPP,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $destination,
                $plainCode
            );
        } catch (Throwable $exception) {
            /*
             * A code that was not delivered must never remain active.
             * Invalidate only the exact code issued by this request so a
             * concurrent newer flow cannot be consumed accidentally.
             */
            $this->codeService->invalidateIssuedCode(
                $user,
                AuthenticationCode::CHANNEL_WHATSAPP,
                AuthenticationCode::PURPOSE_REGISTRATION,
                $destination,
                $plainCode
            );

            throw $exception;
        }
    }

    private function assertCanIssue(
        User $user
    ): string {
        if (!$user->active) {
            throw new DomainException(
                'Inactive account cannot verify phone identity.'
            );
        }

        $destination = $this->phoneDestination(
            $user
        );

        if ($user->phone_verified_at !== null) {
            throw new DomainException(
                'Phone identity is already verified.'
            );
        }

        return $destination;
    }

    private function phoneDestination(
        User $user
    ): string {
        $normalized = trim(
            (string) $user->phone_normalized
        );

        if ($normalized === '') {
            $rawPhone = trim(
                (string) $user->phone
            );

            if ($rawPhone === '') {
                throw new DomainException(
                    'Phone identity is not configured.'
                );
            }

            try {
                $normalized = PhoneNormalizer::normalize(
                    $rawPhone
                );
            } catch (Throwable) {
                throw new DomainException(
                    'Phone identity is not configured.'
                );
            }
        }

        if ($normalized === '') {
            throw new DomainException(
                'Phone identity is not configured.'
            );
        }

        return $normalized;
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
                'Phone verification requires a persisted salon user.'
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

        if (!$currentUser) {
            throw new DomainException(
                'Phone verification requires a persisted salon user.'
            );
        }

        return $currentUser;
    }
}
